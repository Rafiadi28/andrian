<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/document_helper.php';
require_once __DIR__ . '/helpers/credit_helper.php';

if (!isLoggedIn()) {
    header("Location: " . BASE_URL . "/auth/login.php");
    exit;
}

// All authenticated users can access print — no role restriction
// (Access already gated by isLoggedIn() check above)

$id = $_GET['id'] ?? null;
$paper_size = $_GET['paper_size'] ?? 'A4'; // A4 or F4
$from = $_GET['from'] ?? 'detail'; // Track source page (detail, dashboard, riwayat)

if (!$id) {
    die("ID Pengajuan tidak ditemukan.");
}

// Validate paper size
if (!in_array($paper_size, ['A4', 'F4'])) {
    $paper_size = 'A4';
}

// Get Pengajuan
$stmt = $pdo->prepare("SELECT * FROM pengajuan_kredit WHERE id_pengajuan = ?");
$stmt->execute([$id]);
$data = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$data) {
    die("Data tidak ditemukan.");
}

$normalizePrintText = static function ($value, $fallback = '-') {
    if ($value === null || $value === '') {
        return $fallback;
    }
    $text = trim((string) $value);
    return $text === '' ? $fallback : $text;
};

$resolvePrintData = static function (array $row, array $keys, $fallback = '-') use ($normalizePrintText) {
    foreach ($keys as $key) {
        if (array_key_exists($key, $row) && $row[$key] !== null && trim((string) $row[$key]) !== '') {
            return $normalizePrintText($row[$key], $fallback);
        }
    }
    return $fallback;
};

$gradeLabel6C = static function ($score) {
    $score = (int) $score;
    if ($score >= 5) return 'Sangat Baik (Sangat Memenuhi Kriteria)';
    if ($score == 4) return 'Baik (Sangat Memenuhi Kriteria)';
    if ($score == 3) return 'Cukup (Memenuhi Kriteria)';
    if ($score == 2) return 'Kurang (Tidak Memenuhi Kriteria)';
    if ($score == 1) return 'Sangat Kurang (Tidak Memenuhi Kriteria)';
    return '-';
};

$colorLabel6C = static function ($score) {
    $score = (int) $score;
    if ($score >= 4) return '#15803d';
    if ($score == 3) return '#b45309';
    return '#b91c1c';
};

// Analis: only print their own submissions
if (($_SESSION['role'] ?? '') === 'analis'
    && (int)($data['input_by'] ?? 0) !== (int)($_SESSION['user_id'] ?? 0)) {
    http_response_code(403);
    die("<h2>Akses Ditolak</h2><p>Anda hanya dapat mencetak dokumen pengajuan yang Anda input sendiri.</p>");
}

// Fetch 6C analysis data
$stmt6c = $pdo->prepare("SELECT * FROM analisa_5c WHERE id_pengajuan = ?");
$stmt6c->execute([$id]);
$print_6c = $stmt6c->fetch(PDO::FETCH_ASSOC) ?: [];

// ===== FETCH COMPLIANCE ASSESSMENT DATA =====
$stmt_compliance = $pdo->prepare("SELECT * FROM assessment_kepatuhan WHERE id_pengajuan = ?");
$stmt_compliance->execute([$id]);
$compliance_data = $stmt_compliance->fetch(PDO::FETCH_ASSOC);

// Parse compliance checklist (filter out N/A items)
$compliance_items = [];
if ($compliance_data && !empty($compliance_data['checklist_data'])) {
    $all_checklist = json_decode($compliance_data['checklist_data'], true) ?: [];
    foreach ($all_checklist as $key => $item) {
        if (isset($item['val']) && $item['val'] !== 'na') {
            $compliance_items[$key] = $item;
        }
    }
}

$compliance_summary = [
    'comply' => 0,
    'not_comply' => 0,
    'na' => 0,
];
if ($compliance_data && !empty($compliance_data['checklist_data'])) {
    $all_checklist = json_decode($compliance_data['checklist_data'], true) ?: [];
    foreach ($all_checklist as $item) {
        $val = strtolower((string)($item['val'] ?? ''));
        if ($val === 'comply') $compliance_summary['comply']++;
        elseif ($val === 'not_comply') $compliance_summary['not_comply']++;
        elseif ($val === 'na') $compliance_summary['na']++;
    }
}

// Get approval history for the pengajuan and keep all roles in the approval chain
$stmt = $pdo->prepare("
    SELECT a.*, u.nama as nama_approver, u.role as role_approver 
    FROM approval_kredit a 
    LEFT JOIN users u ON a.id_user = u.id_user 
    WHERE a.id_pengajuan = ?
    ORDER BY a.id_approval ASC
");
$stmt->execute([$id]);
$approvals = $stmt->fetchAll(PDO::FETCH_ASSOC);

// ===== FETCH AGUNAN DATA =====
$stmt_jaminan_tanah = $pdo->prepare("SELECT * FROM jaminan_tanah_bangunan WHERE id_pengajuan = ?");
$stmt_jaminan_tanah->execute([$id]);
$jaminan_tanah = $stmt_jaminan_tanah->fetchAll(PDO::FETCH_ASSOC);

$stmt_jaminan_kendaraan = $pdo->prepare("SELECT * FROM jaminan_kendaraan WHERE id_pengajuan = ? ORDER BY id_jaminan ASC");
$stmt_jaminan_kendaraan->execute([$id]);
$jaminan_kendaraan = $stmt_jaminan_kendaraan->fetchAll(PDO::FETCH_ASSOC);

// Auto-sync kendaraan dari MASTER Excel tersimpan jika pengajuan lama terpotong oleh bug importer sebelumnya (< jumlah kendaraan di Excel)
try {
    $stmtMasterDoc = $pdo->prepare("SELECT storage_rel_path FROM pengajuan_dokumen WHERE id_pengajuan = ? AND folder_type = 'MASTER' AND is_latest = 1 AND is_deleted = 0 ORDER BY version_number DESC, id_dokumen DESC LIMIT 1");
    $stmtMasterDoc->execute([$id]);
    $relMasterDoc = (string) ($stmtMasterDoc->fetchColumn() ?: '');
    if ($relMasterDoc !== '') {
        require_once __DIR__ . '/helpers/PengajuanDocumentService.php';
        $absMasterDoc = PengajuanDocumentService::resolveStorageAbsPath($relMasterDoc);
        if (is_file($absMasterDoc)) {
            require_once __DIR__ . '/helpers/AnalisisKreditImporter.php';
            $syncImp = new AnalisisKreditImporter($absMasterDoc);
            $syncParsed = $syncImp->parse();
            $excelKendList = array_values(array_filter(
                $syncParsed['agunan'] ?? [],
                static fn($ag) => strtolower(trim((string) ($ag['jenis_agunan'] ?? ''))) === 'kendaraan'
            ));
            if (count($excelKendList) > count($jaminan_kendaraan)) {
                AnalisisKreditImporter::syncKendaraanForPengajuan(
                    $pdo,
                    (int) $id,
                    $syncParsed['agunan'] ?? [],
                    (string) ($data['nama_lengkap'] ?? $data['nama_debitur'] ?? '')
                );
                $stmt_jaminan_kendaraan->execute([$id]);
                $jaminan_kendaraan = $stmt_jaminan_kendaraan->fetchAll(PDO::FETCH_ASSOC);
            }
        }
    }
} catch (Throwable $e) {
    // Abaikan jika file MASTER tidak tersedia atau format berbeda; tetap gunakan data DB
}

$stmt_jaminan_emas = $pdo->prepare("SELECT * FROM jaminan_emas WHERE id_pengajuan = ?");
$stmt_jaminan_emas->execute([$id]);
$jaminan_emas = $stmt_jaminan_emas->fetchAll(PDO::FETCH_ASSOC);

$stmt_jaminan_cc = $pdo->prepare("SELECT * FROM jaminan_cashcolateral WHERE id_pengajuan = ?");
$stmt_jaminan_cc->execute([$id]);
$jaminan_cc = $stmt_jaminan_cc->fetchAll(PDO::FETCH_ASSOC);

// Fetch Multiple Agunan Foto
$agunan_foto_all = [];
$stmt = $pdo->prepare("SELECT * FROM agunan_foto WHERE id_pengajuan = ? ORDER BY created_at DESC");
$stmt->execute([$id]);
$agunan_foto_all = $stmt->fetchAll(PDO::FETCH_ASSOC);

$dokumen_bundle = getPengajuanDokumenBundle(
    $data,
    $jaminan_tanah ?? [],
    $jaminan_kendaraan ?? [],
    $jaminan_emas ?? [],
    $agunan_foto_all,
    __DIR__
);

// ===== FETCH NERACA DATA =====
$stmt_neraca = $pdo->prepare("SELECT * FROM analisa_neraca WHERE id_pengajuan = ?");
$stmt_neraca->execute([$id]);
$neraca_data = $stmt_neraca->fetch(PDO::FETCH_ASSOC);

// ===== CALCULATE FINANCIAL METRICS (SINGLE SOURCE OF TRUTH) =====
$jenis_pek = $data['jenis_pekerjaan'] ?? 'umum';
$loan_amount = floatval($data['jumlah_kredit'] ?? 0);
$jangka_waktu = max(1, intval($data['jangka_waktu'] ?? 12));
$suku_bunga = floatval($data['suku_bunga'] ?? 0);
$sistem_angsuran_norm = sinkronkanSistemAngsuranDariMasterExcel($pdo, $data);
$jenis_template_print = getPengajuanJenisTemplate($data);
$angsuranCalc = hitungAngsuranKredit(
    $loan_amount,
    $suku_bunga,
    $jangka_waktu,
    $sistem_angsuran_norm,
    max(1, intval($data['jangka_tempo'] ?? 1)),
    intval($data['grace_period'] ?? 0)
);
$monthly_installment = floatval($data['angsuran_diajukan'] ?? 0);
if ($monthly_installment <= 0 && $loan_amount > 0) {
    $monthly_installment = floatval($angsuranCalc['angsuran_bulanan'] ?? 0);
}

$usahaPrintEval = hitungAnalisisUsahaDanRepayment(array_merge($data, [
    'sistem_angsuran' => $sistem_angsuran_norm,
    'angsuran_diajukan' => $monthly_installment,
]), $pdo);

$komitePrint = [];
if ($jenis_template_print === 'PERANGKAT_DESA') {
    // Jalur khusus PERANGKAT_DESA: RC dari Sisa Gaji Catatan Komite, Angsuran dari Angsuran Perbulan Catatan Komite
    $remaining_capacity = floatval($data['repayment_capacity'] ?? 0);
    $monthly_income = floatval($data['omset_per_bulan'] ?? 0) + floatval($data['pendapatan_lain'] ?? 0);
    if ($monthly_income <= 0) {
        $monthly_income = $remaining_capacity;
    }
    $monthly_expense = floatval($data['total_pengeluaran_tetap'] ?? 0);

    try {
        require_once __DIR__ . '/helpers/PengajuanDocumentService.php';
        require_once __DIR__ . '/helpers/PerangkatDesaImporter.php';
        $stmtKm = $pdo->prepare("SELECT storage_rel_path FROM pengajuan_dokumen WHERE id_pengajuan = ? AND folder_type = 'MASTER' AND is_latest = 1 AND is_deleted = 0 ORDER BY version_number DESC, id_dokumen DESC LIMIT 1");
        $stmtKm->execute([$id]);
        $relKm = (string) ($stmtKm->fetchColumn() ?: '');
        if ($relKm !== '') {
            $absKm = PengajuanDocumentService::resolveStorageAbsPath($relKm);
            if (is_file($absKm)) {
                $komitePrint = PerangkatDesaImporter::extractCatatanKomiteFromFile($absKm);
            }
        }
    } catch (Throwable $e) {
        $komitePrint = [];
    }
} elseif (($jenis_pek) === 'perangkat_desa' || ($jenis_pek) === 'pppk') {
    $monthly_income = floatval($data['omset_per_bulan'] ?? 0) + floatval($data['pendapatan_lain'] ?? 0);
    $monthly_expense = floatval($data['total_pengeluaran_tetap'] ?? 0);
    $remaining_capacity = floatval($data['repayment_capacity'] ?? max(0, $monthly_income - $monthly_expense - $monthly_installment));
} else {
    $omzetUsahaPrint = (float) ($data['omset_per_bulan'] ?? 0);
    $pendapatanLainPrint = (float) ($data['pendapatan_lain'] ?? 0);
    $hppUsahaPrint = (float) ($data['biaya_bahan_baku'] ?? 0);
    $biayaTkUsahaPrint = (float) ($data['biaya_gaji'] ?? 0);
    $biayaOpsUsahaPrint = (float) ($data['biaya_operasional_usaha'] ?? 0);
    if ($biayaOpsUsahaPrint <= 0) {
        $biayaOpsUsahaPrint = (float) ($data['biaya_operasional'] ?? 0);
    }
    $biayaLainUsahaPrint = (float) ($data['biaya_lainnya'] ?? 0);

    $keuntunganUsahaPrint = $omzetUsahaPrint
        - $hppUsahaPrint
        - $biayaTkUsahaPrint
        - $biayaOpsUsahaPrint
        - $biayaLainUsahaPrint;

    // Gunakan kembali total pengeluaran rutin yang sudah dihitung sekali oleh hitungAnalisisUsahaDanRepayment().
    $monthly_expense = (float) ($usahaPrintEval['total_pengeluaran_rutin'] ?? 0);
    $pendapatanBersihPrint = ($keuntunganUsahaPrint + $pendapatanLainPrint) - $monthly_expense;
    $repaymentCapacityPrint = max(0.0, round($pendapatanBersihPrint * 0.75, 2));

    $rcSyncedPrint = (float) ($data['repayment_capacity'] ?? 0);
    if ($rcSyncedPrint > 0) {
        $repaymentCapacityPrint = $rcSyncedPrint;
    }

    $monthly_income = $keuntunganUsahaPrint + $pendapatanLainPrint;
    $remaining_capacity = $repaymentCapacityPrint;

    $usahaPrintEval['omzet_per_bulan'] = round($omzetUsahaPrint, 2);
    $usahaPrintEval['hpp'] = round($hppUsahaPrint, 2);
    $usahaPrintEval['biaya_tenaga_kerja'] = round($biayaTkUsahaPrint, 2);
    $usahaPrintEval['biaya_operasional_usaha'] = round($biayaOpsUsahaPrint, 2);
    $usahaPrintEval['biaya_lainnya'] = round($biayaLainUsahaPrint, 2);
    $usahaPrintEval['keuntungan_bersih_usaha'] = round($keuntunganUsahaPrint, 2);
    $usahaPrintEval['pendapatan_bersih'] = round($pendapatanBersihPrint, 2);
    $usahaPrintEval['persen_repayment'] = 75.0;
    $usahaPrintEval['dasar_repayment'] = 'net_cashflow';
    $usahaPrintEval['repayment_capacity_dihitung'] = round($repaymentCapacityPrint, 2);
    $usahaPrintEval['repayment_capacity'] = round($repaymentCapacityPrint, 2);
}

// Total collateral value (konsisten menjumlahkan seluruh agunan: tanah, kendaraan, emas, cash collateral)
$total_collateral = 0;
$total_collateral_pasar = 0;
$total_collateral_likuidasi = 0;
foreach ($jaminan_tanah as $jt) {
    $tPasar = floatval($jt['nilai_pasar'] ?? 0);
    $tTaksasi = (isset($jt['tipe_valuasi']) && $jt['tipe_valuasi'] === 'manual' && floatval($jt['nilai_taksasi_manual'] ?? 0) > 0)
        ? floatval($jt['nilai_taksasi_manual'])
        : (floatval($jt['nilai_taksasi'] ?? 0) > 0 ? floatval($jt['nilai_taksasi']) : $tPasar);
    $tLik = floatval($jt['nilai_likuidasi'] ?? 0) > 0 ? floatval($jt['nilai_likuidasi']) : ($tPasar * 0.55);
    $total_collateral_pasar += $tPasar;
    $total_collateral += $tTaksasi;
    $total_collateral_likuidasi += $tLik;
}
foreach ($jaminan_kendaraan as $jk) {
    $kPasar = floatval($jk['nilai_pasar'] ?? 0);
    $kTaksasi = (isset($jk['tipe_valuasi']) && $jk['tipe_valuasi'] === 'manual' && floatval($jk['nilai_taksasi_manual'] ?? 0) > 0)
        ? floatval($jk['nilai_taksasi_manual'])
        : (floatval($jk['nilai_taksasi'] ?? 0) > 0 ? floatval($jk['nilai_taksasi']) : ($kPasar * 0.70));
    $kLik = floatval($jk['nilai_likuidasi'] ?? 0) > 0 ? floatval($jk['nilai_likuidasi']) : ($kTaksasi * 0.70);
    $total_collateral_pasar += $kPasar;
    $total_collateral += $kTaksasi;
    $total_collateral_likuidasi += $kLik;
}
foreach ($jaminan_emas as $je) {
    $ePasar = floatval($je['nilai_pasar'] ?? 0);
    $eTaksasi = floatval($je['nilai_taksasi'] ?? 0) > 0 ? floatval($je['nilai_taksasi']) : $ePasar;
    $eLik = floatval($je['nilai_likuidasi'] ?? 0) > 0 ? floatval($je['nilai_likuidasi']) : $eTaksasi;
    $total_collateral_pasar += $ePasar;
    $total_collateral += $eTaksasi;
    $total_collateral_likuidasi += $eLik;
}
foreach ($jaminan_cc as $jcc) {
    $cPasar = floatval($jcc['nilai_nominal'] ?? 0);
    $cTaksasi = floatval($jcc['nilai_taksasi'] ?? 0) > 0 ? floatval($jcc['nilai_taksasi']) : $cPasar;
    $total_collateral_pasar += $cPasar;
    $total_collateral += $cTaksasi;
    $total_collateral_likuidasi += $cTaksasi;
}

$neracaPrintEval = $neraca_data
    ? hitungNeracaSebelumDanSesudah($neraca_data, $loan_amount, (string)($data['tujuan_kredit'] ?? ''))
    : hitungNeracaSebelumDanSesudah([], $loan_amount, (string)($data['tujuan_kredit'] ?? ''));

$scoringPrintEval = hitungScoring5CBankWonosobo([
    'character_score' => (int)($print_6c['character_score'] ?? 0),
    'capacity_score' => (int)($print_6c['capacity_score'] ?? 0),
    'capital_score' => (int)($print_6c['capital_score'] ?? 0),
    'condition_score' => (int)($print_6c['condition_score'] ?? 0),
    'collateral_score' => (int)($print_6c['collateral_score'] ?? 0),
    'repayment_capacity' => $remaining_capacity,
    'angsuran' => $monthly_installment,
    'total_aktiva' => $neracaPrintEval['sebelum']['total_aktiva'],
    'total_hutang' => $neracaPrintEval['sebelum']['total_kewajiban'],
    'nilai_taksasi_jaminan' => $total_collateral,
    'plafon' => $loan_amount,
]);

// Calculate ratios
$debt_income_ratio = $monthly_income > 0 ? ($monthly_installment / $monthly_income) * 100 : 0;
// LTV Ratio (Loan to Value terhadap total taksasi agunan)
$ltv_ratio = $loan_amount > 0 && $total_collateral > 0 ? ($loan_amount / $total_collateral) * 100 : 0;

// Risk Level (mengikuti profil risiko MASTER NASABAH atau hasil SCORE 5C untuk UMUM)
$risk_level = !empty($data['profil_risiko']) ? strtoupper(trim((string)$data['profil_risiko'])) : 'SEDANG';
if (empty($data['profil_risiko'])) {
    if ($jenis_template_print === 'PERANGKAT_DESA') {
        if ($remaining_capacity < $monthly_installment) {
            $risk_level = 'TINGGI';
        } elseif ($debt_income_ratio <= 50 && $remaining_capacity >= $monthly_installment) {
            $risk_level = 'RENDAH';
        }
    } else {
        $scoreForRisk = (float) ($scoringPrintEval['weighted_score'] ?? 0);
        if ($scoreForRisk >= 4.0 && $remaining_capacity >= $monthly_installment) {
            $risk_level = 'RENDAH';
        } elseif ($scoreForRisk >= 3.0) {
            $risk_level = 'SEDANG';
        } elseif ($scoreForRisk > 0 || $remaining_capacity < $monthly_installment) {
            $risk_level = 'TINGGI';
        }
    }
}

// Build approval map from query results
$approval_map = [];
$legacy_role_aliases = [
    'kabag' => 'kabag_kredit',
    'kasubag' => 'kasubag_analis',
    'kabag_analis' => 'kabag_kredit',
    'kadiv' => 'kadiv_bisnis',
    'kadiv_kredit' => 'kadiv_bisnis',
    'direksi' => 'direktur_utama'
];

$normalizeApprovalRoleForPrint = static function ($role) use ($legacy_role_aliases) {
    $role = strtolower(trim((string) $role));
    return $legacy_role_aliases[$role] ?? $role;
};

$approval_latest = [];
$approval_approved = [];

foreach ((array)$approvals as $a) {
    $normalized_role = $normalizeApprovalRoleForPrint($a['level_approval'] ?? '');
    if ($normalized_role === '') {
        continue;
    }

    if (!isset($approval_latest[$normalized_role]) || (int)($a['id_approval'] ?? 0) > (int)($approval_latest[$normalized_role]['id_approval'] ?? 0)) {
        $approval_latest[$normalized_role] = $a;
    }

    if (($a['keputusan'] ?? '') === 'setuju') {
        if (!isset($approval_approved[$normalized_role]) || (int)($a['id_approval'] ?? 0) > (int)($approval_approved[$normalized_role]['id_approval'] ?? 0)) {
            $approval_approved[$normalized_role] = $a;
        }
    }
}

// Use approved-only map for status/timeline
$approval_map = $approval_approved;
$approval_map_no_kepatuhan = array_filter($approval_map, static function ($entry, $role) {
    return strtolower((string) $role) !== 'kepatuhan';
}, ARRAY_FILTER_USE_BOTH);

$approval_chain_roles = getApprovalChainRoles($pdo, $loan_amount);
// Kepatuhan dinilai terpisah melalui assessment_kepatuhan.
// Untuk cetakan status final, jangan hitung kepatuhan sebagai bagian dari approval_kredit chain.
$approval_chain_roles = array_values(array_filter($approval_chain_roles, static function ($role) {
    return $role !== 'kepatuhan';
}));

// Determine if all required approvals along the active chain are completed
$semua_disetujui = true;
foreach ($approval_chain_roles as $role) {
    if (!isset($approval_approved[$role])) {
        $semua_disetujui = false;
        break;
    }
}

if (strtolower(trim((string)($data['status_pengajuan'] ?? ''))) === 'disetujui'
    || strtolower(trim((string)($data['posisi_saat_ini'] ?? ''))) === 'selesai') {
    $semua_disetujui = true;
}

if ($semua_disetujui) {
    $teks_status = '✓ DISETUJUI';
    $dok_status_formal = '✓ DISETUJUI UNTUK DICAIRKAN';
    $warna_status = '#15803d'; // green
    $warna_status_formal = '#155724'; // dark green
    $bg_status_formal = '';
} else {
    $teks_status = '⏳ MENUNGGU';
    $dok_status_formal = '⏳ MENUNGGU PERSETUJUAN';
    $warna_status = '#d97706'; // amber
    $warna_status_formal = '#856404'; // dark amber
    $bg_status_formal = 'background-color: #fff3cd; padding: 4px 8px; border-radius: 4px; display: inline-block;';
}

// Fetch master pejabat data for all roles
$stmt_pejabat = $pdo->prepare("
    SELECT id_pejabat, role, nama, jabatan, tanda_tangan, stempel, status 
    FROM master_pejabat 
    ORDER BY FIELD(role, 'analis', 'kasubag_analis', 'kabag_kredit', 'kadiv_bisnis', 'direktur_utama')");
$stmt_pejabat->execute();
$pejabat_data = $stmt_pejabat->fetchAll(PDO::FETCH_ASSOC);

$pejabat_by_role = [];
foreach ($pejabat_data as $p) {
    $pejabat_by_role[$p['role']] = $p;
}

$defaults = [
    'analis' => ['title' => 'Analis', 'full_title' => 'Analis Kredit'],
    'kasubag_analis' => ['title' => 'Kasubag Analis', 'full_title' => 'Kasubag Analis'],
    'kabag_kredit' => ['title' => 'Kabag Kredit', 'full_title' => 'Kepala Bagian Kredit'],
    'kadiv_bisnis' => ['title' => 'Kadiv Bisnis', 'full_title' => 'Kepala Divisi Bisnis'],
    'direktur_utama' => ['title' => 'Direktur Utama', 'full_title' => 'Direktur Utama']
];

$roleDisplayTitles = [
    'analis' => 'Analis Kredit',
    'kasubag_analis' => 'Kepala Subbagian Analis',
    'kepatuhan' => 'Kepatuhan',
    'kabag_kredit' => 'Kepala Bagian Kredit',
    'kadiv_bisnis' => 'Kepala Divisi Bisnis',
    'direktur_utama' => 'Direktur Utama'
];

// ATURAN BISNIS: Direktur Utama HANYA masuk TTD jika plafon >= 500 juta.
// Cuti pejabat TIDAK menambahkan Direktur Utama ke TTD.
// Signature sequence dibangun murni dari approval records yang ada.

$timeline_roles = $approval_chain_roles;
$signature_roles = buildPrintSignatureSequence($approval_map_no_kepatuhan, $pejabat_by_role, $roleDisplayTitles);

// Bertahap: Analis yang menginput selalu muncul TTD-nya sejak awal (termasuk draft);
// pejabat lain (Kasubag Analis, Kabag Kredit, Kadiv Bisnis, Dirut) baru muncul setelah approval 'setuju',
// dan Kepatuhan tidak dimunculkan di TTD.
$hasAnalisSig = false;
foreach ($signature_roles as $sItem) {
    if (strtolower((string) ($sItem['role'] ?? '')) === 'analis') {
        $hasAnalisSig = true;
        break;
    }
}
if (!$hasAnalisSig) {
    $analisInfo = $pejabat_by_role['analis'] ?? null;
    $analisNama = trim((string) ($analisInfo['nama'] ?? ''));
    if ($analisNama === '') {
        $analisNama = trim((string) ($data['nama_analis'] ?? ($data['nama_input'] ?? 'Analis Kredit')));
    }
    if ($analisNama === '') {
        $analisNama = 'Analis Kredit';
    }
    $analisTgl = !empty($data['submitted_at']) ? $data['submitted_at'] : ($data['tanggal_pengajuan'] ?? null);
    array_unshift($signature_roles, [
        'id_pejabat' => $analisInfo['id_pejabat'] ?? null,
        'role' => 'analis',
        'stage_role' => 'analis',
        'nama' => $analisNama,
        'jabatan' => $analisInfo['jabatan'] ?? ($roleDisplayTitles['analis'] ?? 'Analis Kredit'),
        'tanda_tangan' => $analisInfo['tanda_tangan'] ?? null,
        'stempel' => $analisInfo['stempel'] ?? null,
        'approval_entry' => !empty($analisTgl) ? ['tanggal_approval' => $analisTgl] : null,
        'acting_for' => '',
        'original_role' => 'analis',
        'display_title' => $roleDisplayTitles['analis'] ?? 'Analis Kredit',
    ]);
}

$ttd_replacement_note = '';

// Paper styles
$paper_styles = [
    'A4' => [
        'name' => 'A4 (210mm × 297mm)',
        'width' => '210mm',
        'height' => '297mm',
        'margin' => '1.5cm'
    ],
    'F4' => [
        'name' => 'F4 Foolscap (210mm × 330mm)',
        'width' => '210mm',
        'height' => '330mm',
        'margin' => '1.5cm'
    ]
];

$paper = $paper_styles[$paper_size];

// Determine back URL based on page source and user role
$back_url = 'detail.php?id=' . $id; // default

if ($from === 'dashboard' || $from === 'riwayat') {
    // Determine dashboard URL based on user role
    $role_dashboards = [
        'analis' => 'analis/dashboard.php',
        'kabag_analis' => 'kabag_analis/dashboard.php',
        'kabag_kredit' => 'kabag_kredit/dashboard.php',
        'kadiv_kredit' => 'kadiv_kredit/dashboard.php',
        'direksi' => 'direksi/dashboard.php',
        'admin' => 'admin/dashboard.php'
    ];
    
    $user_role = $_SESSION['role'] ?? 'analis';
    $back_url = isset($role_dashboards[$user_role]) ? $role_dashboards[$user_role] : 'detail.php?id=' . $id;
}

$scoreRows = [
    ['label' => 'Character', 'key' => 'character_score', 'note_key' => 'catatan_character'],
    ['label' => 'Capacity', 'key' => 'capacity_score', 'note_key' => 'catatan_capacity'],
    ['label' => 'Capital', 'key' => 'capital_score', 'note_key' => 'catatan_capital'],
    ['label' => 'Collateral', 'key' => 'collateral_score', 'note_key' => 'catatan_collateral'],
    ['label' => 'Condition', 'key' => 'condition_score', 'note_key' => 'catatan_condition'],
    ['label' => 'Constraint', 'key' => 'constraint_score', 'note_key' => 'catatan_constraint_risk'],
];

$analisa_6c_total = (float) ($scoringPrintEval['weighted_score'] ?? 0);
if ($analisa_6c_total <= 0) {
    $sum6c = 0;
    foreach ($scoreRows as $row) {
        $sum6c += (int)($print_6c[$row['key']] ?? 0);
    }
    $analisa_6c_total = count($scoreRows) > 0 ? round($sum6c / count($scoreRows), 2) : 0;
}
$rekomendasi_6c = $normalizePrintText($print_6c['keputusan_score'] ?? $print_6c['rekomendasi'] ?? $scoringPrintEval['keputusan'] ?? '-', 'Belum ada rekomendasi');

// ===== PREPARE PRINT DATA =====
$nama_pemohon = htmlspecialchars($data['nama_lengkap'] ?? $data['nama_debitur'] ?? $data['nama_pemohon'] ?? '-');
$cetak_timestamp = date('d F Y') . ' pukul ' . date('H:i:s');
$tgl_analisa_print = !empty($data['tanggal_analisa']) ? date('d/m/Y', strtotime((string)$data['tanggal_analisa'])) : '-';
$nomor_dokumen = 'NK.' . str_pad((string)($data['id_pengajuan'] ?? '0'), 5, '0', STR_PAD_LEFT) . '/' . (!empty($data['tanggal_analisa']) ? date('Y', strtotime((string)$data['tanggal_analisa'])) : date('Y'));
$pengajuan_label = 'Pengajuan_' . strtoupper(str_replace(' ', '_', $data['nama_lengkap'] ?? $data['nama_debitur'] ?? 'UNKNOWN')) . '_' . (!empty($data['tanggal_analisa']) ? date('Ymd', strtotime((string)$data['tanggal_analisa'])) : date('Ymd'));

$jenis_pek = $data['jenis_pekerjaan'] ?? 'umum';
$is_pegawai = in_array($jenis_pek, ['pppk', 'perangkat_desa'], true) || $jenis_template_print === 'PERANGKAT_DESA';

// Hitung usia tepat berdasarkan tanggal_lahir & tanggal_analisa (single source of truth)
$usiaObjPrint = hitungUsiaPadaTanggal($data['tanggal_lahir'] ?? '', $data['tanggal_analisa'] ?? null);
$usia_tercetak = $usiaObjPrint['label_panjang'] !== '-' ? $usiaObjPrint['label_panjang'] : '-';
$cif_tercetak = trim((string)($data['cif'] ?? ''));
if ($cif_tercetak === '') {
    $cif_tercetak = '-';
}

$sisa_masa_kerja_tercetak = '-';
if ($is_pegawai) {
    $tgl_akhir_kontrak = trim((string)($data['departemen_bagian'] ?? $data['pppk_tgl_akhir'] ?? $data['desk_tgl_akhir'] ?? ''));
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $tgl_akhir_kontrak)) {
        try {
            $today = new DateTime('today');
            $akhir = new DateTime($tgl_akhir_kontrak);
            if ($akhir > $today) {
                $diff = $today->diff($akhir);
                $parts = [];
                if ($diff->y > 0) $parts[] = $diff->y . ' Tahun';
                if ($diff->m > 0) $parts[] = $diff->m . ' Bulan';
                if (empty($parts)) $parts[] = '< 1 Bulan';
                $sisa_masa_kerja_tercetak = implode(' ', $parts);
            } else {
                $sisa_masa_kerja_tercetak = 'Sudah Berakhir';
            }
        } catch (Exception $e) {
            $sisa_masa_kerja_tercetak = $data['lama_usaha'] ?? '-';
        }
    } else {
        $sisa_masa_kerja_tercetak = $data['lama_usaha'] ?? '-';
    }
} else {
    $sisa_masa_kerja_tercetak = $data['lama_usaha'] ?? '-';
}

// Agunan description (sesuai kolom DB real: jenis_surat / nomor_surat, merk / no_polisi / tahun_pembuatan)
$has_agunan_tambahan = !empty($jaminan_tanah) || !empty($jaminan_kendaraan) || !empty($jaminan_emas) || !empty($jaminan_cc);
$agunan_desc = ($is_pegawai && !$has_agunan_tambahan) ? 'Tanpa Agunan Tambahan (Jaminan SK)' : 'Tanpa Agunan / Tidak Tersedia';
$agunan_items = [];
if (!empty($jaminan_tanah)) {
    foreach ($jaminan_tanah as $idxTanah => $jt) {
        $labelTanah = count($jaminan_tanah) > 1 ? 'Tanah/Bangunan ' . ($idxTanah + 1) . ': ' : '';
        $agunan_items[] = $labelTanah . trim(($jt['jenis_surat'] ?? 'SHM') . ' ' . ($jt['nomor_surat'] ?? $jt['jenis_sertifikat'] ?? '')) . ' a.n ' . ($jt['atas_nama'] ?? '-');
    }
}
if (!empty($jaminan_kendaraan)) {
    $totalKend = count($jaminan_kendaraan);
    foreach ($jaminan_kendaraan as $idxKend => $jk) {
        $labelKend = $totalKend > 1 ? 'Kendaraan ' . ($idxKend + 1) . ': ' : '';
        $merkTipe = trim(($jk['merk'] ?? 'Kendaraan') . ' ' . ($jk['tipe'] ?? ''));
        $tahunNopol = trim(($jk['tahun_pembuatan'] ?? $jk['tahun'] ?? '-') . ', ' . ($jk['no_polisi'] ?: ($jk['no_bpkb'] ?? '-')));
        $agunan_items[] = $labelKend . $merkTipe . ' (' . $tahunNopol . ')';
    }
}
if (!empty($jaminan_emas)) {
    foreach ($jaminan_emas as $je) {
        $agunan_items[] = 'Emas ' . ($je['berat'] ?? '') . ' gram';
    }
}
if (!empty($jaminan_cc)) {
    foreach ($jaminan_cc as $jcc) {
        $agunan_items[] = 'Deposito/Bilyet ' . ($jcc['nomor_bilyet'] ?? '-');
    }
}
if (!empty($agunan_items)) {
    $agunan_desc = implode('; ', $agunan_items);
} elseif (!empty($data['jaminan']) && trim((string)$data['jaminan']) !== '') {
    $agunan_desc = $data['jaminan'];
}

// Sistem angsuran display
$sistem_bunga_display = $sistem_angsuran_norm;
if ($sistem_angsuran_norm === 'ANUITAS') {
    $sistem_bunga_display = 'ANUITAS (PMT)';
} elseif ($sistem_angsuran_norm === 'FLAT') {
    $sistem_bunga_display = 'FLAT';
} elseif ($sistem_angsuran_norm === 'TEMPO') {
    $sistem_bunga_display = 'TEMPO (Pokok di Jatuh Tempo)';
} elseif ($sistem_angsuran_norm === 'TEMPO MENURUN') {
    $sistem_bunga_display = 'TEMPO MENURUN (Bunga Sisa Pokok)';
}

// Kelayakan kredit
$kelayakan_kredit = $scoringPrintEval['keputusan'] ?? (($analisa_6c_total >= 4.0) ? 'LAYAK' : (($analisa_6c_total >= 3.0) ? 'LAYAK DENGAN SYARAT' : 'TIDAK LAYAK'));
if ($jenis_template_print === 'PERANGKAT_DESA') {
    $status_pembayaran_komite = ($remaining_capacity > 0 && $remaining_capacity >= $monthly_installment) ? 'LAYAK' : 'TIDAK LAYAK';
    if ($status_pembayaran_komite === 'TIDAK LAYAK') {
        $kelayakan_kredit = 'TIDAK LAYAK';
        if (empty(trim((string) ($rekomendasi_6c ?? ''))) || $rekomendasi_6c === '-' || stripos((string) $rekomendasi_6c, 'Layak Disetujui') !== false) {
            $rekomendasi_6c = 'Tidak Layak / Perlu Pertimbangan';
        }
    }
}

// Build timeline data including kepatuhan
$timeline_full_roles = ['analis', 'kasubag_analis', 'kepatuhan', 'kabag_kredit', 'kadiv_bisnis', 'direktur_utama'];
$timeline_data = [];
foreach ($timeline_full_roles as $tRole) {
    $entry = null;
    if ($tRole === 'kepatuhan') {
        $entry = $approval_latest['kepatuhan'] ?? null;
        $pejabat = $pejabat_by_role['kepatuhan'] ?? null;
        $nama = $pejabat['nama'] ?? ($entry['nama_approver'] ?? 'Petugas Kepatuhan');
    } else {
        $entry = $approval_approved[$tRole] ?? ($approval_latest[$tRole] ?? null);
        $pejabat = $pejabat_by_role[$tRole] ?? null;
        $nama = $pejabat['nama'] ?? ($entry['nama_approver'] ?? '-');
    }

    $isApproved = false;
    if ($tRole === 'kepatuhan') {
        $isApproved = (isset($approval_approved['kepatuhan'])) ||
            ($compliance_data && strtolower((string)($compliance_data['status'] ?? '')) === 'comply');
        if (!$isApproved && $entry && strtolower((string)($entry['keputusan'] ?? '')) === 'setuju') {
            $isApproved = true;
        }
    } else {
        $isApproved = isset($approval_approved[$tRole]);
    }

    $tanggal = '';
    if ($entry && !empty($entry['tanggal_approval'])) {
        $tanggal = date('d-m-Y H:i', strtotime($entry['tanggal_approval']));
    }

    $timeline_data[] = [
        'role' => $tRole,
        'title' => $roleDisplayTitles[$tRole] ?? ucwords(str_replace('_', ' ', $tRole)),
        'nama' => $nama,
        'approved' => $isApproved,
        'tanggal' => $tanggal,
    ];
}

// Signature roles for keputusan page
$ttd_data = [];
foreach ($signature_roles as $sig) {
    $app = $sig['approval_entry'] ?? null;
    $tgl_ttd = '';

    if ($app && !empty($app['tanggal_approval'])) {
        $tgl_ttd = date('d/m/Y', strtotime($app['tanggal_approval']));
    } else {
        $tgl_ttd = date('d/m/Y');
    }

    $title = $sig['display_title'] ?? $sig['jabatan'] ?? '';
    if (empty($title)) {
        $title = str_replace('_', ' ', $sig['role'] ?? '');
    }

    $ttd_data[] = [
        'title' => strtoupper((string)$title),
        'nama' => strtoupper((string)($sig['nama'] ?? '-')),
        'tanggal' => $tgl_ttd,
    ];
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cetak Pengajuan Kredit - <?= $nama_pemohon ?></title>
    <style>
        :root {
            --bw-blue: #0f3f84;
            --bw-blue-soft: #eaf1fb;
            --bw-blue-2: #1a4d8f;
            --bw-gold: #d8b566;
            --bw-gold-soft: #fff3d6;
            --bw-text: #1f2937;
            --bw-muted: #64748b;
            --bw-line: #d7e2ef;
            --bw-success: #1e8e4a;
            --bw-warning: #d97706;
            --bw-danger: #c0392b;
            --bw-bg: #f3f4f6;
        }

        * { box-sizing: border-box; margin: 0; padding: 0; }
        html, body {
            background: var(--bw-bg);
            color: var(--bw-text);
            font-family: 'Segoe UI', Arial, Helvetica, sans-serif;
            font-size: 12px;
            line-height: 1.4;
        }

        .print-page {
            max-width: 780px;
            margin: 20px auto;
            background: #fff;
            padding: 20px 28px 16px;
            box-shadow: 0 1px 6px rgba(0,0,0,0.08);
            position: relative;
        }

        /* ===== TOP META ===== */
        .topmeta {
            display: flex;
            justify-content: space-between;
            align-items: center;
            font-size: 10px;
            color: var(--bw-muted);
            margin-bottom: 6px;
            font-weight: 600;
        }

        /* ===== BANK HEADER — HORIZONTAL ===== */
        .bank-header {
            display: flex;
            align-items: center;
            gap: 14px;
            padding: 6px 0;
        }

        .bank-logo {
            flex-shrink: 0;
            width: 64px;
            height: 64px;
        }

        .bank-logo img,
        .bank-logo svg {
            width: 100%;
            height: 100%;
            object-fit: contain;
        }

        .bank-text {
            flex: 1;
            text-align: center;
        }

        .bank-text .bank-name {
            font-size: 20px;
            font-weight: 900;
            color: var(--bw-blue);
            letter-spacing: 0.02em;
            text-transform: uppercase;
            line-height: 1.15;
        }

        .bank-text .bank-addr {
            font-size: 10px;
            color: var(--bw-muted);
            margin-top: 3px;
            line-height: 1.5;
        }

        .rule {
            border: none;
            border-top: 2.5px solid #1e2a39;
            margin: 8px 0;
        }

        /* ===== DOCUMENT INFO ===== */
        .doc-info {
            display: flex;
            justify-content: space-between;
            font-size: 11.5px;
            margin-bottom: 2px;
            line-height: 1.6;
        }

        .doc-info .left strong {
            font-weight: 700;
        }

        .doc-title {
            text-align: center;
            font-size: 20px;
            font-weight: 800;
            color: var(--bw-blue);
            text-transform: uppercase;
            letter-spacing: 0.04em;
            margin: 14px 0 12px;
        }

        /* ===== STATUS BANNER ===== */
        .status-banner {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 5px 14px;
            font-weight: 700;
            font-size: 11px;
            text-transform: uppercase;
            letter-spacing: 0.02em;
            margin-bottom: 14px;
            border-radius: 3px;
        }

        .status-banner.waiting {
            background: #fff3cd;
            color: #856404;
            border: 1px solid #e0c777;
        }

        .status-banner.approved {
            background: #d4edda;
            color: #155724;
            border: 1px solid #a3d9b1;
        }

        /* ===== SECTION BOX ===== */
        .section-box {
            margin-bottom: 14px;
            border: 1px solid var(--bw-line);
            background: #fff;
        }

        .section-head {
            background: linear-gradient(180deg, #0d3d7a, #123c7e);
            color: #fff;
            padding: 8px 12px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            font-size: 11.5px;
            display: flex;
            align-items: center;
            gap: 6px;
        }

        .section-head.light {
            background: linear-gradient(180deg, #1e5ead, #19529a);
        }

        .section-head.warning {
            background: linear-gradient(180deg, #c0392b, #a93226);
        }

        .section-head.gold {
            background: linear-gradient(180deg, #8B7D3C, #6B5D2C);
        }

        /* ===== SUMMARY PANEL (Ringkasan Eksekutif) ===== */
        .summary-panel {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 8px;
            padding: 10px;
            background: #f4f8ff;
            border: 1px solid var(--bw-line);
            margin-bottom: 14px;
        }

        .mini-card {
            background: #fff;
            border: 1px solid var(--bw-line);
            padding: 8px 10px;
        }

        .mini-label {
            font-size: 9px;
            letter-spacing: 0.08em;
            text-transform: uppercase;
            color: var(--bw-muted);
            font-weight: 700;
            margin-bottom: 5px;
        }

        .mini-value {
            font-size: 13px;
            font-weight: 700;
            color: var(--bw-text);
            word-break: break-word;
        }

        .color-green { color: var(--bw-success) !important; }
        .color-amber { color: var(--bw-warning) !important; }
        .color-red { color: var(--bw-danger) !important; }
        .color-blue { color: var(--bw-blue) !important; }

        .badge {
            display: inline-block;
            padding: 2px 10px;
            border-radius: 3px;
            font-weight: 700;
            font-size: 11px;
            text-transform: uppercase;
        }

        .badge-danger { background: #fce4ec; color: #c0392b; border: 1px solid #f5c6cb; }
        .badge-success { background: #d4edda; color: #155724; border: 1px solid #a3d9b1; }
        .badge-warning { background: #fff3cd; color: #856404; border: 1px solid #e0c777; }

        /* ===== FINANCIAL BOX ===== */
        .financial-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 0;
            border: 1px solid #d9d2a8;
            background: #f8fbe7;
        }

        .kpi {
            padding: 8px 10px;
            border-right: 1px solid #d9d2a8;
        }
        .kpi:last-child { border-right: none; }

        .kpi label {
            display: block;
            font-size: 9px;
            color: var(--bw-muted);
            letter-spacing: 0.06em;
            text-transform: uppercase;
            margin-bottom: 5px;
            font-weight: 600;
        }

        .kpi strong {
            font-size: 12px;
            color: var(--bw-text);
            font-weight: 700;
        }

        .budget-table {
            width: 100%;
            border-collapse: collapse;
        }

        .budget-table td {
            padding: 7px 10px;
            border-top: 1px solid var(--bw-line);
            font-size: 12px;
        }

        .budget-table td:first-child {
            width: 55%;
            font-weight: 600;
            color: var(--bw-text);
            background: #dfeefe;
            text-align: right;
            padding-right: 20px;
        }

        .budget-table td:last-child {
            text-align: right;
            font-weight: 700;
            color: var(--bw-blue);
            background: #ebf4ff;
        }

        /* ===== DETAIL TABLE ===== */
        .detail-table {
            width: 100%;
            border-collapse: collapse;
            background: #fff;
        }

        .detail-table th,
        .detail-table td {
            border: 1px solid var(--bw-line);
            padding: 6px 10px;
            font-size: 11.5px;
            vertical-align: top;
            word-break: break-word;
        }

        .detail-table th {
            color: var(--bw-text);
            background: #f6f9ff;
            font-weight: 700;
            text-align: left;
            width: 22%;
        }

        .detail-table td {
            background: #fff;
        }

        /* 2-column table for Rincian */
        .rincian-table {
            width: 100%;
            border-collapse: collapse;
            background: #fff;
        }

        .rincian-table th,
        .rincian-table td {
            border: 1px solid var(--bw-line);
            padding: 7px 10px;
            font-size: 11.5px;
            vertical-align: top;
        }

        .rincian-table th {
            background: #f6f9ff;
            font-weight: 700;
            text-align: left;
            width: 35%;
            color: var(--bw-text);
        }

        .rincian-table td {
            background: #fff;
        }

        .rincian-table .val-highlight {
            color: var(--bw-danger);
            font-weight: 700;
        }

        /* ===== 6C TABLE ===== */
        .score-table {
            width: 100%;
            border-collapse: collapse;
            background: #fff;
        }

        .score-table th,
        .score-table td {
            border: 1px solid var(--bw-line);
            padding: 7px 10px;
            font-size: 11.5px;
            vertical-align: middle;
        }

        .score-table thead th {
            background: #f6f9ff;
            font-weight: 700;
            color: var(--bw-text);
        }

        .score-table thead th:first-child { width: 30%; text-align: left; }
        .score-table thead th:nth-child(2) { width: 15%; text-align: center; }
        .score-table thead th:nth-child(3) { text-align: left; }

        .score-table tbody td:first-child { font-weight: 700; }
        .score-table tbody td:nth-child(2) { text-align: center; font-weight: 700; }
        .score-table tbody td:nth-child(3) { color: var(--bw-success); font-weight: 600; }

        .score-table tfoot th { text-align: right; font-weight: 700; background: #f6f9ff; }
        .score-table tfoot td { font-weight: 700; }
        .score-table tfoot td:first-of-type { text-align: center; color: var(--bw-blue); }

        /* ===== KESIMPULAN TABLE ===== */
        .kesimpulan-table {
            width: 100%;
            border-collapse: collapse;
            background: #fff;
        }

        .kesimpulan-table th,
        .kesimpulan-table td {
            border: 1px solid var(--bw-line);
            padding: 8px 12px;
            font-size: 11.5px;
            vertical-align: top;
        }

        .kesimpulan-table th {
            background: #f6f9ff;
            font-weight: 600;
            text-align: left;
            width: 28%;
            color: var(--bw-text);
        }

        .rekomendasi-box {
            background: #d4edda;
            color: #155724;
            padding: 6px 14px;
            font-weight: 800;
            font-size: 13px;
            text-transform: uppercase;
            margin-bottom: 8px;
            border-left: 4px solid #28a745;
        }

        .catatan-box {
            margin-top: 6px;
            font-style: italic;
            font-size: 11px;
            color: #555;
        }

        .note-analis-box {
            margin-top: 6px;
            padding: 5px 10px;
            background: #fff3cd;
            border-left: 4px solid #ffc107;
            font-size: 11px;
        }

        .note-analis-box strong {
            display: block;
            font-size: 10px;
            text-decoration: underline;
            margin-bottom: 2px;
        }

        /* ===== APPROVAL TIMELINE GRID ===== */
        .approval-grid {
            display: grid;
            grid-template-columns: repeat(5, 1fr);
            gap: 8px;
            padding: 10px;
            background: #f5f9ff;
        }

        .approval-card {
            background: #fff;
            border: 1px solid var(--bw-line);
            padding: 8px 10px;
            display: flex;
            flex-direction: column;
            min-height: 110px;
            border-left: 4px solid #ccc;
        }

        .approval-card.is-approved {
            border-left-color: var(--bw-success);
            background: #f0faf4;
        }

        .approval-card.is-kepatuhan-approved {
            border-left-color: #17a2b8;
            background: #f0f9fb;
        }

        .approval-card.is-pending {
            border-left-color: var(--bw-warning);
            background: #fffcf0;
        }

        .approval-role {
            font-size: 10px;
            font-weight: 800;
            color: var(--bw-blue);
            text-transform: uppercase;
            line-height: 1.3;
            border-bottom: 1px dashed #ddd;
            padding-bottom: 5px;
            margin-bottom: 5px;
        }

        .approval-name {
            font-size: 11px;
            font-weight: 700;
            color: var(--bw-text);
            margin-bottom: auto;
            padding-bottom: 6px;
        }

        .approval-status {
            font-size: 10px;
            font-weight: 700;
            display: flex;
            align-items: center;
            gap: 4px;
            margin-top: 4px;
        }

        .approval-status.ok { color: var(--bw-success); }
        .approval-status.pending { color: var(--bw-warning); }

        .approval-date {
            font-size: 9px;
            color: var(--bw-muted);
            margin-top: 3px;
            display: flex;
            align-items: center;
            gap: 3px;
        }

        /* ===== SIGNATURE BLOCK ===== */
        .signature-block {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 0;
            margin-top: 30px;
            text-align: center;
        }

        .sig-col {
            padding: 0 10px;
        }

        .sig-title {
            font-size: 11px;
            font-weight: 800;
            color: var(--bw-text);
            text-transform: uppercase;
            margin-bottom: 3px;
        }

        .sig-date {
            font-size: 10px;
            color: var(--bw-muted);
            margin-bottom: 50px;
        }

        .sig-name {
            font-size: 11px;
            font-weight: 800;
            color: var(--bw-blue);
            text-decoration: underline;
            text-transform: uppercase;
            padding-top: 4px;
        }

        /* ===== FOOTER ===== */
        .footer-note {
            margin-top: 24px;
            padding-top: 10px;
            border-top: 1px solid var(--bw-line);
            font-size: 10px;
            color: var(--bw-muted);
            text-align: center;
            line-height: 1.7;
        }

        .footer-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
        }

        .footer-warning {
            color: #c0392b;
            font-weight: 700;
            margin-top: 2px;
        }

        /* ===== PAGE BREAK ===== */
        .page-break {
            page-break-before: always;
        }

        /* ===== PRINT STYLES ===== */
        @page {
            size: <?= $paper['width'] ?> <?= $paper['height'] ?>;
            margin: <?= $paper['margin'] ?>;
        }

        @media print {
            html, body {
                background: #fff;
                -webkit-print-color-adjust: exact !important;
                print-color-adjust: exact !important;
                color-adjust: exact !important;
            }

            .print-page {
                box-shadow: none;
                max-width: none;
                width: 100%;
                margin: 0;
                padding: 0;
                page-break-inside: auto;
            }

            .page-break {
                page-break-before: always;
                margin-top: 0;
            }

            .no-print {
                display: none !important;
            }

            .section-box {
                page-break-inside: avoid;
                break-inside: avoid;
            }
            table tr {
                page-break-inside: avoid;
                break-inside: avoid;
            }
        }

        /* ===== DOKUMEN & FOTO LAMPIRAN CETAK ===== */
        .doc-print-category {
            margin-bottom: 12px;
            border: 1px solid var(--bw-line);
            border-radius: 4px;
            overflow: hidden;
            page-break-inside: avoid;
            break-inside: avoid;
        }
        .doc-print-cat-head {
            background: #f0f5fc;
            color: var(--bw-blue);
            font-weight: 700;
            font-size: 10.5px;
            padding: 6px 10px;
            border-bottom: 1px solid var(--bw-line);
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .doc-print-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 8px;
            padding: 8px;
        }
        .doc-print-item {
            border: 1px solid #dbe4f0;
            border-radius: 4px;
            padding: 6px;
            background: #fff;
            text-align: center;
            page-break-inside: avoid;
            break-inside: avoid;
        }
        .doc-print-item img {
            width: 100%;
            height: 120px;
            object-fit: cover;
            border-radius: 3px;
            display: block;
            margin-bottom: 4px;
            background: #f8fafc;
        }
        .doc-print-item-caption {
            font-size: 9px;
            color: var(--bw-text);
            font-weight: 600;
            word-break: break-word;
            line-height: 1.3;
        }
        .doc-print-item-file {
            font-size: 8px;
            color: var(--bw-muted);
            word-break: break-all;
            margin-top: 2px;
        }
        .doc-print-pdf {
            height: 84px;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            background: #f8fafc;
            border: 1px dashed #cbd5e1;
            border-radius: 3px;
            margin-bottom: 4px;
            font-size: 10px;
            font-weight: 700;
            color: var(--bw-blue);
        }
        .doc-print-empty {
            padding: 8px 10px;
            font-size: 10px;
            color: var(--bw-muted);
            font-style: italic;
        }
    </style>
</head>
<body>

<!-- ============================================================ -->
<!-- PAGE 1: LEMBAR ANALISA KREDIT                                -->
<!-- ============================================================ -->
<div class="print-page" id="page1">
    <div class="topmeta">
        <div><?= date('d/m/y, H:i') ?></div>
        <div><?= $pengajuan_label ?></div>
    </div>

    <!-- Bank Header -->
    <div class="bank-header">
        <div class="bank-logo">
            <img src="logobawon.png" alt="Logo Bank Wonosobo" style="display:block; width:100%; height:100%; object-fit:contain;">
        </div>
        <div class="bank-text">
            <div class="bank-name">PT BPR BANK WONOSOBO (PERSERODA)</div>
            <div class="bank-addr">
                Kantor Pusat: Jl. Ahmad Yani No. 160 Wonosobo 56311<br>
                Telp: (0286) 321293 &nbsp;|&nbsp; Email: bprbankwonosobo@yahoo.co.id
            </div>
        </div>
    </div>

    <hr class="rule">

    <!-- Document Info -->
    <div class="doc-info">
        <div class="left">
            <strong>Nomor Dokumen:</strong> <?= $nomor_dokumen ?><br>
            <strong>Tanggal Analisis:</strong> <?= htmlspecialchars($tgl_analisa_print) ?> &nbsp;|&nbsp; <strong>ID Pengajuan:</strong> #<?= (int)$id ?>
        </div>
        <div class="right">
            Wonosobo, <?= htmlspecialchars($tgl_analisa_print !== '-' ? $tgl_analisa_print : date('d F Y')) ?><br>
            <small>Analis: <?= htmlspecialchars($data['nama_analis'] ?? '-') ?></small>
        </div>
    </div>

    <div class="doc-title">Lembar Analisa & Komite Kredit</div>

    <!-- Status Banner -->
    <div class="status-banner <?= $semua_disetujui ? 'approved' : 'waiting' ?>">
        <?= $semua_disetujui ? '⚑ DISETUJUI' : '⏳ MENUNGGU PERSETUJUAN' ?>
    </div>

    <!-- 1. Ringkasan Eksekutif -->
    <div class="section-box" style="margin-bottom:14px;">
        <div class="section-head">1. Ringkasan Eksekutif</div>
        <div class="summary-panel" style="margin-bottom:0; border:none;">
            <div class="mini-card">
                <div class="mini-label">Pemohon</div>
                <div class="mini-value"><?= $nama_pemohon ?></div>
            </div>
            <div class="mini-card">
                <div class="mini-label">Status Kredit</div>
                <div class="mini-value <?= $semua_disetujui ? 'color-green' : 'color-amber' ?>"><?= $teks_status ?></div>
            </div>
            <div class="mini-card">
                <div class="mini-label">Plafon & Skema</div>
                <div class="mini-value">Rp <?= number_format($loan_amount, 0, ',', '.') ?><br><small><?= htmlspecialchars($sistem_angsuran_norm) ?></small></div>
            </div>
            <div class="mini-card">
                <div class="mini-label">Profil Risiko / 5C</div>
                <div class="mini-value">
                    <span class="badge <?= $risk_level === 'TINGGI' ? 'badge-danger' : ($risk_level === 'RENDAH' ? 'badge-success' : 'badge-warning') ?>"><?= htmlspecialchars($risk_level) ?></span>
                    <div style="font-size:10px;margin-top:2px;">Skor: <?= number_format($analisa_6c_total, 2) ?> (<?= htmlspecialchars($kelayakan_kredit) ?>)</div>
                </div>
            </div>
            <div class="mini-card">
                <div class="mini-label">Tenor & Bunga</div>
                <div class="mini-value color-blue"><?= htmlspecialchars((string)($data['jangka_waktu'] ?? '-')) ?> Bln / <?= htmlspecialchars((string)($data['suku_bunga'] ?? '0')) ?>% p.a.</div>
            </div>
            <?php if (false): // Disembunyikan dari cetak: Status Neraca Sesudah ?>
            <div class="mini-card">
                <div class="mini-label">Status Neraca Sesudah</div>
                <div class="mini-value" style="font-size:10px; color:<?= $neracaPrintEval['sesudah']['status'] === 'SEIMBANG' ? '#15803d' : '#b45309' ?>;">
                    <?= htmlspecialchars($neracaPrintEval['sesudah']['status']) ?>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- 2. Data Diri Pemohon -->
    <div class="section-box">
        <div class="section-head light">2. Data Diri Pemohon</div>
        <table class="detail-table">
            <tr>
                <th>Nama Debitur</th>
                <td><?= htmlspecialchars($data['nama_lengkap'] ?? $data['nama_debitur'] ?? '-') ?></td>
                <th>Jabatan</th>
                <td><?= htmlspecialchars(!empty($data['jabatan']) ? $data['jabatan'] : '-') ?></td>
            </tr>
            <tr>
                <th>Nomor CIF / ID Nasabah</th>
                <td>
                    CIF: <strong><?= htmlspecialchars($cif_tercetak) ?></strong> | ID: <?= htmlspecialchars(!empty($data['id_nasabah']) ? $data['id_nasabah'] : '-') ?>
                    <?php if ($cif_tercetak === '-'): ?>
                        <div style="font-size:9px; color:#b45309;">⚠️ CIF belum tersedia — lengkapi data CIF</div>
                    <?php endif; ?>
                </td>
                <th>Usia (per <?= htmlspecialchars($tgl_analisa_print) ?>)</th>
                <td><?= htmlspecialchars((string) $usia_tercetak) ?></td>
            </tr>
            <tr>
                <th>Nomor KTP (NIK)</th>
                <td><?= htmlspecialchars($data['nik'] ?? '-') ?></td>
                <th>Pekerjaan</th>
                <td><?= htmlspecialchars($data['pekerjaan'] ?? '-') ?></td>
            </tr>
            <tr>
                <th>TTL</th>
                <td><?= htmlspecialchars(($data['tempat_lahir'] ?? '-') . ', ' . ($data['tanggal_lahir'] ?? '-')) ?></td>
                <th>Ibu Kandung</th>
                <td><?= htmlspecialchars($data['nama_ibu_kandung'] ?? '-') ?></td>
            </tr>
            <tr>
                <th>Pasangan</th>
                <td><?= htmlspecialchars($data['nama_pasangan'] ?? '-') ?> <?= !empty($data['pekerjaan_pasangan']) ? '(' . htmlspecialchars($data['pekerjaan_pasangan']) . ')' : '' ?></td>
                <th>Tanggungan / Pinjaman Ke</th>
                <td><?= (int)($data['jumlah_tanggungan'] ?? 0) ?> Org / Ke-<?= htmlspecialchars((string)($data['pinjaman_ke'] ?? '1')) ?></td>
            </tr>
            <tr>
                <th>Alamat Nasabah</th>
                <td colspan="3"><?= htmlspecialchars($data['alamat_domisili'] ?: ($data['alamat_ktp'] ?? '-')) ?></td>
            </tr>
            <tr>
                <th>Usaha & Alamat Usaha</th>
                <td colspan="3"><?= htmlspecialchars(($data['nama_usaha'] ?? '-') . (!empty($data['alamat_usaha']) ? ' — ' . $data['alamat_usaha'] : '')) ?> (Lama: <?= htmlspecialchars($sisa_masa_kerja_tercetak) ?>)</td>
            </tr>
        </table>
    </div>

    <?php if (false): // Disembunyikan dari cetak: 3–6 & 9 Analisa Kesehatan Keuangan / RPC ?>
    <!-- 3, 4, 5, 6, 9: Analisa Kesehatan Keuangan, Rincian Penghasilan, Usaha, Pengeluaran & RPC -->
    <div class="section-box">
        <div class="section-head gold">3–6 &amp; 9. Analisa Kesehatan Keuangan, Usaha, Pengeluaran &amp; Repayment Capacity</div>
        <div class="financial-grid">
            <div class="kpi">
                <label>Keuntungan Bersih Usaha</label>
                <strong>Rp <?= number_format((float)$monthly_income, 0, ',', '.') ?></strong>
            </div>
            <div class="kpi">
                <label>Pendapatan Bersih / Bln</label>
                <strong>Rp <?= number_format((float)$usahaPrintEval['pendapatan_bersih'], 0, ',', '.') ?></strong>
            </div>
            <div class="kpi">
                <label>Repayment Capacity (75%)</label>
                <strong>Rp <?= number_format((float)$remaining_capacity, 0, ',', '.') ?></strong>
            </div>
        </div>
        <table class="budget-table">
            <?php if ((float)($data['penghasilan_profil'] ?? 0) > 0): ?>
            <tr>
                <td><strong>Penghasilan Profil Nasabah (MASTER NASABAH)</strong></td>
                <td style="text-align:right; font-weight:700;">Rp <?= number_format((float)$data['penghasilan_profil'], 0, ',', '.') ?></td>
            </tr>
            <?php endif; ?>
            <?php if (!$is_pegawai): ?>
            <tr>
                <td><strong>4–5. Analisis Usaha:</strong> Omzet (Rp <?= number_format($usahaPrintEval['omzet_per_bulan'], 0, ',', '.') ?>) &minus; HPP (Rp <?= number_format($usahaPrintEval['hpp'], 0, ',', '.') ?>) &minus; TK (Rp <?= number_format($usahaPrintEval['biaya_tenaga_kerja'], 0, ',', '.') ?>) &minus; Ops (Rp <?= number_format($usahaPrintEval['biaya_operasional_usaha'], 0, ',', '.') ?>) &minus; Sewa (Rp <?= number_format($usahaPrintEval['biaya_sewa'], 0, ',', '.') ?>) &minus; Lain (Rp <?= number_format($usahaPrintEval['biaya_lainnya'], 0, ',', '.') ?>)</td>
                <td style="text-align:right; font-weight:700;">Rp <?= number_format($usahaPrintEval['keuntungan_bersih_usaha'], 0, ',', '.') ?></td>
            </tr>
            <tr>
                <td><strong>6. Pengeluaran Rutin:</strong> RT (Rp <?= number_format($usahaPrintEval['pengeluaran_rumah_tangga'], 0, ',', '.') ?>) + Listrik/Air (Rp <?= number_format($usahaPrintEval['pengeluaran_listrik_air'], 0, ',', '.') ?>) + Sosial (Rp <?= number_format($usahaPrintEval['pengeluaran_sosial_lain'], 0, ',', '.') ?>) + Angs. Lain (Rp <?= number_format($usahaPrintEval['pengeluaran_angsuran_bank'] + $usahaPrintEval['pengeluaran_angsuran_bawon'], 0, ',', '.') ?>)</td>
                <td style="text-align:right; font-weight:700; color:#b91c1c;">Rp <?= number_format($usahaPrintEval['total_pengeluaran_rutin'], 0, ',', '.') ?></td>
            </tr>
            <tr>
                <td><strong>Pendapatan Bersih (Keuntungan Usaha &minus; Pengeluaran Rutin)</strong></td>
                <td style="text-align:right; font-weight:700;">Rp <?= number_format($usahaPrintEval['pendapatan_bersih'], 0, ',', '.') ?></td>
            </tr>
            <tr>
                <td><strong>9. Repayment Capacity (75% &times; Pendapatan Bersih) vs Angsuran (<?= htmlspecialchars($sistem_angsuran_norm) ?>)</strong></td>
                <td style="text-align:right; font-weight:700; color:<?= $remaining_capacity >= $monthly_installment ? '#15803d' : '#b91c1c' ?>;">
                    Rp <?= number_format((float)$remaining_capacity, 0, ',', '.') ?> / Angsuran: Rp <?= number_format((float)$monthly_installment, 0, ',', '.') ?>
                </td>
            </tr>
            <?php else: ?>
            <tr>
                <td>Penghasilan Tetap / Gaji &amp; Tunjangan</td>
                <td style="text-align:right;">Rp <?= number_format((float)$monthly_income, 0, ',', '.') ?></td>
            </tr>
            <tr>
                <td>Total Pengeluaran &amp; Cicilan Lain</td>
                <td style="text-align:right;">Rp <?= number_format((float)$monthly_expense, 0, ',', '.') ?></td>
            </tr>
            <tr>
                <td><?= $jenis_template_print === 'PERANGKAT_DESA' ? '<strong>Repayment Capacity (Sisa Gaji Catatan Komite) vs Angsuran Perbulan</strong>' : 'Repayment Capacity vs Angsuran' ?></td>
                <td style="text-align:right; font-weight:700; color:<?= $remaining_capacity >= $monthly_installment ? '#15803d' : '#b91c1c' ?>;">Rp <?= number_format((float)$remaining_capacity, 0, ',', '.') ?> / Angsuran: Rp <?= number_format((float)$monthly_installment, 0, ',', '.') ?></td>
            </tr>
            <?php endif; ?>
            <?php if (!empty($usahaPrintEval['validasi_catatan'])): ?>
            <tr>
                <td colspan="2" style="background:#fffbeb; color:#92400e; font-size:9.5px;">
                    ⚠️ <?= htmlspecialchars(implode(' ', (array)$usahaPrintEval['validasi_catatan'])) ?>
                </td>
            </tr>
            <?php endif; ?>
        </table>
    </div>
    <?php endif; ?>

    <?php if (false): // Disembunyikan dari cetak: II. Informasi Kredit & Struktur Pembiayaan ?>
    <!-- II. Informasi Kredit Header (continues on page 2) -->
    <div class="section-box" style="margin-bottom:0;">
        <div class="section-head light">II. Informasi Kredit & Struktur Pembiayaan</div>
    </div>
    <?php endif; ?>

    <div class="footer-note">
        <div class="footer-row">
            <span>Dokumen ini dicetak secara otomatis oleh Sistem Informasi Pengajuan Kredit – Bank Wonosobo</span>
            <span>Halaman 1 dari 3</span>
        </div>
    </div>
</div>

<!-- ============================================================ -->
<!-- PAGE 2: RINCIAN KREDIT + ANALISA 6C + KESIMPULAN             -->
<!-- ============================================================ -->
<div class="print-page page-break" id="page2">
    <div class="topmeta">
        <div><?= date('d/m/y, H:i') ?></div>
        <div><?= $pengajuan_label ?></div>
    </div>

    <?php if (false): // Disembunyikan dari cetak: 7 & 8 Neraca Keuangan ?>
    <!-- 7 & 8. Neraca Sebelum & Sesudah Kredit + 10. Data Jaminan + Struktur Kredit -->
    <div class="section-box">
        <div class="section-head light">7 &amp; 8. Neraca Keuangan (Sebelum &amp; Sesudah Kredit)</div>
        <?php $nsb = $neracaPrintEval['sebelum']; $nss = $neracaPrintEval['sesudah']; ?>
        <table class="detail-table" style="margin-bottom:8px;">
            <thead>
                <tr>
                    <th>Komponen Neraca</th>
                    <th style="text-align:right;">Sebelum Kredit</th>
                    <th style="text-align:right;">Sesudah Kredit</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <th>Kas &amp; Tabungan</th>
                    <td style="text-align:right;">Rp <?= number_format($nsb['kas'] + $nsb['tabungan'], 0, ',', '.') ?></td>
                    <td style="text-align:right;">Rp <?= number_format($nss['kas'] + $nss['tabungan'], 0, ',', '.') ?></td>
                </tr>
                <tr>
                    <th>Tanah &amp; Bangunan</th>
                    <td style="text-align:right;">Rp <?= number_format($nsb['tanah'], 0, ',', '.') ?></td>
                    <td style="text-align:right;">Rp <?= number_format($nss['tanah'], 0, ',', '.') ?></td>
                </tr>
                <tr>
                    <th>Kendaraan</th>
                    <td style="text-align:right;">Rp <?= number_format($nsb['kendaraan'], 0, ',', '.') ?></td>
                    <td style="text-align:right;">Rp <?= number_format($nss['kendaraan'], 0, ',', '.') ?></td>
                </tr>
                <tr>
                    <th>Stok Barang &amp; Aktiva Lainnya</th>
                    <td style="text-align:right;">Rp <?= number_format($nsb['stok'] + $nsb['lainnya'], 0, ',', '.') ?></td>
                    <td style="text-align:right;">Rp <?= number_format($nss['stok'] + $nss['lainnya'], 0, ',', '.') ?></td>
                </tr>
                <tr style="background:#f0fdf4; font-weight:700;">
                    <th>TOTAL AKTIVA</th>
                    <td style="text-align:right;">Rp <?= number_format($nsb['total_aktiva'], 0, ',', '.') ?></td>
                    <td style="text-align:right;">Rp <?= number_format($nss['total_aktiva'], 0, ',', '.') ?></td>
                </tr>
                <tr>
                    <th>Pajak, PBB &amp; Kewajiban Lain</th>
                    <td style="text-align:right;">Rp <?= number_format($nsb['pajak_pbb'], 0, ',', '.') ?></td>
                    <td style="text-align:right;">Rp <?= number_format($nss['pajak_pbb'], 0, ',', '.') ?></td>
                </tr>
                <tr>
                    <th>Pinjaman Bank Lain</th>
                    <td style="text-align:right;">Rp <?= number_format($nsb['pinjaman_bank_lain'], 0, ',', '.') ?></td>
                    <td style="text-align:right;">Rp <?= number_format($nss['pinjaman_bank_lain'], 0, ',', '.') ?></td>
                </tr>
                <tr>
                    <th>Pinjaman Bank Wonosobo</th>
                    <td style="text-align:right;">Rp <?= number_format($nsb['pinjaman_bawon'], 0, ',', '.') ?></td>
                    <td style="text-align:right;">Rp <?= number_format($nss['pinjaman_bawon'], 0, ',', '.') ?></td>
                </tr>
                <tr>
                                       <th>Modal Sendiri</th>
                    <td style="text-align:right;">Rp <?= number_format((float)($nsb['modal'] ?? 0), 0, ',', '.') ?></td>
                    <td style="text-align:right;">Rp <?= number_format((float)($nss['modal'] ?? 0), 0, ',', '.') ?></td>
                </tr>
                <tr style="background:#fef2f2; font-weight:700;">
                    <th>TOTAL PASIVA</th>
                    <td style="text-align:right;">Rp <?= number_format($nsb['total_pasiva'], 0, ',', '.') ?></td>
                    <td style="text-align:right;">Rp <?= number_format($nss['total_pasiva'], 0, ',', '.') ?></td>
                </tr>
                <tr>
                    <th>Selisih &amp; Status Neraca</th>
                    <td style="text-align:right; font-weight:700; color:<?= $nsb['status'] === 'SEIMBANG' ? '#15803d' : '#b45309' ?>;">Rp <?= number_format($nsb['selisih'], 0, ',', '.') ?> (<?= htmlspecialchars($nsb['status']) ?>)</td>
                    <td style="text-align:right; font-weight:700; color:<?= $nss['status'] === 'SEIMBANG' ? '#15803d' : '#b91c1c' ?>;">Rp <?= number_format($nss['selisih'], 0, ',', '.') ?> (<?= htmlspecialchars($nss['status']) ?>)</td>
                </tr>
                <?php if (!empty($nss['catatan']) && $nss['status'] !== 'SEIMBANG'): ?>
                <tr>
                    <td colspan="3" style="background:#fffbeb; color:#92400e; font-size:9.5px;">
                        ⚠️ <?= htmlspecialchars(implode(' ', (array)$nss['catatan'])) ?>
                    </td>
                </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>

    <!-- 3. Data Jaminan & Rincian Pengajuan Kredit -->
    <div class="section-box">
        <div class="section-head light" style="font-size: 12px;">
            <span>3. Data Jaminan &amp; Rincian Pengajuan Kredit</span>
        </div>
        <table class="rincian-table">
            <tr>
                <th>Produk / Jenis Pinjaman</th>
                <td><?= htmlspecialchars(($data['jenis_kredit'] ?? 'KK') . (!empty($data['jenis_pinjaman']) ? ' — ' . $data['jenis_pinjaman'] : '')) ?></td>
            </tr>
            <tr>
                <th>Tujuan &amp; Sektor Ekonomi</th>
                <td><?= htmlspecialchars($data['tujuan_penggunaan'] ?? $data['tujuan_kredit'] ?? '-') ?> <?= !empty($data['sektor_ekonomi']) ? '(' . htmlspecialchars($data['sektor_ekonomi']) . ')' : '' ?></td>
            </tr>
            <tr>
                <th>Plafon &amp; Tenor / Bunga</th>
                <td class="val-highlight">Rp <?= number_format($loan_amount, 0, ',', '.') ?> &bull; <?= (int)$jangka_waktu ?> Bln &bull; <?= htmlspecialchars((string)($data['suku_bunga'] ?? '0')) ?>%/thn</td>
            </tr>
            <tr>
                <th>Sistem Angsuran &amp; Angsuran/Bln</th>
                <td class="val-highlight"><?= htmlspecialchars($sistem_bunga_display) ?> &mdash; Rp <?= number_format((float)($monthly_installment ?? 0), 0, ',', '.') ?>/bln</td>
            </tr>
            <tr>
                <th>Ringkasan Nilai Agunan</th>
                <td>
                    <?php if (!$has_agunan_tambahan && $is_pegawai): ?>
                        <span>Tanpa Agunan Tambahan (Jaminan SK)</span>
                    <?php else: ?>
                        Pasar: Rp <?= number_format($total_collateral_pasar, 0, ',', '.') ?> | Taksasi: <strong>Rp <?= number_format($total_collateral, 0, ',', '.') ?></strong> | Likuidasi: Rp <?= number_format($total_collateral_likuidasi, 0, ',', '.') ?> (LTV: <?= number_format($ltv_ratio, 1) ?>%)
                    <?php endif; ?>
                </td>
            </tr>
            <tr>
                <th>Objek Agunan</th>
                <td>
                    <?php if (count($agunan_items) > 1): ?>
                        <ol style="margin:0; padding-left:18px; line-height:1.45;">
                            <?php foreach ($agunan_items as $agItemTxt): ?>
                                <li><?= htmlspecialchars($agItemTxt) ?></li>
                            <?php endforeach; ?>
                        </ol>
                    <?php else: ?>
                        <?= htmlspecialchars($agunan_desc) ?>
                    <?php endif; ?>
                    <?php if ($is_pegawai && !empty($data['bidang_usaha'])): ?>
                        <div style="margin-top:4px; font-size:10px; color:#334155;">
                            <strong>Informasi SK:</strong> <?= htmlspecialchars($data['bidang_usaha']) ?>
                        </div>
                    <?php endif; ?>
                </td>
            </tr>
        </table>
    </div>

    <?php if (false): // Disembunyikan dari cetak: 11 & 12 Analisis 5C/6C & Scoring ?>
    <!-- 11 & 12. Analisis 5C & Scoring Kredit -->
    <div class="section-box">
        <div class="section-head light">11 &amp; 12. Analisis 5C / 6C &amp; Scoring Kredit (Bank Wonosobo)</div>
        <table class="score-table">
            <thead>
                <tr>
                    <th>Aspek Penilaian</th>
                    <th>Skor</th>
                    <th>Bobot</th>
                    <th>Nilai Terbobot</th>
                    <th>Keterangan / Rasio</th>
                </tr>
            </thead>
            <tbody>
                <?php
                $aspekMap = $scoringPrintEval['aspek'] ?? [];
                $weightRows = [
                    'character' => ['label' => 'Character', 'ratio' => $print_6c['catatan_character'] ?? '-'],
                    'capacity' => ['label' => 'Capacity', 'ratio' => 'RPC/Angs: ' . number_format($scoringPrintEval['capacity_ratio'], 2) . '%'],
                    'capital' => ['label' => 'Capital', 'ratio' => 'Aktiva/Hutang: ' . number_format($scoringPrintEval['capital_ratio'], 2) . '%'],
                    'condition' => ['label' => 'Condition of Economy', 'ratio' => $print_6c['catatan_condition'] ?? '-'],
                    'collateral' => ['label' => 'Collateral', 'ratio' => 'Taksasi/Plafon: ' . number_format($scoringPrintEval['collateral_ratio'], 2) . '%'],
                ];
                foreach ($weightRows as $wk => $wm):
                    $as = $aspekMap[$wk] ?? ['nilai' => 0, 'bobot' => 0, 'skor' => 0];
                ?>
                    <tr>
                        <td><?= htmlspecialchars($wm['label']) ?></td>
                        <td><?= $as['nilai'] > 0 ? $as['nilai'] . ' / 5' : '-' ?></td>
                        <td><?= (int)$as['bobot'] ?>%</td>
                        <td><?= number_format((float)$as['skor'], 2) ?></td>
                        <td><?= htmlspecialchars($wm['ratio'] ?: $gradeLabel6C($as['nilai'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php $cScore = (int)($print_6c['constraint_score'] ?? 0); ?>
                <tr>
                    <td>Constraint (Pendukung)</td>
                    <td><?= $cScore > 0 ? $cScore . ' / 5' : '-' ?></td>
                    <td>-</td>
                    <td>-</td>
                    <td><?= $cScore > 0 ? htmlspecialchars($gradeLabel6C($cScore)) : '-' ?></td>
                </tr>
            </tbody>
            <tfoot>
                <tr>
                    <th colspan="3">TOTAL SKOR TERBOBOT (5C) :</th>
                    <td><strong><?= number_format((float)$analisa_6c_total, 2) ?> / 5.00</strong></td>
                    <td>
                        <span style="color: <?= $kelayakan_kredit === 'LAYAK' ? 'var(--bw-success)' : 'var(--bw-danger)' ?>; font-weight:700;">
                            ☑ <?= htmlspecialchars($kelayakan_kredit) ?>
                        </span>
                    </td>
                </tr>
            </tfoot>
        </table>
    </div>
    <?php endif; ?>

    <!-- Kesimpulan Akhir & Rekomendasi -->
    <div class="section-box" style="page-break-inside: avoid;">
        <div class="section-head warning">🔴 Kesimpulan Akhir & Rekomendasi</div>
        <table class="kesimpulan-table">
            <tr>
                <th>Status Risiko</th>
                <td>
                    <span class="badge <?= $risk_level === 'TINGGI' ? 'badge-danger' : ($risk_level === 'RENDAH' ? 'badge-success' : 'badge-warning') ?>">
                        <?= $risk_level ?>
                    </span>
                </td>
            </tr>
            <tr>
                <th>Kelayakan Kredit</th>
                <td>
                    <span style="color: <?= $kelayakan_kredit === 'LAYAK' ? 'var(--bw-success)' : 'var(--bw-danger)' ?>; font-weight:700; font-size:13px;">
                        ☑ <?= $kelayakan_kredit ?>
                    </span>
                </td>
            </tr>
            <?php if ($jenis_template_print !== 'PERANGKAT_DESA'): ?>
            <tr>
                <th>Status Kelayakan Pembayaran</th>
                <td><strong><?= ($remaining_capacity >= $monthly_installment) ? 'LAYAK' : 'TIDAK LAYAK' ?></strong></td>
            </tr>
            <tr>
                <th>Repayment Capacity</th>
                <td>Rp <?= number_format((float)$remaining_capacity, 0, ',', '.') ?> / Angsuran (<?= htmlspecialchars($sistem_angsuran_norm) ?>): Rp <?= number_format((float)($monthly_installment ?? 0), 0, ',', '.') ?></td>
            </tr>
            <?php else: ?>
            <?php
                $kmTanggal = !empty($komitePrint['tanggal'])
                    ? date('d/m/Y', strtotime((string)$komitePrint['tanggal']))
                    : (!empty($data['tanggal_analisa']) ? date('d/m/Y', strtotime((string)$data['tanggal_analisa'])) : '-');
                $kmJaminan = !empty($komitePrint['jaminan'])
                    ? (string)$komitePrint['jaminan']
                    : (!empty($data['jenis_jaminan']) ? strtoupper(str_replace('_', ' ', (string)$data['jenis_jaminan'])) : 'SK/AVALIS');
                $kmSisaGaji = (!empty($komitePrint['sisa_gaji_found']))
                    ? (float)$komitePrint['sisa_gaji']
                    : (float)$remaining_capacity;
                $kmPengambilanKeRaw = (int)($komitePrint['pinjaman_ke'] ?? 0);
                if ($kmPengambilanKeRaw <= 0) {
                    $kmPengambilanKeRaw = (int)($data['pinjaman_ke'] ?? 0);
                }
                $kmPengambilanKe = $kmPengambilanKeRaw > 0 ? (string)$kmPengambilanKeRaw : '-';
                $kmTujuan = !empty($komitePrint['tujuan_penggunaan'])
                    ? (string)$komitePrint['tujuan_penggunaan']
                    : (!empty($data['tujuan_kredit']) ? (string)$data['tujuan_kredit'] : '-');
                $kmPlafon = (!empty($komitePrint['plafon']) && (float)$komitePrint['plafon'] > 0)
                    ? (float)$komitePrint['plafon']
                    : (float)$loan_amount;
                $kmJw = (!empty($komitePrint['jangka_waktu']) && (int)$komitePrint['jangka_waktu'] > 0)
                    ? (int)$komitePrint['jangka_waktu']
                    : (int)$jangka_waktu;
                $kmSistem = !empty($komitePrint['sistem_angsuran'])
                    ? (string)$komitePrint['sistem_angsuran']
                    : $sistem_angsuran_norm;
                $kmBunga = (!empty($komitePrint['suku_bunga']) && (float)$komitePrint['suku_bunga'] > 0)
                    ? (float)$komitePrint['suku_bunga']
                    : (float)$suku_bunga;
                $kmAngsuran = (!empty($komitePrint['angsuran_found']) && (float)$komitePrint['angsuran_perbulan'] > 0)
                    ? (float)$komitePrint['angsuran_perbulan']
                    : (float)$monthly_installment;
            ?>
            <tr>
                <td colspan="2" style="padding:0; border-top:1.5px solid #cbd5e1; border-bottom:1.5px solid #cbd5e1;">
                    <div style="background:#f1f5f9; padding:5px 10px; font-size:10.5px; font-weight:700; color:#1e3a5f; text-transform:uppercase; letter-spacing:0.4px; border-bottom:1px solid #cbd5e1;">
                        Catatan Komite Kredit (Perangkat Desa / PPPK)
                    </div>
                    <table style="width:100%; border-collapse:collapse; font-size:10.5px; table-layout:fixed; line-height:1.35;">
                        <colgroup>
                            <col style="width:20%;">
                            <col style="width:30%;">
                            <col style="width:20%;">
                            <col style="width:30%;">
                        </colgroup>
                        <tr>
                            <td style="padding:6px 10px; background:#f8fafc; color:#475569; font-weight:600; border-bottom:1px solid #e2e8f0; border-right:1px solid #e2e8f0;">Tanggal</td>
                            <td style="padding:6px 10px; color:#0f172a; font-weight:600; border-bottom:1px solid #e2e8f0; border-right:1.5px solid #cbd5e1; word-wrap:break-word;"><?= htmlspecialchars($kmTanggal) ?></td>
                            <td style="padding:6px 10px; background:#f8fafc; color:#475569; font-weight:600; border-bottom:1px solid #e2e8f0; border-right:1px solid #e2e8f0;">Plafon</td>
                            <td style="padding:6px 10px; color:#0f172a; font-weight:700; border-bottom:1px solid #e2e8f0; word-wrap:break-word;">Rp <?= number_format($kmPlafon, 0, ',', '.') ?></td>
                        </tr>
                        <tr>
                            <td style="padding:6px 10px; background:#f8fafc; color:#475569; font-weight:600; border-bottom:1px solid #e2e8f0; border-right:1px solid #e2e8f0;">Jaminan</td>
                            <td style="padding:6px 10px; color:#0f172a; font-weight:600; border-bottom:1px solid #e2e8f0; border-right:1.5px solid #cbd5e1; word-wrap:break-word;"><?= htmlspecialchars($kmJaminan) ?></td>
                            <td style="padding:6px 10px; background:#f8fafc; color:#475569; font-weight:600; border-bottom:1px solid #e2e8f0; border-right:1px solid #e2e8f0;">Jangka Waktu</td>
                            <td style="padding:6px 10px; color:#0f172a; font-weight:600; border-bottom:1px solid #e2e8f0; word-wrap:break-word;"><?= (int)$kmJw ?> Bulan</td>
                        </tr>
                        <tr>
                            <td style="padding:6px 10px; background:#f8fafc; color:#475569; font-weight:600; border-bottom:1px solid #e2e8f0; border-right:1px solid #e2e8f0;">Sisa Gaji</td>
                            <td style="padding:6px 10px; color:#0369a1; font-weight:700; border-bottom:1px solid #e2e8f0; border-right:1.5px solid #cbd5e1; word-wrap:break-word;">Rp <?= number_format($kmSisaGaji, 0, ',', '.') ?></td>
                            <td style="padding:6px 10px; background:#f8fafc; color:#475569; font-weight:600; border-bottom:1px solid #e2e8f0; border-right:1px solid #e2e8f0;">Sistem Angsuran</td>
                            <td style="padding:6px 10px; color:#0f172a; font-weight:600; border-bottom:1px solid #e2e8f0; word-wrap:break-word;"><?= htmlspecialchars($kmSistem) ?></td>
                        </tr>
                        <tr>
                            <td style="padding:6px 10px; background:#f8fafc; color:#475569; font-weight:600; border-bottom:1px solid #e2e8f0; border-right:1px solid #e2e8f0;">Pengambilan ke</td>
                            <td style="padding:6px 10px; color:#0f172a; font-weight:600; border-bottom:1px solid #e2e8f0; border-right:1.5px solid #cbd5e1; word-wrap:break-word;"><?= htmlspecialchars($kmPengambilanKe) ?></td>
                            <td style="padding:6px 10px; background:#f8fafc; color:#475569; font-weight:600; border-bottom:1px solid #e2e8f0; border-right:1px solid #e2e8f0;">Suku Bunga</td>
                            <td style="padding:6px 10px; color:#0f172a; font-weight:600; border-bottom:1px solid #e2e8f0; word-wrap:break-word;"><?= number_format($kmBunga, 2, ',', '.') ?>% p.a.</td>
                        </tr>
                        <tr>
                            <td style="padding:6px 10px; background:#f8fafc; color:#475569; font-weight:600; border-right:1px solid #e2e8f0;">Tujuan Penggunaan</td>
                            <td style="padding:6px 10px; color:#0f172a; font-weight:600; border-right:1.5px solid #cbd5e1; word-wrap:break-word;"><?= htmlspecialchars($kmTujuan) ?></td>
                            <td style="padding:6px 10px; background:#f8fafc; color:#475569; font-weight:600; border-right:1px solid #e2e8f0;">Angsuran Perbulan</td>
                            <td style="padding:6px 10px; color:#0369a1; font-weight:700; word-wrap:break-word;">Rp <?= number_format($kmAngsuran, 0, ',', '.') ?></td>
                        </tr>
                    </table>
                </td>
            </tr>
            <?php endif; ?>
            <tr>
                <th>Rekomendasi Analis</th>
                <td>
                    <?php
                    $rekom_upper = strtoupper(trim($rekomendasi_6c));
                    $rekom_style = (strpos($rekom_upper, 'DISETUJUI') !== false || strpos($rekom_upper, 'SETUJU') !== false)
                        ? 'background:#d4edda;color:#155724;border-left:4px solid #28a745;'
                        : 'background:#fff3cd;color:#856404;border-left:4px solid #ffc107;';
                    ?>
                    <div style="<?= $rekom_style ?> padding:6px 14px; font-weight:800; font-size:13px; text-transform:uppercase; margin-bottom:6px;">
                        <?= htmlspecialchars($rekomendasi_6c) ?>
                    </div>
                    <?php if (!empty($catatan_khusus)): ?>
                    <div class="catatan-box">
                        <em>Catatan Khusus:</em><br>
                        <?= htmlspecialchars($catatan_khusus) ?>
                    </div>
                    <?php endif; ?>
                    <?php if (!empty($note_analis)): ?>
                    <div class="note-analis-box">
                        <strong>Note Analis (Kesimpulan):</strong>
                        <?= htmlspecialchars($note_analis) ?>
                    </div>
                    <?php endif; ?>
                </td>
            </tr>
        </table>
    </div>

    <div class="footer-note">
        <div class="footer-row">
            <span>Dokumen ini dicetak secara otomatis oleh Sistem Informasi Pengajuan Kredit – Bank Wonosobo</span>
            <span>Halaman 2 dari 3</span>
        </div>
    </div>
</div>

<?php if (!empty($jaminan_kendaraan)): ?>
    <?php foreach ($jaminan_kendaraan as $idxKend => $jk): ?>
        <?php
        $kendNo = $idxKend + 1;
        $kendTotal = count($jaminan_kendaraan);
        $kendPemilikBpkb = trim((string)($jk['nama_pemilik'] ?? '')) ?: $nama_pemohon;
        $kendAlamat = trim((string)($jk['alamat_agunan'] ?? $data['alamat_ktp'] ?? '-'));
        $kendJenis = trim((string)($jk['jenis_kendaraan'] ?? '')) ?: 'KENDARAAN BERMOTOR';
        $kendMerkTipe = trim(($jk['merk'] ?? '-') . (!empty($jk['tipe']) ? ' / ' . $jk['tipe'] : ''));
        $kendTahunWarna = trim(($jk['tahun_pembuatan'] ?? '-') . (!empty($jk['warna']) ? ' / ' . $jk['warna'] : ''));
        $kendNopol = trim((string)($jk['no_polisi'] ?? '')) ?: '-';
        $kendBpkb = trim((string)($jk['no_bpkb'] ?? $jk['no_stnk'] ?? '')) ?: '-';
        $kendRangka = trim((string)($jk['no_rangka'] ?? '')) ?: '-';
        $kendMesin = trim((string)($jk['no_mesin'] ?? '')) ?: '-';
        $kendStnk = !empty($jk['masa_berlaku_stnk']) ? date('d/m/Y', strtotime((string)$jk['masa_berlaku_stnk'])) : '-';
        $kendPasar = (float)($jk['nilai_pasar'] ?? 0);
        $kendTaksasi = (float)($jk['nilai_taksasi'] ?? ($kendPasar * 0.70));
        $kendLikuidasi = (float)($jk['nilai_likuidasi'] ?? ($kendTaksasi * 0.70));
        $kendPersen = (float)($jk['persentase_taksasi'] ?? ($kendPasar > 0 && $kendTaksasi > 0 ? round(($kendTaksasi / $kendPasar) * 100, 1) : 70));
        ?>
        <div class="print-page page-break" id="page-kendaraan-<?= $kendNo ?>">
            <div class="topmeta">
                <div><?= date('d/m/y, H:i') ?></div>
                <div><?= $pengajuan_label ?></div>
            </div>

            <div class="bank-header">
                <div class="bank-logo">
                    <img src="logobawon.png" alt="Logo Bank Wonosobo" style="display:block; width:100%; height:100%; object-fit:contain;">
                </div>
                <div class="bank-text">
                    <div class="bank-name">PT BPR BANK WONOSOBO (PERSERODA)</div>
                    <div class="bank-addr">
                        Kantor Pusat: Jl. Ahmad Yani No. 160 Wonosobo 56311<br>
                        Telp: (0286) 321293 &nbsp;|&nbsp; Email: bprbankwonosobo@yahoo.co.id
                    </div>
                </div>
            </div>

            <hr class="rule">

            <div class="doc-title" style="margin-bottom:10px;">
                LAPORAN HASIL PENILAIAN KENDARAAN BERMOTOR<?= $kendTotal > 1 ? ' (' . $kendNo . ' dari ' . $kendTotal . ')' : '' ?>
            </div>

            <div class="section-box">
                <div class="section-head light">Identitas Pemeriksaan &amp; Pemilik Agunan</div>
                <table class="rincian-table">
                    <tr>
                        <th>Nama Debitur</th>
                        <td><?= htmlspecialchars($nama_pemohon) ?></td>
                        <th>Tanggal Pemeriksaan</th>
                        <td><?= htmlspecialchars($tgl_analisa_print) ?></td>
                    </tr>
                    <tr>
                        <th>No. HP Debitur</th>
                        <td><?= htmlspecialchars($data['no_hp'] ?? '-') ?></td>
                        <th>Kategori Pengajuan</th>
                        <td><?= htmlspecialchars(strtoupper(str_replace('_', ' ', $jenis_pek))) ?></td>
                    </tr>
                    <tr>
                        <th>Nama Pemilik BPKB</th>
                        <td><strong><?= htmlspecialchars($kendPemilikBpkb) ?></strong></td>
                        <th>Nama Pemilik Saat Ini</th>
                        <td><?= htmlspecialchars($kendPemilikBpkb) ?></td>
                    </tr>
                    <tr>
                        <th>Alamat</th>
                        <td colspan="3"><?= htmlspecialchars($kendAlamat) ?></td>
                    </tr>
                </table>
            </div>

            <div class="section-box">
                <div class="section-head light">Spesifikasi Agunan Kendaraan #<?= $kendNo ?></div>
                <table class="rincian-table">
                    <tr>
                        <th>Jenis Kendaraan</th>
                        <td><?= htmlspecialchars($kendJenis) ?></td>
                        <th>Nomor BPKB</th>
                        <td><?= htmlspecialchars($kendBpkb) ?></td>
                    </tr>
                    <tr>
                        <th>Merek dan Tipe</th>
                        <td><strong><?= htmlspecialchars($kendMerkTipe) ?></strong></td>
                        <th>Nomor Rangka</th>
                        <td><?= htmlspecialchars($kendRangka) ?></td>
                    </tr>
                    <tr>
                        <th>Tahun dan Warna</th>
                        <td><?= htmlspecialchars($kendTahunWarna) ?></td>
                        <th>Nomor Mesin</th>
                        <td><?= htmlspecialchars($kendMesin) ?></td>
                    </tr>
                    <tr>
                        <th>Nomor Polisi</th>
                        <td><strong><?= htmlspecialchars($kendNopol) ?></strong></td>
                        <th>Masa Berlaku STNK</th>
                        <td><?= htmlspecialchars($kendStnk) ?></td>
                    </tr>
                </table>
            </div>

            <div class="section-box">
                <div class="section-head light">Hasil Penilaian Kendaraan</div>
                <table class="rincian-table">
                    <tr>
                        <th>Nilai Harga Wajar (Pasar)</th>
                        <td class="val-highlight">Rp <?= number_format($kendPasar, 0, ',', '.') ?></td>
                    </tr>
                    <tr>
                        <th>Nilai Taksasi Bank (<?= number_format($kendPersen, 1) ?>%)</th>
                        <td class="val-highlight"><strong>Rp <?= number_format($kendTaksasi, 0, ',', '.') ?></strong></td>
                    </tr>
                    <tr>
                        <th>Nilai Likuidasi</th>
                        <td>Rp <?= number_format($kendLikuidasi, 0, ',', '.') ?></td>
                    </tr>
                </table>
                <div style="padding:8px 10px; font-size:10px; line-height:1.45; border-top:1px solid #e2e8f0;">
                    <strong>Pendapat Pemeriksa Tentang Kondisi Agunan:</strong><br>
                    Kami telah melakukan peninjauan terhadap objek di atas, dan menurut kami kendaraan tersebut LAYAK untuk dijadikan agunan kredit pada PT. BPR BANK WONOSOBO (PERSERODA) dengan nilai taksasi sebagai pertimbangan collateral sebesar <strong>Rp <?= number_format($kendTaksasi, 0, ',', '.') ?></strong>. Kami yakin bahwa objek yang dinilai adalah yang dimaksudkan oleh bank dan penilaian didasarkan pada data yang tersedia.
                </div>
            </div>

            <div class="footer-note">
                <div>Dokumen ini dicetak secara otomatis oleh Sistem Informasi Pengajuan Kredit – Bank Wonosobo</div>
                <div class="footer-row">
                    <span>Tanggal &amp; Waktu Cetak: <?= $cetak_timestamp ?></span>
                    <span>Lampiran Penilaian Kendaraan #<?= $kendNo ?></span>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
<?php endif; ?>

<!-- ============================================================ -->
<!-- PAGE 3: LEMBAR KEPUTUSAN KREDIT                              -->
<!-- ============================================================ -->
<div class="print-page page-break" id="page3">
    <div class="topmeta">
        <div><?= date('d/m/y, H:i') ?></div>
        <div><?= $pengajuan_label ?></div>
    </div>

    <!-- Bank Header (repeated) -->
    <div class="bank-header">
        <div class="bank-logo">
            <img src="logobawon.png" alt="Logo Bank Wonosobo" style="display:block; width:100%; height:100%; object-fit:contain;">
        </div>
        <div class="bank-text">
            <div class="bank-name">PT BPR BANK WONOSOBO (PERSERODA)</div>
            <div class="bank-addr">
                Kantor Pusat: Jl. Ahmad Yani No. 160 Wonosobo 56311<br>
                Telp: (0286) 321293 &nbsp;|&nbsp; Email: bprbankwonosobo@yahoo.co.id
            </div>
        </div>
    </div>

    <hr class="rule">

    <!-- Document Info -->
    <div class="doc-info">
        <div class="left">
            <strong>Nomor:</strong> <?= $nomor_dokumen ?><br>
            <strong>Lampiran:</strong> 1 (Satu) Berkas
        </div>
        <div class="right">Wonosobo, <?= date('d F Y') ?></div>
    </div>

    <div class="doc-title">Lembar Keputusan Kredit</div>

    <!-- Signature Block -->
    <div class="signature-block" style="grid-template-columns: repeat(<?= count($ttd_data) ?: 1 ?>, 1fr);">
        <?php foreach ($ttd_data as $ttd): ?>
            <div class="sig-col">
                <div class="sig-title"><?= htmlspecialchars($ttd['title']) ?></div>
                <div class="sig-date">Tgl. <?= $ttd['tanggal'] ?></div>
                <div class="sig-name"><?= htmlspecialchars($ttd['nama']) ?></div>
            </div>
        <?php endforeach; ?>
    </div>

    <!-- Footer -->
    <div class="footer-note">
        <div>Dokumen ini dicetak secara otomatis oleh Sistem Informasi Pengajuan Kredit – Bank Wonosobo</div>
        <div class="footer-row">
            <span>Tanggal & Waktu Cetak: <?= $cetak_timestamp ?></span>
            <span>Halaman 3 dari 3</span>
        </div>
        <div class="footer-warning">⚠ Dokumen Resmi - Harap Disimpan dengan Aman</div>
    </div>
</div>

<?php if (false): // Lembar lampiran foto/dokumen disembunyikan dari cetak ?>
<!-- ============================================================ -->
<!-- PAGE 4: LAMPIRAN FOTO & DOKUMEN PENDUKUNG                    -->
<!-- ============================================================ -->
<div class="print-page page-break" id="page4">
    <div class="topmeta">
        <div><?= date('d/m/y, H:i') ?></div>
        <div><?= $pengajuan_label ?></div>
    </div>

    <div class="bank-header">
        <div class="bank-logo">
            <img src="logobawon.png" alt="Logo Bank Wonosobo" style="display:block; width:100%; height:100%; object-fit:contain;">
        </div>
        <div class="bank-text">
            <div class="bank-name">PT BPR BANK WONOSOBO (PERSERODA)</div>
            <div class="bank-addr">
                Kantor Pusat: Jl. Ahmad Yani No. 160 Wonosobo 56311<br>
                Telp: (0286) 321293 &nbsp;|&nbsp; Email: bprbankwonosobo@yahoo.co.id
            </div>
        </div>
    </div>

    <hr class="rule">

    <div class="doc-info">
        <div class="left">
            <strong>Nomor:</strong> <?= $nomor_dokumen ?><br>
            <strong>Debitur:</strong> <?= htmlspecialchars($nama_pemohon) ?> (ID #<?= (int) $id ?>)
        </div>
        <div class="right">Total Lampiran: <?= (int) ($dokumen_bundle['total_count'] ?? 0) ?> file</div>
    </div>

    <div class="doc-title">Lampiran Foto &amp; Dokumen Pendukung</div>

    <div class="section-box">
        <div class="section-head">VI. Dokumentasi Pengajuan, Agunan &amp; Usaha</div>
        <?php
        $printDocGroups = [
            'pendukung_usaha' => '1. Data Pendukung Usaha & Pemohon (KTP/KK/SK/Neraca)',
            'dokumen_jaminan' => '2. Dokumen Jaminan (Scan Sertifikat/BPKB/Polis)',
            'foto_rumah_agunan' => '3. Foto Rumah & Agunan',
            'foto_usaha' => '4. Foto Usaha',
        ];
        foreach ($printDocGroups as $grpKey => $grpTitle):
            $grpItems = $dokumen_bundle[$grpKey] ?? [];
        ?>
            <div class="doc-print-category">
                <div class="doc-print-cat-head">
                    <span><?= htmlspecialchars($grpTitle) ?></span>
                    <span><?= count($grpItems) ?> file</span>
                </div>
                <?php if (!empty($grpItems)): ?>
                    <div class="doc-print-grid">
                        <?php foreach ($grpItems as $docItem): ?>
                            <div class="doc-print-item">
                                <?php if (!empty($docItem['exists']) && !empty($docItem['is_image'])): ?>
                                    <img src="<?= htmlspecialchars($docItem['url_rel']) ?>" alt="<?= htmlspecialchars($docItem['label']) ?>">
                                <?php elseif (!empty($docItem['exists'])): ?>
                                    <div class="doc-print-pdf">
                                        <span>DOKUMEN <?= htmlspecialchars(strtoupper($docItem['ext'] ?: 'FILE')) ?></span>
                                        <span style="font-size:8px; color:#15803d; margin-top:2px;">&#10003; Tersedia di arsip</span>
                                    </div>
                                <?php else: ?>
                                    <div class="doc-print-pdf" style="background:#fef2f2; border-color:#fecaca; color:#b91c1c;">
                                        <span>FILE TIDAK DITEMUKAN</span>
                                    </div>
                                <?php endif; ?>
                                <div class="doc-print-item-caption"><?= htmlspecialchars($docItem['label']) ?></div>
                                <div class="doc-print-item-file"><?= htmlspecialchars($docItem['filename']) ?></div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <div class="doc-print-empty">Tidak ada berkas yang diunggah pada kategori ini.</div>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </div>

    <div class="footer-note">
        <div>Dokumen ini dicetak secara otomatis oleh Sistem Informasi Pengajuan Kredit – Bank Wonosobo</div>
        <div class="footer-row">
            <span>Tanggal & Waktu Cetak: <?= $cetak_timestamp ?></span>
            <span>Halaman 4 dari 4</span>
        </div>
        <div class="footer-warning">⚠ Dokumen Resmi - Harap Disimpan dengan Aman</div>
    </div>
</div>
<?php endif; ?>

</body>
</html>
