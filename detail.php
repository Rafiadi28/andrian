<?php
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/document_helper.php';
require_once __DIR__ . '/helpers/credit_helper.php';
require_once __DIR__ . '/helpers/repayment_override.php';

/** @var PDO $pdo */

if (!isLoggedIn()) {
    header("Location: " . BASE_URL . "/auth/login.php");
    exit;
}

$id = $_GET['id'] ?? null;
if (!$id) {
    die("ID Pengajuan tidak ditemukan.");
}

// Get Pengajuan
$stmt = $pdo->prepare("
    SELECT p.*, u.nama AS nama_input, uo.nama AS repayment_override_by_nama
    FROM pengajuan_kredit p
    JOIN users u ON p.input_by = u.id_user
    LEFT JOIN users uo ON p.repayment_override_by = uo.id_user
    WHERE p.id_pengajuan = ?
");
$stmt->execute([$id]);
$data = $stmt->fetch();

$repaymentOverride = $data ? getRepaymentOverrideInfo($data) : null;
$canRepaymentOverride = $data && canOverrideRepaymentForPengajuan($data);

if (!$data) {
    die("Data tidak ditemukan.");
}

sinkronkanSistemAngsuranDariMasterExcel($pdo, $data);
$jenis_template_detail = getPengajuanJenisTemplate($data);

if (!canAccessPengajuanDetail($data)) {
    http_response_code(403);
    die('Anda tidak memiliki akses ke pengajuan ini.');
}

// Check edit permission
$can_edit = canEditPengajuan($data);

// Get Neraca
$stmt = $pdo->prepare("SELECT * FROM analisa_neraca WHERE id_pengajuan = ?");
$stmt->execute([$id]);
$neraca = $stmt->fetch();

// Get 6C
$stmt = $pdo->prepare("SELECT * FROM analisa_5c WHERE id_pengajuan = ?");
$stmt->execute([$id]);
$analisa_6c = $stmt->fetch();

// Get Jaminan Detail (Multi-Agunan Support)
$jaminan_tanah = [];
$jaminan_kendaraan = [];
$jaminan_emas = [];

// Fetch ALL tanah_bangunan records for this pengajuan
$stmt = $pdo->prepare("SELECT * FROM jaminan_tanah_bangunan WHERE id_pengajuan = ? ORDER BY id_jaminan ASC");
$stmt->execute([$id]);
$jaminan_tanah = $stmt->fetchAll();

// Fetch ALL kendaraan records for this pengajuan
$stmt = $pdo->prepare("SELECT * FROM jaminan_kendaraan WHERE id_pengajuan = ? ORDER BY id_jaminan ASC");
$stmt->execute([$id]);
$jaminan_kendaraan = $stmt->fetchAll();

// Fetch ALL emas records for this pengajuan
$stmt = $pdo->prepare("SELECT * FROM jaminan_emas WHERE id_pengajuan = ? ORDER BY id_jaminan ASC");
$stmt->execute([$id]);
$jaminan_emas = $stmt->fetchAll();

// Fetch Multiple Agunan Foto
$agunan_foto_all = [];
$stmt = $pdo->prepare("
    SELECT af.*, 
           CASE 
               WHEN af.tipe_jaminan='tanah_bangunan' THEN (SELECT alamat_agunan FROM jaminan_tanah_bangunan WHERE id_jaminan=af.id_jaminan LIMIT 1)
               WHEN af.tipe_jaminan='kendaraan' THEN (SELECT CONCAT(merk,' ',tipe) FROM jaminan_kendaraan WHERE id_jaminan=af.id_jaminan LIMIT 1)
               ELSE ''
           END as agunan_desc
    FROM agunan_foto af
    WHERE af.id_pengajuan=?
    ORDER BY af.created_at DESC
");
$stmt->execute([$id]);
$agunan_foto_all = $stmt->fetchAll();

// Calculate aggregate totals from all jaminan
$total_nilai_pasar = 0;
$total_nilai_taksasi = 0;
$total_nilai_likuidasi = 0;
$total_agunan_count = 0;

foreach ($jaminan_tanah as $jt) {
    $total_nilai_pasar += floatval($jt['nilai_pasar'] ?? 0);
    $total_nilai_taksasi += floatval($jt['nilai_taksasi'] ?? 0);
    $total_nilai_likuidasi += floatval($jt['nilai_likuidasi'] ?? 0);
    $total_agunan_count++;
}
foreach ($jaminan_kendaraan as $jk) {
    $total_nilai_pasar += floatval($jk['nilai_pasar'] ?? 0);
    $total_nilai_taksasi += floatval($jk['nilai_taksasi'] ?? 0);
    $total_nilai_likuidasi += floatval($jk['nilai_likuidasi'] ?? 0);
    $total_agunan_count++;
}
foreach ($jaminan_emas as $je) {
    $total_nilai_pasar += floatval($je['nilai_pasar'] ?? 0);
    $total_nilai_taksasi += floatval($je['nilai_taksasi'] ?? 0);
    $total_nilai_likuidasi += floatval($je['nilai_likuidasi'] ?? 0);
    $total_agunan_count++;
}

// Backward compatibility: single jaminan variable for old code that references it
$jaminan = null;
if (!empty($jaminan_tanah)) {
    $jaminan = $jaminan_tanah[0];
} elseif (!empty($jaminan_kendaraan)) {
    $jaminan = $jaminan_kendaraan[0];
}

// Get Assessment Kepatuhan
$assessment = null;
$stmt = $pdo->prepare("SELECT * FROM assessment_kepatuhan WHERE id_pengajuan = ?");
$stmt->execute([$id]);
$assessment = $stmt->fetch();

// Get Timeline
$stmt = $pdo->prepare("
    SELECT a.*, u.nama as nama_approver, u.role as role_approver 
    FROM approval_kredit a 
    LEFT JOIN users u ON a.id_user = u.id_user 
    WHERE a.id_pengajuan = ? 
    ORDER BY a.tanggal_approval ASC
");
$stmt->execute([$id]);
$timeline = $stmt->fetchAll();

?>
<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Detail Pengajuan Kredit - Bank Wonosobo</title>
    <link rel="stylesheet" href="assets/style.css">
    <script>window.__CSRF_TOKEN__ = <?= json_encode(generateCsrfToken(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
</head>

<body>
    <?php
    $nomorPengajuanDetail = formatNomorPengajuan($data);
    $statusDetailInfo = getDetailedStatusInfo($pdo, $data);
    $latestMasterDetail = getLatestMasterDocument($pdo, (int) $data['id_pengajuan']);
    $page_title = 'Detail Pengajuan Kredit';
    $page_subtitle = $nomorPengajuanDetail . ' • Debitur: ' . ($data['nama_debitur'] ?? '-') . ' (ID #' . (int) ($data['id_pengajuan'] ?? 0) . ')';
    $page_actions = '<a href="javascript:history.back()" class="btn btn-secondary btn-sm">&larr; Kembali</a> '
        . '<a href="print.php?id=' . (int) $data['id_pengajuan'] . '&from=detail" class="btn btn-success btn-sm" target="_blank">Cetak / PDF</a>';
    include __DIR__ . '/includes/navbar.php';
    ?>

    <div class="container">
        <?php include __DIR__ . '/includes/page_header.inc.php'; ?>

        <?php if (($_GET['msg'] ?? '') === 'decision_ok'): ?>
            <div class="alert alert-success" style="margin-bottom:1rem;">✔ Keputusan pemeriksaan berhasil disimpan dan diteruskan.</div>
        <?php elseif (($_GET['msg'] ?? '') === 'kirim_ulang_ok'): ?>
            <div class="alert alert-success" style="margin-bottom:1rem;">✔ Pengajuan berhasil dikirim ulang kepada atasan.</div>
        <?php elseif (($_GET['msg'] ?? '') === 'decision_err'): ?>
            <div class="alert alert-danger" style="margin-bottom:1rem;">⚠️ <?= htmlspecialchars((string) ($_GET['err'] ?? 'Gagal memproses keputusan.')) ?></div>
        <?php endif; ?>

        <?php if (!$can_edit): ?>
        <div class="alert alert-info" style="background: #E0E7FF; border: 1px solid #4F46E5; color: #4338CA; padding: 1rem; border-radius: 0.5rem; margin-bottom: 1.5rem;">
            <strong>ℹ️ Mode View Only</strong> - Anda bisa melihat detail pengajuan ini tapi tidak bisa melakukan perubahan. Hanya analis yang menginput dan staff approval yang bisa mengedit.
        </div>
        <?php endif; ?>

        <div class="card" style="margin-bottom: 2rem; overflow: hidden; word-wrap: break-word;">
            <?php
            $cifDisplay = trim((string) ($data['cif'] ?? ''));
            $usiaDisplay = hitungUsiaPadaTanggal($data['tanggal_lahir'] ?? '', $data['tanggal_analisa'] ?? null);
            $sistemAngsuranDetail = normalizeSistemAngsuran($data['sistem_angsuran'] ?? '', $data['jenis_pinjaman'] ?? '', $data['tujuan_kredit'] ?? '');
            $angsuranDetailCalc = hitungAngsuranKredit(
                (float) ($data['jumlah_kredit'] ?? 0),
                (float) ($data['suku_bunga'] ?? 0),
                max(1, (int) ($data['jangka_waktu'] ?? 12)),
                $sistemAngsuranDetail,
                max(1, (int) ($data['jangka_tempo'] ?? 1)),
                (int) ($data['grace_period'] ?? 0)
            );
            $usahaDetailEval = hitungAnalisisUsahaDanRepayment($data, $pdo);
            ?>
            <div style="display: flex; justify-content: space-between; flex-wrap: wrap; gap: 1.5rem; align-items: flex-start; min-width: 0;">
                <div style="flex: 1 1 280px; min-width: 0;">
                    <h2 style="overflow-wrap:anywhere; word-break:break-word;"><?= htmlspecialchars($data['nama_debitur']) ?></h2>
                    <p class="text-muted" style="overflow-wrap:anywhere; word-break:break-word;">
                        ID Nasabah: <?= htmlspecialchars(!empty($data['id_nasabah']) ? $data['id_nasabah'] : '-') ?> |
                        CIF: <strong><?= $cifDisplay !== '' ? htmlspecialchars($cifDisplay) : '-' ?></strong>
                        <?php if ($cifDisplay === ''): ?>
                            <span style="background:#fef3c7;color:#92400e;padding:2px 6px;border-radius:4px;font-size:0.75rem;font-weight:600;">⚠️ CIF belum diisi</span>
                        <?php endif; ?>
                        | NIK: <?= htmlspecialchars($data['nik']) ?> | NPWP: <?= htmlspecialchars($data['npwp'] ?? '-') ?>
                    </p>
                    <p class="text-muted">Pekerjaan: <?php
                        $pek_display = $data['pekerjaan'] ?? '';
                        $jp = $data['jenis_pekerjaan'] ?? 'umum';
                        if ($jp === 'perangkat_desa' && (empty($pek_display) || $pek_display === '-')) {
                            $pek_display = !empty($data['jabatan']) ? 'PERANGKAT DESA - ' . $data['jabatan'] : 'PERANGKAT DESA';
                        }
                        echo htmlspecialchars($pek_display ?: '-');
                    ?><?= !empty($data['jabatan']) ? ' | Jabatan: <strong>' . htmlspecialchars($data['jabatan']) . '</strong>' : '' ?>
                    | Usia: <?= htmlspecialchars($usiaDisplay['label_panjang'] ?? '-') ?> (Tgl Analisa: <?= !empty($data['tanggal_analisa']) ? htmlspecialchars($data['tanggal_analisa']) : '-' ?>)
                    <?= (!empty($data['profil_risiko'])) ? ' | Profil Risiko: <strong>' . htmlspecialchars($data['profil_risiko']) . '</strong>' : '' ?>
                    <?= (!empty($data['nib'])) ? " | NIB: " . htmlspecialchars($data['nib']) : '' ?></p>
                </div>
                <div style="text-align: right; flex: 1 1 280px; min-width: 0; display: flex; flex-direction: column; align-items: flex-end;">
                    <h2 class="text-primary" style="margin-bottom: 0.5rem;"><?= formatRupiah($data['jumlah_kredit']) ?></h2>
                    <div style="display:flex; gap:0.5rem; align-items:center; justify-content:flex-end; flex-wrap: wrap;">
                        <span class="badge <?= htmlspecialchars($statusDetailInfo['badge']) ?>"><?= htmlspecialchars($statusDetailInfo['label']) ?></span>
                        <?php // Action buttons: Edit (analis owner), Delete (owner or admin), Continue (if user's role matches posisi_saat_ini) ?>
                        <?php
                        $analis_edit_ok = $_SESSION['user_id'] == $data['input_by']
                            && in_array($data['status_pengajuan'] ?? '', ['draft', 'revisi', 'ditolak', 'revisi_diajukan'], true)
                            && $can_edit;
                        ?>
                        <?php if ($analis_edit_ok): ?>
                            <a href="analis/edit.php?id=<?= (int) $data['id_pengajuan'] ?>" class="btn btn-primary" style="font-size:0.85rem; padding:0.35rem 0.6rem;">✏️ Edit</a>
                        <?php endif; ?>

                        <?php 
                        // Print button: visible to ALL logged-in roles for any status
                        $can_print = isLoggedIn();
                        ?>
                        <?php if ($can_print): ?>
                            <a href="print.php?id=<?= (int) $data['id_pengajuan'] ?>&from=detail" class="btn btn-success" style="font-size:0.85rem; padding:0.35rem 0.6rem;" target="_blank">🖨️ Cetak / PDF</a>
                        <?php endif; ?>

                        <?php if (($can_edit && $_SESSION['role'] === 'Superadmin') || ($_SESSION['user_id'] == $data['input_by'] && $can_edit)): ?>
                            <form method="POST" action="detail_action.php" onsubmit="return confirm('Hapus pengajuan ini secara permanen? Semua data terkait (agunan, neraca, approval) akan ikut terhapus dan TIDAK BISA dikembalikan.');" style="display:inline-block; margin:0;">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCsrfToken(), ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="id_pengajuan" value="<?= $data['id_pengajuan'] ?>">
                                <button type="submit" class="btn btn-danger" style="font-size:0.85rem; padding:0.35rem 0.6rem;">🗑️ Hapus</button>
                            </form>
                        <?php endif; ?>

                        <?php if ($_SESSION['user_id'] == $data['input_by'] && in_array($data['status_pengajuan'], ['revisi','ditolak'])): ?>
                            <form method="POST" action="detail_action.php" style="display:inline-block; margin:0;">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCsrfToken(), ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="action" value="kirim_ulang">
                                <input type="hidden" name="id_pengajuan" value="<?= $data['id_pengajuan'] ?>">
                                <input type="hidden" name="catatan" id="kirim_catatan" value="">
                                <button type="button" class="btn btn-primary" style="font-size:0.85rem; padding:0.35rem 0.6rem;" onclick="var c=prompt('Catatan singkat untuk kirim ulang (opsional):'); if(c!==null){ document.getElementById('kirim_catatan').value = c; this.form.submit(); }">📤 Kirim Ulang</button>
                            </form>
                        <?php endif; ?>

                        <?php
                        $status_live = $data['status_pengajuan'] ?? '';
                        $boleh_lanjut = $_SESSION['role'] === $data['posisi_saat_ini']
                            && !in_array($status_live, ['selesai', 'ditolak', 'revisi', 'draft', 'disetujui'], true);
                        ?>
                        <?php if ($boleh_lanjut): ?>
                            <?php
                                // Redirect to role's proses page
                                $rolePage = ($_SESSION['role'] === 'analis') ? 'analis/dashboard.php' : ($_SESSION['role'] . '/proses.php');
                            ?>
                            <a href="<?= $rolePage ?>" class="btn btn-success" style="font-size:0.85rem; padding:0.35rem 0.6rem;">▶️ Lanjutkan Proses</a>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <div style="display:none;" data-hidden-sections="legacy-detail">
            <hr style="margin: 1.5rem 0; border: 0; border-top: 1px solid #E5E7EB;">

            <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 1.5rem; margin-bottom: 2rem;">
                <!-- I. Data Pribadi -->
                <div style="background:#fff; border-radius:8px; padding:1.5rem; border:1px solid #e2e8f0; box-shadow:0 1px 3px rgba(0,0,0,0.05);">
                    <h3 style="color:#1e293b; margin-top:0; margin-bottom:1rem; border-bottom:2px solid #f1f5f9; padding-bottom:0.5rem;">I. Data Pribadi</h3>
                    <table style="width:100%; font-size:0.95rem; border-collapse: separate; border-spacing: 0 0.6rem;">
                        <tr>
                            <td style="width:130px; color:#64748B; vertical-align:top;">Alamat KTP</td>
                            <td style="width:15px; vertical-align:top; color:#94a3b8;">:</td>
                            <td style="vertical-align:top; font-weight:500; color:#334155;"><?= htmlspecialchars($data['alamat_ktp'] ?? '-') ?></td>
                        </tr>
                        <tr>
                            <td style="color:#64748B; vertical-align:top;">Domisili</td>
                            <td style="vertical-align:top; color:#94a3b8;">:</td>
                            <td style="vertical-align:top; font-weight:500; color:#334155;"><?= htmlspecialchars($data['alamat_domisili'] ?? '-') ?></td>
                        </tr>
                        <tr>
                            <td style="color:#64748B; vertical-align:top;">No HP</td>
                            <td style="vertical-align:top; color:#94a3b8;">:</td>
                            <td style="vertical-align:top; font-weight:500; color:#334155;"><?= htmlspecialchars($data['no_hp'] ?? '-') ?></td>
                        </tr>
                        <tr>
                            <td style="color:#64748B; vertical-align:top;">Status</td>
                            <td style="vertical-align:top; color:#94a3b8;">:</td>
                            <td style="vertical-align:top; font-weight:500; color:#334155;"><?= ucfirst($data['status_perkawinan'] ?? '-') ?></td>
                        </tr>
                        <tr>
                            <td style="color:#64748B; vertical-align:top;">Pasangan</td>
                            <td style="vertical-align:top; color:#94a3b8;">:</td>
                            <td style="vertical-align:top; font-weight:500; color:#334155;"><?= htmlspecialchars($data['nama_pasangan'] ?? '-') ?></td>
                        </tr>
                    </table>
                </div>
                
                <!-- II. Analisa Keuangan & Usaha -->
                <div style="background:#fff; border-radius:8px; padding:1.5rem; border:1px solid #e2e8f0; box-shadow:0 1px 3px rgba(0,0,0,0.05);">
                    <h3 style="color:#1e293b; margin-top:0; margin-bottom:1rem; border-bottom:2px solid #f1f5f9; padding-bottom:0.5rem;">II. Analisa Keuangan & Usaha</h3>
                    <table style="width:100%; font-size:0.95rem; border-collapse: separate; border-spacing: 0 0.6rem;">
                        <?php 
                        $jenis_pek = $data['jenis_pekerjaan'] ?? 'umum';
                        $is_pegawai = in_array($jenis_pek, ['pppk', 'perangkat_desa']) || $jenis_template_detail === 'PERANGKAT_DESA';
                        ?>
                        <tr>
                            <td style="width:130px; color:#64748B; vertical-align:top;"><?= $is_pegawai ? 'Pekerjaan' : 'Nama Usaha' ?></td>
                            <td style="width:15px; vertical-align:top; color:#94a3b8;">:</td>
                            <td style="vertical-align:top; font-weight:500; color:#334155;"><?php
                                $nu = $data['nama_usaha'] ?? '-';
                                if ($jenis_pek === 'perangkat_desa' && ($nu === '-' || $nu === '')) {
                                    $nu = !empty($data['jabatan']) ? 'PERANGKAT DESA - ' . $data['jabatan'] : 'PERANGKAT DESA';
                                }
                                echo htmlspecialchars($nu);
                            ?></td>
                        </tr>
                        <?php if (!$is_pegawai || !empty($data['bidang_usaha'])): ?>
                        <tr>
                            <td style="color:#64748B; vertical-align:top;"><?= $is_pegawai ? 'Jaminan' : 'Bidang' ?></td>
                            <td style="vertical-align:top; color:#94a3b8;">:</td>
                            <td style="vertical-align:top; font-weight:500; color:#334155;"><?= htmlspecialchars($data['bidang_usaha'] ?? '-') ?></td>
                        </tr>
                        <?php endif; ?>

                        <tr>
                            <td style="color:#64748B; vertical-align:top;"><?= $is_pegawai ? 'Sisa Masa Kerja' : 'Lama Usaha' ?></td>
                            <td style="vertical-align:top; color:#94a3b8;">:</td>
                            <td style="vertical-align:top; font-weight:500; color:#334155;">
                                <?php 
                                if ($is_pegawai) {
                                    $tgl_akhir_kontrak = $data['departemen_bagian'] ?? '';
                                    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $tgl_akhir_kontrak)) {
                                        try {
                                            $today = new DateTime('today');
                                            $akhir = new DateTime($tgl_akhir_kontrak);
                                            if ($akhir > $today) {
                                                $diff = $today->diff($akhir);
                                                $parts = [];
                                                if ($diff->y > 0) $parts[] = $diff->y . ' Tahun';
                                                if ($diff->m > 0) $parts[] = $diff->m . ' Bulan';
                                                $sisa_text = !empty($parts) ? implode(' ', $parts) : '< 1 Bulan';
                                            } else {
                                                $sisa_text = 'Sudah Berakhir';
                                            }
                                            echo htmlspecialchars(date('d-m-Y', strtotime($tgl_akhir_kontrak)) . ' (' . $sisa_text . ')');
                                        } catch (Exception $e) {
                                            echo htmlspecialchars($data['lama_usaha'] ?? '-');
                                        }
                                    } else {
                                        echo htmlspecialchars($data['lama_usaha'] ?? '-');
                                    }
                                } else {
                                    echo htmlspecialchars($data['lama_usaha'] ?? '-');
                                }
                                ?>
                            </td>
                        </tr>
                        <?php if (!empty($data['foto_usaha'])): ?>
                        <tr>
                            <td style="color:#64748B; vertical-align:top;">Foto Usaha</td>
                            <td style="vertical-align:top; color:#94a3b8;">:</td>
                            <td style="vertical-align:top;">
                                <div style="display:flex; flex-wrap:wrap; gap:0.5rem; margin-top:0.15rem;">
                                    <?php foreach (explode('|', $data['foto_usaha']) as $fu): if (empty(trim($fu))) continue; ?>
                                    <a href="assets/uploads/<?= htmlspecialchars(trim($fu)) ?>" target="_blank">
                                        <img src="assets/uploads/<?= htmlspecialchars(trim($fu)) ?>" alt="Foto Usaha" style="max-width:180px; max-height:130px; border-radius:6px; border:1px solid #cbd5e1; object-fit:cover; transition:transform 0.2s;" onmouseover="this.style.transform='scale(1.05)'" onmouseout="this.style.transform='scale(1)'">
                                    </a>
                                    <?php endforeach; ?>
                                </div>
                            </td>
                        </tr>
                        <?php endif; ?>
                        <tr><td colspan="3"><hr style="border-top:1px dashed #cbd5e1; margin:0.2rem 0;"></td></tr>
                        <?php if ($jenis_pek === 'perangkat_desa'): ?>
                        <tr>
                            <td style="color:#64748B; vertical-align:top;">Penghasilan Tetap (Siltap)</td>
                            <td style="vertical-align:top; color:#94a3b8;">:</td>
                            <td style="vertical-align:top;"><strong style="color:#334155;"><?= formatRupiah(max(0, ($data['omset_per_bulan'] ?? 0) - ($data['cashflow_usaha'] ?? 0))) ?></strong></td>
                        </tr>
                        <tr>
                            <td style="color:#64748B; vertical-align:top;">Tambahan Penghasilan</td>
                            <td style="vertical-align:top; color:#94a3b8;">:</td>
                            <td style="vertical-align:top; font-weight:500; color:#334155;"><?= formatRupiah($data['cashflow_usaha'] ?? 0) ?></td>
                        </tr>
                        <?php elseif ($jenis_pek === 'pppk'): ?>
                        <tr>
                            <td style="color:#64748B; vertical-align:top;">Gaji Pokok / THP Bulanan</td>
                            <td style="vertical-align:top; color:#94a3b8;">:</td>
                            <td style="vertical-align:top;"><strong style="color:#334155;"><?= formatRupiah($data['omset_per_bulan'] ?? 0) ?></strong></td>
                        </tr>
                        <tr>
                            <td style="color:#64748B; vertical-align:top;">Tunjangan / Pendapatan Lain</td>
                            <td style="vertical-align:top; color:#94a3b8;">:</td>
                            <td style="vertical-align:top; font-weight:500; color:#334155;"><?= formatRupiah($data['pendapatan_lain'] ?? 0) ?></td>
                        </tr>
                        <?php else: ?>
                        <?php if ((float)($data['penghasilan_profil'] ?? 0) > 0): ?>
                        <tr>
                            <td style="color:#64748B; vertical-align:top;">Penghasilan Profil</td>
                            <td style="vertical-align:top; color:#94a3b8;">:</td>
                            <td style="vertical-align:top; font-weight:600; color:#334155;">
                                <?= formatRupiah($data['penghasilan_profil']) ?> <small style="color:#64748B;">(MASTER NASABAH)</small>
                            </td>
                        </tr>
                        <?php endif; ?>
                        <tr>
                            <td style="color:#64748B; vertical-align:top;">Omzet / Bulan</td>
                            <td style="vertical-align:top; color:#94a3b8;">:</td>
                            <td style="vertical-align:top;"><strong style="color:#334155;"><?= formatRupiah($usahaDetailEval['omzet_per_bulan']) ?></strong></td>
                        </tr>
                        <?php if ($usahaDetailEval['pendapatan_lain'] > 0): ?>
                        <tr>
                            <td style="color:#64748B; vertical-align:top;">Pendapatan Lain</td>
                            <td style="vertical-align:top; color:#94a3b8;">:</td>
                            <td style="vertical-align:top; font-weight:500; color:#334155;"><?= formatRupiah($usahaDetailEval['pendapatan_lain']) ?></td>
                        </tr>
                        <?php endif; ?>
                        <tr>
                            <td style="color:#64748B; vertical-align:top;">Rincian Biaya Usaha</td>
                            <td style="vertical-align:top; color:#94a3b8;">:</td>
                            <td style="vertical-align:top; font-size:0.85rem; color:#475569;">
                                HPP: <?= formatRupiah($usahaDetailEval['hpp']) ?> &bull;
                                Tenaga Kerja: <?= formatRupiah($usahaDetailEval['biaya_tenaga_kerja']) ?> &bull;
                                Ops Usaha: <?= formatRupiah($usahaDetailEval['biaya_operasional_usaha']) ?> &bull;
                                Sewa: <?= formatRupiah($usahaDetailEval['biaya_sewa']) ?> &bull;
                                Lainnya: <?= formatRupiah($usahaDetailEval['biaya_lainnya'] + $usahaDetailEval['biaya_listrik'] + $usahaDetailEval['biaya_air'] + $usahaDetailEval['biaya_transportasi']) ?><br>
                                <strong>Total Biaya Usaha: <?= formatRupiah($usahaDetailEval['total_biaya_usaha']) ?></strong>
                            </td>
                        </tr>
                        <tr>
                            <td style="color:#64748B; vertical-align:top;">Keuntungan Bersih Usaha</td>
                            <td style="vertical-align:top; color:#94a3b8;">:</td>
                            <td style="vertical-align:top;"><strong style="color:#16a34a; font-size:1.05rem;"><?= formatRupiah($usahaDetailEval['keuntungan_bersih_usaha']) ?></strong></td>
                        </tr>
                        <tr>
                            <td style="color:#64748B; vertical-align:top;">Pengeluaran Rutin</td>
                            <td style="vertical-align:top; color:#94a3b8;">:</td>
                            <td style="vertical-align:top; font-size:0.85rem; color:#475569;">
                                RT: <?= formatRupiah($usahaDetailEval['pengeluaran_rumah_tangga']) ?> &bull;
                                Listrik/Air: <?= formatRupiah($usahaDetailEval['pengeluaran_listrik_air']) ?> &bull;
                                Sosial/Lain: <?= formatRupiah($usahaDetailEval['pengeluaran_sosial_lain']) ?> &bull;
                                Angs. Bank Lain: <?= formatRupiah($usahaDetailEval['pengeluaran_angsuran_bank']) ?> &bull;
                                Angs. Bawon: <?= formatRupiah($usahaDetailEval['pengeluaran_angsuran_bawon']) ?><br>
                                <strong>Total Pengeluaran: <?= formatRupiah($usahaDetailEval['total_pengeluaran_rutin']) ?></strong>
                            </td>
                        </tr>
                        <tr>
                            <td style="color:#64748B; vertical-align:top;">Pendapatan Bersih</td>
                            <td style="vertical-align:top; color:#94a3b8;">:</td>
                            <td style="vertical-align:top;"><strong style="color:#0369a1;"><?= formatRupiah($usahaDetailEval['pendapatan_bersih']) ?></strong></td>
                        </tr>
                        <?php if (!empty($usahaDetailEval['validasi_catatan'])): ?>
                        <tr>
                            <td colspan="3">
                                <div style="background:#fffbeb; border-left:3px solid #f59e0b; padding:0.5rem 0.75rem; font-size:0.82rem; color:#92400e; border-radius:4px;">
                                    ⚠️ <?= htmlspecialchars(implode(' ', (array)$usahaDetailEval['validasi_catatan'])) ?>
                                </div>
                            </td>
                        </tr>
                        <?php endif; ?>
                        <?php endif; ?>
                        <tr>
                            <td style="color:#64748B; vertical-align:top;">Repayment Cap.</td>
                            <td style="vertical-align:top; color:#94a3b8;">:</td>
                            <td style="vertical-align:top;">
                                <strong style="color:#d97706; font-size:1.05rem;"><?= formatRupiah($data['repayment_capacity'] ?? 0) ?></strong>
                                <?php if ($jenis_template_detail === 'PERANGKAT_DESA'): ?>
                                    <span style="background:#e0f2fe;color:#0369a1;padding:0.15rem 0.5rem;border-radius:4px;font-size:0.75rem;font-weight:700;margin-left:0.35rem; display:inline-block; vertical-align:middle;">SISA GAJI KOMITE</span>
                                <?php endif; ?>
                                <?php if ($repaymentOverride && $repaymentOverride['aktif']): ?>
                                    <span style="background:#fef3c7;color:#92400e;padding:0.15rem 0.5rem;border-radius:4px;font-size:0.75rem;font-weight:700;margin-left:0.35rem; display:inline-block; vertical-align:middle;">OVERRIDE DIREKSI</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php if ($repaymentOverride && $repaymentOverride['aktif']): ?>
                        <tr><td colspan="3"><div style="background:#fef3c7; border-radius:6px; padding:0.75rem; margin-top:0.5rem;">
                            <table style="width:100%; font-size:0.85rem; border-collapse: collapse;">
                                <tr>
                                    <td style="color:#92400e; width:100px; padding-bottom:0.25rem;">Nilai Dihitung</td>
                                    <td style="color:#92400e; width:10px; padding-bottom:0.25rem;">:</td>
                                    <td style="color:#92400e; font-weight:600; padding-bottom:0.25rem;"><?= formatRupiah($repaymentOverride['nilai_dihitung']) ?></td>
                                </tr>
                                <tr>
                                    <td style="color:#92400e; padding-bottom:0.25rem; vertical-align:top;">Alasan</td>
                                    <td style="color:#92400e; padding-bottom:0.25rem; vertical-align:top;">:</td>
                                    <td style="color:#92400e; padding-bottom:0.25rem; vertical-align:top;"><?= nl2br(htmlspecialchars($repaymentOverride['alasan'])) ?></td>
                                </tr>
                                <tr>
                                    <td style="color:#92400e; vertical-align:top;">Oleh</td>
                                    <td style="color:#92400e; vertical-align:top;">:</td>
                                    <td style="color:#92400e; vertical-align:top;">
                                        <strong><?= htmlspecialchars($repaymentOverride['override_by_nama'] ?? '-') ?></strong>
                                        <?php if (!empty($repaymentOverride['override_at'])): ?>
                                            <span style="color:#b45309; margin-left:0.25rem;">(<?= date('d/m/Y H:i', strtotime($repaymentOverride['override_at'])) ?>)</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            </table>
                        </div></td></tr>
                        <?php endif; ?>
                    </table>
                </div>

            </div>

            <?php if ($canRepaymentOverride): ?>
            <div style="background:#fffbeb;border:1px solid #fcd34d;border-radius:8px;padding:1.25rem;margin-bottom:2rem;">
                <h3 style="color:#92400e;margin:0 0 0.75rem;font-size:1rem;">Override Repayment Capacity (Direksi)</h3>
                <p style="color:#78350f;font-size:0.9rem;margin:0 0 1rem;">
                    Override hanya berlaku untuk pengajuan ini dan <strong>tidak mengubah master parameter</strong>.
                    Nilai dihitung sistem saat ini:
                    <strong><?= formatRupiah($repaymentOverride['nilai_dihitung'] ?? ($data['repayment_capacity'] ?? 0)) ?></strong>
                </p>
                <div id="rpc-override-msg" style="display:none;padding:0.75rem;border-radius:6px;margin-bottom:0.75rem;font-size:0.9rem;"></div>
                <?php if ($repaymentOverride && $repaymentOverride['aktif']): ?>
                    <p style="margin:0 0 0.75rem;color:#166534;font-weight:600;">Override aktif: <?= formatRupiah($repaymentOverride['nilai_override']) ?></p>
                    <button type="button" class="btn btn-secondary" id="btn-revoke-rpc-override">Cabut Override</button>
                <?php else: ?>
                    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:1rem;margin-bottom:0.75rem;">
                        <div>
                            <label style="display:block;font-size:0.85rem;font-weight:600;margin-bottom:0.35rem;">Nilai Override (Rp)</label>
                            <input type="text" id="rpc_override_nilai" class="form-control" placeholder="cth: 5000000"
                                value="<?= htmlspecialchars(number_format((float)($data['repayment_capacity'] ?? 0), 0, '', '.'), ENT_QUOTES, 'UTF-8') ?>">
                        </div>
                        <div style="grid-column:1/-1;">
                            <label style="display:block;font-size:0.85rem;font-weight:600;margin-bottom:0.35rem;">Alasan Override <span style="color:#dc2626">*</span></label>
                            <textarea id="rpc_override_alasan" rows="3" class="form-control" placeholder="Jelaskan alasan bisnis/risk exception (min. 10 karakter)"></textarea>
                        </div>
                    </div>
                    <button type="button" class="btn btn-primary" id="btn-apply-rpc-override">Terapkan Override</button>
                <?php endif; ?>
            </div>
            <?php endif; ?>

            <!-- III. MULTI AGUNAN SECTION -->
            <div
                style="background: #F0FDFA; padding: 1.5rem; border-left: 4px solid #0D9488; margin-bottom: 2rem; border-radius:0 0.5rem 0.5rem 0;">
                <h3 style="color:#0F766E; margin-bottom:1rem;">III. Analisa Jaminan (<?= $total_agunan_count ?> Jaminan)
                </h3>

                <?php if ($total_agunan_count == 0): ?>
                    <p style="color:#94a3b8; font-style:italic;">Belum ada data agunan yang diinput.</p>
                <?php endif; ?>

                <?php
                $agn_no = 0;
                // Display all tanah_bangunan
                foreach ($jaminan_tanah as $jt):
                    $agn_no++;
                    ?>
                    <div
                        style="background:#fff; border-radius:8px; padding:1.25rem; margin-bottom:1rem; border:1px solid #e2e8f0;">
                        <div
                            style="display:flex; justify-content:space-between; align-items:center; margin-bottom:0.75rem;">
                            <div style="display:flex; align-items:center; gap:0.5rem;">
                                <span
                                    style="background:#0D9488; color:#fff; border-radius:50%; width:24px; height:24px; display:flex; align-items:center; justify-content:center; font-weight:700; font-size:0.75rem;"><?= $agn_no ?></span>
                                <strong>🏠 Tanah & Bangunan</strong>
                            </div>
                            <div style="display:flex; gap:0.5rem;">
                                <span
                                    style="background:#e0f2fe; color:#0369a1; padding:0.2rem 0.6rem; border-radius:4px; font-size:0.8rem; font-weight:600;">
                                    <?= strtoupper(str_replace('_', ' ', $jt['kategori_agunan'] ?? '-')) ?>
                                </span>
                                <span
                                    style="background:<?= (($jt['tipe_valuasi'] ?? 'otomatis') === 'manual') ? '#fef2f2' : '#f0fdf4' ?>; color:<?= (($jt['tipe_valuasi'] ?? 'otomatis') === 'manual') ? '#dc2626' : '#16a34a' ?>; padding:0.2rem 0.6rem; border-radius:4px; font-size:0.8rem; font-weight:600;">
                                    <?= (($jt['tipe_valuasi'] ?? 'otomatis') === 'manual') ? '✏️ Manual Override' : '🔄 Otomatis' ?>
                                </span>
                            </div>
                        </div>

                        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 1.5rem;">
                            <div>
                                <h5 style="border-bottom: 1px solid #ccc; padding-bottom: 5px;">Data Fisik & Legalitas</h5>
                                <table style="width:100%; font-size:0.9rem;">
                                    <tr>
                                        <td style="color:#64748B; width:130px;">Alamat</td>
                                        <td>: <?= htmlspecialchars($jt['alamat_agunan'] ?? '-') ?></td>
                                    </tr>
                                    <tr>
                                        <td style="color:#64748B;">Jenis Surat</td>
                                        <td>: <?= htmlspecialchars($jt['jenis_surat'] ?? '-') ?></td>
                                    </tr>
                                    <tr>
                                        <td style="color:#64748B;">No. Surat</td>
                                        <td>: <?= htmlspecialchars($jt['nomor_surat'] ?? '-') ?></td>
                                    </tr>
                                    <tr>
                                        <td style="color:#64748B;">Atas Nama</td>
                                        <td>: <?= htmlspecialchars($jt['atas_nama'] ?? '-') ?></td>
                                    </tr>
                                    <tr>
                                        <td colspan="2">
                                            <hr>
                                        </td>
                                    </tr>
                                    <tr>
                                        <td style="color:#64748B;">Luas Tanah</td>
                                        <td>: <?= $jt['luas_tanah'] ?? 0 ?> m²</td>
                                    </tr>
                                    <tr>
                                        <td style="color:#64748B;">Luas Bangunan</td>
                                        <td>: <?= $jt['luas_bangunan'] ?? 0 ?> m²</td>
                                    </tr>
                                </table>
                            </div>
                            <div>
                                <h5 style="border-bottom: 1px solid #ccc; padding-bottom: 5px;">Analisa Harga (Per m²)</h5>
                                <table style="width:100%; font-size:0.9rem;">
                                    <tr>
                                        <td style="color:#64748B; width:140px;">Harga Tanah (SPPT)</td>
                                        <td>: <?= formatRupiah($jt['harga_tanah_sppt'] ?? 0) ?></td>
                                    </tr>
                                    <tr>
                                        <td style="color:#64748B;">Harga Tanah (Pasar)</td>
                                        <td>: <strong><?= formatRupiah($jt['harga_tanah_pasar'] ?? 0) ?></strong></td>
                                    </tr>
                                    <tr>
                                        <td style="color:#64748B;">Harga Bangunan</td>
                                        <td>: <?= formatRupiah($jt['harga_bangunan_m2'] ?? 0) ?></td>
                                    </tr>
                                </table>
                            </div>
                        </div>

                        <hr style="margin:0.75rem 0; border-top:1px dashed #ccc;">

                        <div
                            style="display:flex; justify-content:space-between; align-items:center; background: #fdf2f8; padding: 0.75rem 1rem; border-radius: 0.5rem; border: 1px solid #fbcfe8;">
                            <div>
                                <span style="display:block; font-size:0.75rem; color:#be185d;">Nilai Wajar Agunan</span>
                                <span
                                    style="font-size:1.1rem; font-weight:bold; color:#be185d;"><?= formatRupiah($jt['nilai_pasar'] ?? 0) ?></span>
                            </div>
                            <div style="text-align:center;">
                                <span style="display:block; font-size:0.75rem; color:#be185d;">
                                    Nilai Taksasi <?php if (($jt['tipe_valuasi'] ?? 'otomatis') === 'manual'): ?><span style="color:#dc2626; font-weight:bold;">(MANUAL <?= floatval($jt['persentase_taksasi'] ?? 0) ?>%)</span><?php else: ?>(<?= ($jt['kategori_agunan'] == 'sawah_tegal') ? '70%' : '75%' ?>)<?php endif; ?>
                                </span>
                                <span
                                    style="font-size:1.25rem; font-weight:bold; color:#9d174d;"><?= formatRupiah($jt['nilai_taksasi'] ?? 0) ?></span>
                                <?php if (($jt['tipe_valuasi'] ?? 'otomatis') === 'manual' && !empty($jt['nilai_taksasi_manual'])): ?>
                                <small style="display:block; color:#666; margin-top:0.25rem; font-size:0.75rem;">
                                    Override dari: <?= formatRupiah($jt['nilai_taksasi_manual']) ?>
                                </small>
                                <?php endif; ?>
                            </div>
                            <div style="text-align:right;">
                                <span style="display:block; font-size:0.75rem; color:#be185d;">Likuidasi (55%)</span>
                                <span
                                    style="font-size:1rem; font-weight:bold; color:#d97706;"><?= formatRupiah($jt['nilai_likuidasi'] ?? 0) ?></span>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>

                <?php
                // Display all kendaraan
                foreach ($jaminan_kendaraan as $jk):
                    $agn_no++;
                    ?>
                    <div
                        style="background:#fff; border-radius:8px; padding:1.25rem; margin-bottom:1rem; border:1px solid #e2e8f0;">
                        <div
                            style="display:flex; justify-content:space-between; align-items:center; margin-bottom:0.75rem;">
                            <div style="display:flex; align-items:center; gap:0.5rem;">
                                <span
                                    style="background:#0D9488; color:#fff; border-radius:50%; width:24px; height:24px; display:flex; align-items:center; justify-content:center; font-weight:700; font-size:0.75rem;"><?= $agn_no ?></span>
                                <strong>🚗 Kendaraan</strong>
                            </div>
                            <span
                                style="background:<?= (($jk['tipe_valuasi'] ?? 'otomatis') === 'manual') ? '#fef2f2' : '#f0fdf4' ?>; color:<?= (($jk['tipe_valuasi'] ?? 'otomatis') === 'manual') ? '#dc2626' : '#16a34a' ?>; padding:0.2rem 0.6rem; border-radius:4px; font-size:0.8rem; font-weight:600;">
                                <?= (($jk['tipe_valuasi'] ?? 'otomatis') === 'manual') ? '✏️ Manual Override' : '🔄 Otomatis' ?>
                            </span>
                        </div>
                        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 1.5rem;">
                            <table style="width:100%; font-size:0.9rem;">
                                <tr>
                                    <td style="color:#64748B; width:130px;">Kendaraan</td>
                                    <td>: <?= htmlspecialchars($jk['merk'] ?? '') ?>
                                        <?= htmlspecialchars($jk['tipe'] ?? '') ?></td>
                                </tr>
                                <tr>
                                    <td style="color:#64748B;">Tahun</td>
                                    <td>: <?= $jk['tahun_pembuatan'] ?? '-' ?></td>
                                </tr>
                                <tr>
                                    <td style="color:#64748B;">No. Polisi</td>
                                    <td>: <?= htmlspecialchars($jk['no_polisi'] ?? '-') ?></td>
                                </tr>
                            </table>
                            <table style="width:100%; font-size:0.9rem;">
                                <tr>
                                    <td style="color:#64748B; width:130px;">Pemilik BPKB</td>
                                    <td>: <?= htmlspecialchars($jk['nama_pemilik'] ?? '-') ?></td>
                                </tr>
                                <tr>
                                    <td style="color:#64748B;">No Rangka</td>
                                    <td>: <?= htmlspecialchars($jk['no_rangka'] ?? '-') ?></td>
                                </tr>
                                <tr>
                                    <td style="color:#64748B;">No Mesin</td>
                                    <td>: <?= htmlspecialchars($jk['no_mesin'] ?? '-') ?></td>
                                </tr>
                                <?php if ((isset($jk['no_bpkb']) && $jk['no_bpkb'] !== '') || (isset($jk['no_stnk']) && $jk['no_stnk'] !== '')): ?>
                                <tr style="background:#f0f9ff; border-top:1px solid #bfdbfe;">
                                    <td style="color:#0369a1; font-weight:600;">No BPKB</td>
                                    <td>: <?= htmlspecialchars($jk['no_bpkb'] ?? $jk['no_stnk']) ?></td>
                                </tr>
                                <?php if (isset($jk['masa_berlaku_stnk']) && !is_null($jk['masa_berlaku_stnk']) && $jk['masa_berlaku_stnk'] !== ''): ?>
                                <tr style="background:#f0f9ff;">
                                    <td style="color:#0369a1; font-weight:600;">Masa Berlaku BPKB</td>
                                    <td>: <?= date('d F Y', strtotime($jk['masa_berlaku_stnk'])) ?></td>
                                </tr>
                                <?php endif; ?>
                                <?php endif; ?>
                            </table>
                        </div>
                        <hr style="margin:0.75rem 0; border-top:1px dashed #ccc;">
                        <div style="display:flex; justify-content:space-between; align-items:center;">
                            <div>
                                <span style="display:block; font-size:0.75rem; color:#64748B;">Nilai Pasar</span>
                                <span
                                    style="font-size:1.1rem; font-weight:bold; color:#0F766E;"><?= formatRupiah($jk['nilai_pasar'] ?? 0) ?></span>
                            </div>
                            <div style="text-align:center;">
                                <span style="display:block; font-size:0.75rem; color:#64748B;">
                                    Taksasi <?php if (($jk['tipe_valuasi'] ?? 'otomatis') === 'manual'): ?><span style="color:#dc2626; font-weight:bold;">(MANUAL <?= floatval($jk['persentase_taksasi'] ?? 0) ?>%)</span><?php else: ?>(60%)<?php endif; ?>
                                </span>
                                <span
                                    style="font-size:1.1rem; font-weight:bold; color:#059669;"><?= formatRupiah($jk['nilai_taksasi'] ?? 0) ?></span>
                                <?php if (($jk['tipe_valuasi'] ?? 'otomatis') === 'manual' && !empty($jk['nilai_taksasi_manual'])): ?>
                                <small style="display:block; color:#666; margin-top:0.25rem; font-size:0.75rem;">
                                    Override dari: <?= formatRupiah($jk['nilai_taksasi_manual']) ?>
                                </small>
                                <?php endif; ?>
                            </div>
                            <div style="text-align:right;">
                                <span style="display:block; font-size:0.75rem; color:#64748B;">Likuidasi (50%)</span>
                                <span
                                    style="font-size:1.1rem; font-weight:bold; color:#D97706;"><?= formatRupiah($jk['nilai_likuidasi'] ?? 0) ?></span>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>

                <?php
                // Display all emas
                foreach ($jaminan_emas as $je):
                    $agn_no++;
                    ?>
                    <div
                        style="background:#fff; border-radius:8px; padding:1.25rem; margin-bottom:1rem; border:2px solid #fcd34d;">
                        <div
                            style="display:flex; justify-content:space-between; align-items:center; margin-bottom:0.75rem;">
                            <div style="display:flex; align-items:center; gap:0.5rem;">
                                <span
                                    style="background:#f59e0b; color:#fff; border-radius:50%; width:24px; height:24px; display:flex; align-items:center; justify-content:center; font-weight:700; font-size:0.75rem;"><?= $agn_no ?></span>
                                <strong>💛 EMAS</strong>
                            </div>
                        </div>
                        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 1.5rem;">
                            <table style="width:100%; font-size:0.9rem;">
                                <tr>
                                    <td style="color:#64748B; width:130px;">Harga per Gram (Rp)</td>
                                    <td>: <?= formatRupiah($je['harga_per_gram'] ?? 0) ?></td>
                                </tr>
                                <tr>
                                    <td style="color:#64748B;">Berat (gram)</td>
                                    <td>: <?= number_format($je['berat'] ?? 0, 3, ',', '.') ?> g</td>
                                </tr>
                            </table>
                        </div>
                        <hr style="margin:0.75rem 0; border-top:1px dashed #ccc;">
                        <div style="display:flex; justify-content:space-between; align-items:center;">
                            <div>
                                <span style="display:block; font-size:0.75rem; color:#92400e;">Nilai Pasar</span>
                                <span
                                    style="font-size:1.1rem; font-weight:bold; color:#b45309;"><?= formatRupiah($je['nilai_pasar'] ?? 0) ?></span>
                            </div>
                            <div style="text-align:right;">
                                <span style="display:block; font-size:0.75rem; color:#92400e;">Likuidasi Bank (90%)</span>
                                <span
                                    style="font-size:1rem; font-weight:bold; color:#d97706;"><?= formatRupiah($je['nilai_likuidasi'] ?? 0) ?></span>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>

                <?php if ($total_agunan_count > 0): ?>
                    <!-- AGGREGATE TOTALS -->
                    <div
                        style="background:linear-gradient(135deg,#1e293b,#334155); color:#fff; padding:1.25rem; border-radius:10px; margin-top:0.5rem;">
                        <h4
                            style="margin:0 0 0.75rem 0; font-size:0.8rem; text-transform:uppercase; letter-spacing:1px; opacity:0.7;">
                            📊 REKAPITULASI TOTAL SELURUH JAMINAN (<?= $total_agunan_count ?> Agunan)</h4>
                        <div
                            style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:1rem;">
                            <div>
                                <div style="font-size:0.75rem; opacity:0.7;">Total Nilai Pasar</div>
                                <div style="font-size:1.25rem; font-weight:800;"><?= formatRupiah($total_nilai_pasar) ?>
                                </div>
                            </div>
                            <div style="text-align:center;">
                                <div style="font-size:0.75rem; opacity:0.7;">Total Nilai Taksasi</div>
                                <div style="font-size:1.25rem; font-weight:800; color:#fbbf24;">
                                    <?= formatRupiah($total_nilai_taksasi) ?></div>
                            </div>
                            <div style="text-align:right;">
                                <div style="font-size:0.75rem; opacity:0.7;">Total Nilai Likuidasi</div>
                                <div style="font-size:1.25rem; font-weight:800; color:#34d399;">
                                    <?= formatRupiah($total_nilai_likuidasi) ?></div>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>

                <?php if (!empty($agunan_foto_all) || !empty($data['foto_rumah']) || !empty($data['file_jaminan'])): ?>
                <div style="background:#fff; border-radius:8px; padding:1.25rem; margin-top:1.5rem; border:1px solid #e2e8f0;">
                    <h4 style="margin:0 0 1rem 0; color:#0F766E;">📸 Dokumentasi Jaminan</h4>
                    <div style="display:flex; flex-wrap:wrap; gap:1rem;">
                        <?php if (!empty($data['foto_rumah'])): ?>
                            <div style="border:1px solid #cbd5e1; padding:0.5rem; border-radius:6px; background:#f8fafc; text-align:center;">
                                <a href="assets/uploads/<?= htmlspecialchars($data['foto_rumah']) ?>" target="_blank">
                                    <img src="assets/uploads/<?= htmlspecialchars($data['foto_rumah']) ?>" alt="Foto Rumah" style="width:150px; height:100px; object-fit:cover; border-radius:4px; display:block; margin-bottom:0.5rem;">
                                </a>
                                <span style="font-size:0.75rem; color:#475569;">[Legacy] Foto Rumah</span>
                            </div>
                        <?php endif; ?>
                        <?php if (!empty($data['file_jaminan'])): ?>
                            <div style="border:1px solid #cbd5e1; padding:0.5rem; border-radius:6px; background:#f8fafc; text-align:center;">
                                <a href="assets/uploads/<?= htmlspecialchars($data['file_jaminan']) ?>" target="_blank">
                                    <img src="assets/uploads/<?= htmlspecialchars($data['file_jaminan']) ?>" alt="File Jaminan" style="width:150px; height:100px; object-fit:cover; border-radius:4px; display:block; margin-bottom:0.5rem;">
                                </a>
                                <span style="font-size:0.75rem; color:#475569;">[Legacy] File Jaminan</span>
                            </div>
                        <?php endif; ?>
                        <?php foreach ($agunan_foto_all as $af): ?>
                            <div style="border:1px solid #cbd5e1; padding:0.5rem; border-radius:6px; background:#f8fafc; text-align:center; max-width:160px;">
                                <a href="assets/uploads/<?= htmlspecialchars($af['nama_file']) ?>" target="_blank">
                                    <img src="assets/uploads/<?= htmlspecialchars($af['nama_file']) ?>" alt="Foto" style="width:150px; height:100px; object-fit:cover; border-radius:4px; display:block; margin-bottom:0.5rem;">
                                </a>
                                <span style="font-size:0.75rem; color:#475569; display:block; line-height:1.2; word-break:break-all;">
                                    <?= htmlspecialchars($af['agunan_desc'] ?: strtoupper($af['tipe_jaminan'])) ?>
                                </span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>
            </div>

            <!-- III. Struktur Kredit & IV. Data Agunan -->
            <!-- Note: IV. Agunan is already displayed above in previous section 99-171? No, 99-170 is IV. Analisa Agunan. -->
            <!-- Wait, in detail.php based on view step 272:
                 Lines 99-170 is "IV. Analisa Agunan".
                 Lines 173-175 is "Tujuan Kredit" and "Jangka Waktu" text.
                 So I will replace 173-175 with the new table.
            -->

            <!-- IV. NERACA -->
            <?php if ($neraca): ?>
            <?php
            $neracaDetailEval = hitungNeracaSebelumDanSesudah($neraca, (float)($data['jumlah_kredit'] ?? 0), (string)($data['tujuan_kredit'] ?? ''));
            $nsb = $neracaDetailEval['sebelum'];
            $nss = $neracaDetailEval['sesudah'];
            $rincTanahD = !empty($neraca['rincian_tanah_json']) ? (json_decode($neraca['rincian_tanah_json'], true) ?: []) : [];
            $rincKendD = !empty($neraca['rincian_kendaraan_json']) ? (json_decode($neraca['rincian_kendaraan_json'], true) ?: []) : [];
            ?>
            <div style="background: #F8FAFC; padding: 1.5rem; border-left: 4px solid #3B82F6; margin-bottom: 2rem; border-radius:0 0.5rem 0.5rem 0; clear: both;">
                <h3 style="color:#1E40AF; margin-bottom:1rem;">IV. Neraca (Posisi Keuangan - Sebelum & Sesudah Kredit)</h3>

                <!-- NERACA SEBELUM KREDIT -->
                <div style="background:#f0fdf4; padding:1.5rem; border-radius:8px; border-left:4px solid #16a34a; margin-bottom:2rem;">
                    <h4 style="color:#16a34a; margin-top:0; margin-bottom:1rem;">📋 Neraca Sebelum Kredit</h4>
                    <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 1.5rem;">
                        <div>
                            <h5 style="color:#059669; border-bottom:1px solid #10B981; padding-bottom:0.5rem; margin-bottom:0.5rem;">Aktiva</h5>
                            <table style="width:100%; font-size:0.95rem;">
                                <tr><td style="color:#64748B;">Kas</td><td style="text-align:right; font-weight:600;"><?= formatRupiah($nsb['kas']) ?></td></tr>
                                <tr><td style="color:#64748B;">Tabungan</td><td style="text-align:right; font-weight:600;"><?= formatRupiah($nsb['tabungan']) ?></td></tr>
                                <tr><td style="color:#64748B;">Tanah & Bangunan</td><td style="text-align:right; font-weight:600;"><?= formatRupiah($nsb['tanah']) ?></td></tr>
                                <?php foreach ($rincTanahD as $rt): ?>
                                    <tr><td style="color:#94a3b8; font-size:0.8rem; padding-left:10px;">• <?= htmlspecialchars($rt['nama'] ?? '-') ?></td><td style="text-align:right; font-size:0.8rem; color:#64748b;"><?= formatRupiah($rt['nilai'] ?? 0) ?></td></tr>
                                <?php endforeach; ?>
                                <tr><td style="color:#64748B;">Kendaraan</td><td style="text-align:right; font-weight:600;"><?= formatRupiah($nsb['kendaraan']) ?></td></tr>
                                <?php foreach ($rincKendD as $rk): ?>
                                    <tr><td style="color:#94a3b8; font-size:0.8rem; padding-left:10px;">• <?= htmlspecialchars($rk['nama'] ?? '-') ?></td><td style="text-align:right; font-size:0.8rem; color:#64748b;"><?= formatRupiah($rk['nilai'] ?? 0) ?></td></tr>
                                <?php endforeach; ?>
                                <tr><td style="color:#64748B;">Stok Barang Dagang & Lainnya</td><td style="text-align:right; font-weight:600;"><?= formatRupiah($nsb['stok'] + $nsb['lainnya']) ?></td></tr>
                                <tr><td colspan="2"><hr style="margin:0.25rem 0;"></td></tr>
                                <tr><td style="color:#065F46; font-weight:bold;">TOTAL AKTIVA</td><td style="text-align:right; font-weight:bold; color:#065F46;"><?= formatRupiah($nsb['total_aktiva']) ?></td></tr>
                            </table>
                        </div>
                        <div>
                            <h5 style="color:#DC2626; border-bottom:1px solid #EF4444; padding-bottom:0.5rem; margin-bottom:0.5rem;">Pasiva</h5>
                            <table style="width:100%; font-size:0.95rem;">
                                <tr><td style="color:#64748B;">Pajak & Kewajiban Lain</td><td style="text-align:right; font-weight:600;"><?= formatRupiah($nsb['pajak_pbb']) ?></td></tr>
                                <tr><td style="color:#64748B;">Pinjaman Bank Lain</td><td style="text-align:right; font-weight:600;"><?= formatRupiah($nsb['pinjaman_bank_lain']) ?></td></tr>
                                <tr><td style="color:#64748B;">Pinjaman Bank Wonosobo</td><td style="text-align:right; font-weight:600;"><?= formatRupiah($nsb['pinjaman_bawon']) ?></td></tr>
                                <tr><td style="color:#64748B; font-weight:bold;">Modal Sendiri</td><td style="text-align:right; font-weight:bold; color:#4F46E5; font-size:1.05rem;"><?= formatRupiah($nsb['modal'] ?? 0) ?></td></tr>
                                <tr><td colspan="2"><hr style="margin:0.25rem 0;"></td></tr>
                                <tr><td style="color:#991B1B; font-weight:bold;">TOTAL PASIVA</td><td style="text-align:right; font-weight:bold; color:#991B1B;"><?= formatRupiah($nsb['total_pasiva']) ?></td></tr>
                                <tr><td style="color:#64748B;">Selisih & Status</td><td style="text-align:right; font-weight:700; color:<?= $nsb['status'] === 'SEIMBANG' ? '#059669' : '#b45309' ?>;"><?= formatRupiah($nsb['selisih']) ?> (<?= htmlspecialchars($nsb['status']) ?>)</td></tr>
                            </table>
                        </div>
                    </div>
                </div>

                <!-- NERACA SESUDAH KREDIT -->
                <div style="background:#fef3c7; padding:1.5rem; border-radius:8px; border-left:4px solid #d97706;">
                    <h4 style="color:#d97706; margin-top:0; margin-bottom:1rem;">📝 Neraca Sesudah Kredit (Proyeksi Tanpa Modal Penyeimbang Otomatis)</h4>
                    <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 1.5rem;">
                        <div>
                            <h5 style="color:#059669; border-bottom:1px solid #10B981; padding-bottom:0.5rem; margin-bottom:0.5rem;">Aktiva</h5>
                            <table style="width:100%; font-size:0.95rem;">
                                <tr><td style="color:#64748B;">Kas & Tabungan</td><td style="text-align:right; font-weight:600;"><?= formatRupiah($nss['kas'] + $nss['tabungan']) ?></td></tr>
                                <tr><td style="color:#64748B;">Tanah & Bangunan</td><td style="text-align:right; font-weight:600;"><?= formatRupiah($nss['tanah']) ?></td></tr>
                                <tr><td style="color:#64748B;">Kendaraan</td><td style="text-align:right; font-weight:600;"><?= formatRupiah($nss['kendaraan']) ?></td></tr>
                                <tr><td style="color:#64748B;">Stok & Lainnya</td><td style="text-align:right; font-weight:600;"><?= formatRupiah($nss['stok'] + $nss['lainnya']) ?></td></tr>
                                <tr><td colspan="2"><hr style="margin:0.25rem 0;"></td></tr>
                                <tr><td style="color:#065F46; font-weight:bold;">TOTAL AKTIVA</td><td style="text-align:right; font-weight:bold; color:#065F46;"><?= formatRupiah($nss['total_aktiva']) ?></td></tr>
                            </table>
                        </div>
                        <div>
                            <h5 style="color:#DC2626; border-bottom:1px solid #EF4444; padding-bottom:0.5rem; margin-bottom:0.5rem;">Pasiva</h5>
                            <table style="width:100%; font-size:0.95rem;">
                                <tr><td style="color:#64748B;">Pajak & Kewajiban Lain</td><td style="text-align:right; font-weight:600;"><?= formatRupiah($nss['pajak_pbb']) ?></td></tr>
                                <tr><td style="color:#64748B;">Pinjaman Bank Lain</td><td style="text-align:right; font-weight:600;"><?= formatRupiah($nss['pinjaman_bank_lain']) ?></td></tr>
                                <tr><td style="color:#64748B;">Pinjaman Bank Wonosobo (Baru + Eksisting)</td><td style="text-align:right; font-weight:600;"><?= formatRupiah($nss['pinjaman_bawon']) ?></td></tr>
                                <tr><td style="color:#64748B; font-weight:bold;">Modal Sendiri (Tetap / Perubahan Sah)</td><td style="text-align:right; font-weight:bold; color:#4F46E5; font-size:1.05rem;"><?= formatRupiah($nss['modal']) ?></td></tr>
                                <tr><td colspan="2"><hr style="margin:0.25rem 0;"></td></tr>
                                <tr><td style="color:#991B1B; font-weight:bold;">TOTAL PASIVA</td><td style="text-align:right; font-weight:bold; color:#991B1B;"><?= formatRupiah($nss['total_pasiva']) ?></td></tr>
                            </table>
                        </div>
                    </div>
                    
                    <div style="margin-top:1rem; padding:1rem; border-radius:6px; <?= $nss['status'] === 'SEIMBANG' ? 'background:#dcfce7; color:#166534;' : 'background:#fee2e2; color:#b91c1c;' ?>">
                        <?php if ($nss['status'] === 'SEIMBANG'): ?>
                            ✅ <strong>Status: SEIMBANG</strong> (Total Aktiva = Total Pasiva = <?= formatRupiah($nss['total_aktiva']) ?>)
                        <?php else: ?>
                            ⚠️ <strong>Status: <?= htmlspecialchars($nss['status']) ?></strong> — Selisih: <strong><?= formatRupiah($nss['selisih']) ?></strong><br>
                            <small><?= htmlspecialchars(implode(' ', (array)$nss['catatan'])) ?></small>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <!-- V. STRUKTUR KREDIT -->
            <div style="background: #Faf5ff; padding: 1.5rem; border-left: 4px solid #9333ea; margin-bottom: 2rem; border-radius:0 0.5rem 0.5rem 0; clear: both;">
                <h3 style="color:#7e22ce; margin-bottom:1rem;">V. Struktur Kredit</h3>
                <div style="background:#fff; border-radius:8px; padding:1.25rem; border:1px solid #e9d5ff;">
                    <table style="width:100%; font-size:0.95rem;">
                        <tr>
                            <td style="color:#64748B; width:150px; padding-bottom:0.5rem;">Jenis Kredit & Sistem</td>
                            <td style="padding-bottom:0.5rem;">: <span
                                    class="badge badge-process"><?= htmlspecialchars($data['jenis_kredit'] ?? '-') ?></span>
                                &bull; <strong><?= htmlspecialchars($sistemAngsuranDetail) ?></strong>
                                <?= !empty($data['jenis_pinjaman']) ? ' (' . htmlspecialchars($data['jenis_pinjaman']) . ')' : '' ?>
                            </td>
                        </tr>
                        <tr>
                            <td style="color:#64748B; padding-bottom:0.5rem;">Plafon Pengajuan</td>
                            <td style="padding-bottom:0.5rem;">: <strong style="color:#16a34a; font-size:1.1rem;"><?= formatRupiah($data['jumlah_kredit']) ?></strong></td>
                        </tr>
                        <tr>
                            <td style="color:#64748B; padding-bottom:0.5rem;">Tenor, Bunga & Angsuran</td>
                            <td style="padding-bottom:0.5rem;">: <strong><?= (int)$data['jangka_waktu'] ?> Bulan</strong> &bull; <?= htmlspecialchars((string)($data['suku_bunga'] ?? '0')) ?>% p.a. &bull; Angsuran: <strong><?= formatRupiah(((float)($data['angsuran_diajukan'] ?? 0)) > 0 ? $data['angsuran_diajukan'] : $angsuranDetailCalc['angsuran_bulanan']) ?></strong></td>
                        </tr>
                        <tr>
                            <td style="color:#64748B; vertical-align:top;">Tujuan</td>
                            <td>: <span style="background:#f1f5f9; padding:0.25rem 0.5rem; border-radius:4px; display:inline-block; font-style:italic;"><?= nl2br(htmlspecialchars($data['tujuan_kredit'])) ?></span></td>
                        </tr>
                    </table>
                </div>
            </div>
            <!-- VI. ANALISA 6C -->
            <?php if ($analisa_6c): ?>
            <?php
            // Compute display scores from stored integer scores (1-5 scale)
            $s6c_char   = intval($analisa_6c['character_score']  ?? 0);
            $s6c_cap    = intval($analisa_6c['capacity_score']   ?? 0);
            $s6c_capit  = intval($analisa_6c['capital_score']    ?? 0);
            $s6c_cond   = intval($analisa_6c['condition_score']  ?? 0);
            $s6c_coll   = intval($analisa_6c['collateral_score'] ?? 0);
            $s6c_const  = intval($analisa_6c['constraint_score'] ?? 0);
            $s6c_total  = floatval($analisa_6c['total_score']    ?? 0);
            $s6c_rekomendasi = $analisa_6c['rekomendasi'] ?? '-';
            $s6c_catatan = $analisa_6c['catatan_5c'] ?? '';

            // Grade helper - Display Scale (5=Best, 1=Worst)
            function gradeLabel6C(int $score): string {
                if ($score == 5) return 'Sangat Baik';
                if ($score == 4) return 'Baik';
                if ($score == 3) return 'Cukup';
                if ($score == 2) return 'Kurang';
                if ($score == 1) return 'Sangat Kurang';
                return '-';
            }
            function scoreColor6C(int $score): string {
                if ($score >= 4) return '#059669';    // Green for 4-5 (Good)
                if ($score == 3) return '#D97706';    // Orange for 3 (Neutral)
                return '#DC2626';                     // Red for 1-2 (Bad)
            }
            ?>
            <div style="background: #FEF3C7; padding: 1.25rem; border-left: 4px solid #F59E0B; margin-bottom: 2rem; border-radius:0 0.5rem 0.5rem 0; clear: both; overflow: hidden;">
                <h3 style="color:#B45309; margin:0 0 1rem 0; font-size:1rem; font-weight:700;">VI. Hasil Analisa 6C</h3>

                <!-- 6C Score Cards - Responsive Grid -->
                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(100px, 1fr)); gap: 0.6rem; margin-bottom: 1.2rem;">
                    <?php
                    $sixc_items = [
                        ['label'=>'Character',  'score'=>$s6c_char,  'note'=>$analisa_6c['catatan_character']??''],
                        ['label'=>'Capacity',   'score'=>$s6c_cap,   'note'=>$analisa_6c['catatan_capacity']??''],
                        ['label'=>'Capital',    'score'=>$s6c_capit, 'note'=>$analisa_6c['catatan_capital']??''],
                        ['label'=>'Condition',  'score'=>$s6c_cond,  'note'=>$analisa_6c['catatan_condition']??''],
                        ['label'=>'Collateral', 'score'=>$s6c_coll,  'note'=>$analisa_6c['catatan_collateral']??''],
                        ['label'=>'Constraint', 'score'=>$s6c_const, 'note'=>$analisa_6c['catatan_constraint_risk']??''],
                    ];
                    foreach ($sixc_items as $ci):
                        $clr = scoreColor6C($ci['score']);
                    ?>
                    <div style="background: #fff; padding: 0.55rem; border-radius: 0.35rem; border: 1px solid #FDE68A; box-shadow: 0 1px 2px rgba(0,0,0,0.08); text-align: center; display: flex; flex-direction: column; justify-content: space-between; min-height: 90px;">
                        <div>
                            <div style="font-size: 0.65rem; color: #92400E; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px; margin-bottom: 0.25rem; line-height: 1.2;"><?= $ci['label'] ?></div>
                            <div style="display: flex; justify-content: center; align-items: baseline; gap: 0.2rem; margin: 0.3rem 0;">
                                <span style="font-size: 1.5rem; font-weight: 800; color: <?= $clr ?>; line-height: 1;"><?= $ci['score'] ?></span>
                                <span style="font-size: 0.6rem; color: <?= $clr ?>; font-weight: 600;"><?= gradeLabel6C($ci['score']) ?></span>
                            </div>
                        </div>
                        <?php if (!empty($ci['note'])): ?>
                        <p style="font-size: 0.65rem; color: #6B7280; margin: 0.2rem 0 0 0; line-height: 1.2; overflow: hidden; text-overflow: ellipsis; display: -webkit-box; -webkit-line-clamp: 1; -webkit-box-orient: vertical; word-break: break-word;"><?= htmlspecialchars($ci['note']) ?></p>
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                </div>

                <!-- Summary Row - 3 items in responsive grid -->
                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(110px, 1fr)); gap: 0.6rem; margin-bottom: 1rem;">
                    <!-- Total Score -->
                    <div style="background: #fff8e1; border: 1px solid #fcd34d; border-radius: 5px; padding: 0.6rem; box-shadow: 0 1px 2px rgba(0,0,0,0.05); text-align: center;">
                        <div style="font-size: 0.7rem; color: #92400E; font-weight: 600; margin-bottom: 0.2rem;">TOTAL SKOR</div>
                        <div style="font-size: 1.4rem; font-weight: 800; color: #B45309;"><?= $s6c_total ?></div>
                        <div style="font-size: 0.65rem; color: #92400E; margin-top: 0.1rem;">dari 5</div>
                    </div>

                    <!-- Status Kelayakan -->
                    <div style="background: #fff8e1; border: 1px solid #fcd34d; border-radius: 5px; padding: 0.6rem; box-shadow: 0 1px 2px rgba(0,0,0,0.05); text-align: center;">
                        <div style="font-size: 0.7rem; color: #92400E; font-weight: 600; margin-bottom: 0.2rem;">STATUS</div>
                        <?php 
                            $status_layak = tentukan_status_kelayakan($s6c_total);
                            $label_layak = get_status_kelayakan_label($s6c_total);
                        ?>
                        <div style="font-size: 0.85rem; font-weight: 800; color: <?= $status_layak['warna'] ?>; line-height: 1.3; word-break: break-word;"><?= $label_layak ?></div>
                    </div>

                    <!-- Rekomendasi -->
                    <div style="background: #fff8e1; border: 1px solid #fcd34d; border-radius: 5px; padding: 0.6rem; box-shadow: 0 1px 2px rgba(0,0,0,0.05); text-align: center;">
                        <div style="font-size: 0.7rem; color: #92400E; font-weight: 600; margin-bottom: 0.2rem;">REKOMENDASI</div>
                        <div style="font-size: 0.7rem; font-weight: 700; color: #374151; line-height: 1.3;"><?= $status_layak['rekomendasi'] ?></div>
                    </div>
                </div>

                <!-- Repayment Capacity Box -->
                <?php
                    $repayment_capacity = floatval($data['repayment_capacity'] ?? 0);
                    $angsuran_diajukan = floatval($data['angsuran_diajukan'] ?? 0);
                    $display_angsuran = $angsuran_diajukan > 0 ? $angsuran_diajukan : ($angsuranDetailCalc['angsuran_bulanan'] ?? 0);
                    $status_kelayakan_repayment = trim($data['status_kelayakan'] ?? '');
                    if ($status_kelayakan_repayment === '') {
                        $status_kelayakan_repayment = ($repayment_capacity >= $display_angsuran) ? 'LAYAK' : 'TIDAK LAYAK';
                    }
                    $rc_color = ($status_kelayakan_repayment === 'LAYAK') ? '#15803d' : '#b91c1c';
                    $margin_keamanan = $repayment_capacity - $display_angsuran;
                ?>
                <div style="background: #ecfdf5; border: 1px solid #a7f3d0; border-radius: 5px; padding: 0.7rem; margin-bottom: 1rem; box-shadow: 0 1px 2px rgba(0,0,0,0.05);">
                    <div style="display: flex; justify-content: space-between; align-items: center; gap: 0.5rem; margin-bottom: 0.5rem; flex-wrap: wrap;">
                        <span style="font-size: 0.7rem; color: #065f46; font-weight: 600;">UJI KELAYAKAN ANGSURAN (<?= htmlspecialchars($sistemAngsuranDetail) ?>)</span>
                        <span style="font-size: 0.9rem; font-weight: 800; color: <?= $rc_color ?>;"><?= htmlspecialchars($status_kelayakan_repayment) ?></span>
                    </div>
                    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(100px, 1fr)); gap: 0.5rem; font-size: 0.75rem; color: #334155;">
                        <div style="background: rgba(255,255,255,0.5); padding: 0.4rem; border-radius: 3px;">
                            <span style="color: #065f46; font-weight: 600;"><?= $jenis_template_detail === 'PERANGKAT_DESA' ? 'RC (Sisa Gaji Komite):' : 'RC (75%):' ?></span><br>
                            <span style="font-weight: 700;"><?= formatRupiah($repayment_capacity) ?></span>
                        </div>
                        <div style="background: rgba(255,255,255,0.5); padding: 0.4rem; border-radius: 3px;">
                            <span style="color: #065f46; font-weight: 600;"><?= $jenis_template_detail === 'PERANGKAT_DESA' ? 'Angsuran Perbulan (Komite):' : 'Angsuran (' . htmlspecialchars($sistemAngsuranDetail) . '):' ?></span><br>
                            <span style="font-weight: 700;"><?= formatRupiah($display_angsuran) ?></span>
                        </div>
                        <div style="background: rgba(255,255,255,0.5); padding: 0.4rem; border-radius: 3px;">
                            <span style="color: #065f46; font-weight: 600;">Margin:</span><br>
                            <span style="font-weight: 700;"><?= formatRupiah($margin_keamanan) ?></span>
                        </div>
                    </div>
                </div>

                <!-- Catatan Analisa -->
                <?php if (!empty($s6c_catatan)): ?>
                <div style="background: #fff8e1; border: 1px solid #fcd34d; border-radius: 5px; padding: 0.7rem; box-shadow: 0 1px 2px rgba(0,0,0,0.05);">
                    <div style="font-size: 0.7rem; color: #92400E; font-weight: 600; margin-bottom: 0.4rem;">CATATAN ANALISA</div>
                    <p style="margin: 0; font-size: 0.8rem; color: #374151; line-height: 1.5; word-break: break-word;"><?= nl2br(htmlspecialchars($s6c_catatan)) ?></p>
                </div>
                <?php endif; ?>
            </div>
            <?php endif; ?>

            <?php
            $dokumenBundle = getPengajuanDokumenBundle(
                $data,
                $jaminan_tanah ?? [],
                $jaminan_kendaraan ?? [],
                $jaminan_emas ?? [],
                $agunan_foto_all ?? [],
                __DIR__
            );
            $docCategoryMeta = [
                'pendukung_usaha' => ['title' => 'Data Pendukung Usaha (KTP/SK/Dll)', 'empty' => 'Tidak ada dokumen pendukung usaha.'],
                'dokumen_jaminan' => ['title' => 'Dokumen Jaminan (Scan)', 'empty' => 'Tidak ada dokumen scan jaminan.'],
                'foto_rumah_agunan' => ['title' => 'Foto Rumah / Agunan', 'empty' => 'Tidak ada foto rumah/agunan.'],
                'foto_usaha' => ['title' => 'Foto Usaha', 'empty' => 'Tidak ada foto usaha.'],
            ];
            ?>
            <?php if (($dokumenBundle['missing_count'] ?? 0) > 0): ?>
                <div class="alert alert-warning" style="margin-top: 0.75rem;">
                    <span>⚠️</span>
                    <div><strong>Perhatian:</strong> Terdapat <?= (int) $dokumenBundle['missing_count'] ?> referensi file dokumen yang tidak ditemukan fisiknya di folder server.</div>
                </div>
            <?php endif; ?>

            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 1rem; margin-top: 1rem;">
                <?php foreach ($docCategoryMeta as $catKey => $catMeta):
                    $catItems = $dokumenBundle[$catKey] ?? [];
                ?>
                    <div class="card" style="padding: 1rem; margin-bottom: 0;">
                        <div style="display:flex; justify-content:space-between; align-items:center; gap:0.5rem; margin-bottom:0.75rem; border-bottom:1px solid var(--border); padding-bottom:0.5rem;">
                            <strong style="font-size:0.9rem;"><?= htmlspecialchars($catMeta['title']) ?></strong>
                            <span class="badge <?= !empty($catItems) ? 'badge-success' : 'badge-secondary' ?>"><?= count($catItems) ?> file</span>
                        </div>

                        <?php if (!empty($catItems)): ?>
                            <div class="doc-grid-gallery">
                                <?php foreach ($catItems as $item):
                                    $itemUrl = $item['url_rel'] ?? '';
                                    $itemLabel = $item['label'] ?? $item['filename'];
                                    $itemExists = !empty($item['exists']);
                                ?>
                                    <div class="doc-card-item">
                                        <?php if ($itemExists && !empty($item['is_image'])): ?>
                                            <img src="<?= htmlspecialchars($itemUrl) ?>"
                                                 alt="<?= htmlspecialchars($itemLabel) ?>"
                                                 class="doc-thumb"
                                                 onclick="openLightbox(<?= htmlspecialchars(json_encode($itemUrl), ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars(json_encode($itemLabel . ' (' . $item['filename'] . ')'), ENT_QUOTES, 'UTF-8') ?>)">
                                            <div class="doc-meta">
                                                <div class="doc-label" title="<?= htmlspecialchars($item['filename']) ?>"><?= htmlspecialchars($itemLabel) ?></div>
                                                <div class="doc-actions">
                                                    <a href="<?= htmlspecialchars($itemUrl) ?>" target="_blank" class="btn btn-secondary btn-sm">Buka File</a>
                                                </div>
                                            </div>
                                        <?php elseif ($itemExists): ?>
                                            <div class="doc-pdf-box">
                                                <span style="font-size:1.5rem;">📄</span>
                                                <span style="font-size:0.75rem; font-weight:700; text-transform:uppercase; color:var(--primary);"><?= htmlspecialchars($item['ext'] ?: 'FILE') ?></span>
                                            </div>
                                            <div class="doc-meta">
                                                <div class="doc-label" title="<?= htmlspecialchars($item['filename']) ?>"><?= htmlspecialchars($itemLabel) ?></div>
                                                <div class="doc-actions">
                                                    <a href="<?= htmlspecialchars($itemUrl) ?>" target="_blank" class="btn btn-primary btn-sm">Lihat Dokumen</a>
                                                </div>
                                            </div>
                                        <?php else: ?>
                                            <div class="doc-pdf-box" style="background:#FEF2F2; color:#991B1B;">
                                                <span style="font-size:1.25rem;">⚠️</span>
                                                <span style="font-size:0.72rem; font-weight:600;">File tidak ditemukan</span>
                                            </div>
                                            <div class="doc-meta">
                                                <div class="doc-label"><?= htmlspecialchars($itemLabel) ?></div>
                                                <small class="text-danger" style="font-size:0.72rem; word-break:break-all;"><?= htmlspecialchars($item['filename']) ?></small>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php else: ?>
                            <p class="text-muted" style="font-size:0.82rem; margin:0;"><?= htmlspecialchars($catMeta['empty']) ?></p>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>

                <!-- Multiple Agunan Foto (NEW) -->
                <div class="card" style="padding: 1rem; grid-column: 1 / -1;">
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1rem;">
                        <strong style="display:block;">📸 Foto Agunan (Multiple)</strong>
                        <?php if ($can_edit): ?>
                        <small style="color:#0369A1; cursor:pointer;" onclick="document.getElementById('add_agunan_foto_form').style.display = document.getElementById('add_agunan_foto_form').style.display === 'none' ? 'block' : 'none';">
                            + Tambah Foto
                        </small>
                        <?php endif; ?>
                    </div>

                    <!-- Add New Foto Form (Hidden by Default) -->
                    <?php if ($can_edit): ?>
                    <div id="add_agunan_foto_form" style="display:none; background:#f0fdf4; padding:1rem; border-radius:8px; margin-bottom:1rem; border:1px solid #bbf7d0;">
                        <form id="form_tambah_foto" enctype="multipart/form-data">
                            <input type="hidden" name="id_pengajuan" value="<?= htmlspecialchars($id) ?>">
                            <input type="hidden" name="action" value="add_agunan_foto">
                            <div style="margin-bottom:0.75rem;">
                                <label style="display:block; font-size:0.85rem; font-weight:600; margin-bottom:0.25rem;">Pilih Foto (JPG/PNG, Max 5MB)</label>
                                <input type="file" id="input_foto_baru" name="foto_baru" accept="image/jpeg,image/png" style="width:100%;">
                                <small style="color:#6b7280; display:block; margin-top:0.25rem;">Format: JPG, JPEG, PNG | Ukuran max 5 MB</small>
                            </div>
                            <div style="margin-bottom:0.75rem;">
                                <label style="display:block; font-size:0.85rem; font-weight:600; margin-bottom:0.25rem;">Keterangan (Opsional)</label>
                                <input type="text" name="keterangan_baru" placeholder="Contoh: Foto depan rumah, Foto BPKB, dll" style="width:100%; padding:0.5rem;">
                            </div>
                            <button type="submit" style="background:#059669; color:#fff; border:none; padding:0.5rem 1rem; border-radius:6px; font-weight:600; cursor:pointer; font-size:0.85rem;">
                                ✔ Upload Foto
                            </button>
                            <button type="button" onclick="document.getElementById('add_agunan_foto_form').style.display='none'" style="background:#e2e8f0; color:#374151; border:none; padding:0.5rem 1rem; border-radius:6px; font-weight:600; cursor:pointer; font-size:0.85rem; margin-left:0.5rem;">
                                ✕ Batal
                            </button>
                        </form>
                    </div>
                    <?php endif; ?>

                    <!-- Foto Grid -->
                    <?php if (!empty($agunan_foto_all)): ?>
                    <div style="display:grid; grid-template-columns:repeat(auto-fill,minmax(140px,1fr)); gap:1rem;">
                        <?php foreach ($agunan_foto_all as $foto):
                            $resolvedFoto = resolveUploadFileEntry((string) ($foto['nama_file'] ?? ''), (string) ($foto['agunan_desc'] ?? 'Foto Agunan'), __DIR__);
                            $fotoUrl = $resolvedFoto ? $resolvedFoto['url_rel'] : ('assets/uploads/' . ltrim((string) ($foto['nama_file'] ?? ''), '/'));
                            $fotoExists = $resolvedFoto ? !empty($resolvedFoto['exists']) : false;
                        ?>
                        <div id="foto_<?= $foto['id'] ?>" style="position:relative; border-radius:8px; overflow:hidden; background:#f1f5f9; aspect-ratio:1; border:1px solid var(--border);">
                            <?php if ($fotoExists): ?>
                            <img src="<?= htmlspecialchars($fotoUrl) ?>" 
                                 style="width:100%; height:100%; object-fit:cover; cursor:pointer;"
                                 onclick="openLightbox(<?= htmlspecialchars(json_encode($fotoUrl), ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars(json_encode($foto['agunan_desc'] ?? ''), ENT_QUOTES, 'UTF-8') ?>)">
                            <?php else: ?>
                            <div style="width:100%; height:100%; display:flex; flex-direction:column; align-items:center; justify-content:center; padding:0.5rem; text-align:center; background:#FEF2F2; color:#991B1B; font-size:0.75rem;">
                                <span>⚠️</span>
                                <span>File hilang</span>
                            </div>
                            <?php endif; ?>
                            
                            <!-- Overlay dengan tombol hapus -->
                            <div style="position:absolute; top:0; left:0; right:0; bottom:0; background:rgba(0,0,0,0); transition:background 0.2s; display:flex; align-items:center; justify-content:center; gap:0.25rem;" 
                                 class="img-overlay" 
                                 onmouseover="this.style.background='rgba(0,0,0,0.6)'; this.querySelectorAll('button').forEach(b => b.style.display='block')" 
                                 onmouseout="this.style.background='rgba(0,0,0,0)'; this.querySelectorAll('button').forEach(b => b.style.display='none')">
                                <?php if ($fotoExists): ?>
                                <button type="button" onclick="openLightbox(<?= htmlspecialchars(json_encode($fotoUrl), ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars(json_encode($foto['agunan_desc'] ?? ''), ENT_QUOTES, 'UTF-8') ?>)" 
                                        style="background:#2563eb; color:#fff; border:none; padding:0.4rem 0.6rem; border-radius:4px; font-weight:bold; cursor:pointer; font-size:0.7rem; display:none;">
                                    👁 View
                                </button>
                                <?php endif; ?>
                                <?php if ($can_edit): ?>
                                <button type="button" onclick="hapusAgunanFoto(<?= $foto['id'] ?>)" 
                                        style="background:#dc2626; color:#fff; border:none; padding:0.4rem 0.6rem; border-radius:4px; font-weight:bold; cursor:pointer; font-size:0.7rem; display:none;">
                                    🗑 Hapus
                                </button>
                                <?php endif; ?>
                            </div>
                            
                            <!-- Info -->
                            <small style="position:absolute; bottom:0; left:0; right:0; background:rgba(0,0,0,0.7); color:#fff; padding:0.25rem 0.5rem; font-size:0.65rem; text-overflow:ellipsis; overflow:hidden; white-space:nowrap;">
                                <?= date('d M', strtotime($foto['created_at'])) ?>
                            </small>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php else: ?>
                    <div style="text-align:center; padding:2rem; color:#94a3b8;">
                        <p style="margin:0;">📁 Belum ada foto agunan yang diupload</p>
                        <?php if ($can_edit): ?>
                        <small style="color:#6b7280;">Klik "Tambah Foto" untuk upload foto agunan</small>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
            </div>
        </div>

        <div class="detail-doc-section" style="width:100%; max-width:100%; min-width:0; box-sizing:border-box;">
        <?php include __DIR__ . '/includes/dokumen_pengajuan_panel.php'; ?>
        </div>

        <!-- ASSESSMENT KEPATUHAN SECTION -->
        <h3 style="margin-top: 2rem;">Hasil Assessment Kepatuhan</h3>
        <div class="card">
            <?php if ($assessment): ?>
                <div style="margin-bottom: 1.5rem;">
                    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 1rem; margin-bottom: 1.5rem;">
                        <div style="background: #EFF6FF; padding: 1rem; border-radius: 0.5rem; border-left: 4px solid #0369A1;">
                            <p style="color: #0369A1; font-weight: bold; margin: 0; font-size: 0.85rem;">Tanggal Assessment</p>
                            <p style="margin: 0.5rem 0; font-size: 1rem; font-weight: bold;">
                                <?= date('d F Y', strtotime($assessment['tanggal_assessment'])) ?>
                            </p>
                        </div>
                        <div style="background: #FEF3C7; padding: 1rem; border-radius: 0.5rem; border-left: 4px solid #D97706;">
                            <p style="color: #D97706; font-weight: bold; margin: 0; font-size: 0.85rem;">Hasil</p>
                            <p style="margin: 0.5rem 0; font-size: 1rem; font-weight: bold;">
                                <?php 
                                $checklist = json_decode($assessment['checklist_data'], true) ?: [];
                                $comply_count = 0;
                                $not_comply_count = 0;
                                $na_count = 0;
                                
                                foreach ($checklist as $item) {
                                    if ($item['val'] === 'comply') $comply_count++;
                                    elseif ($item['val'] === 'not_comply') $not_comply_count++;
                                    elseif ($item['val'] === 'na') $na_count++;
                                }
                                
                                echo $comply_count . " Comply / " . $not_comply_count . " Not Comply";
                                ?>
                            </p>
                        </div>
                        <div style="background: #E0F2FE; padding: 1rem; border-radius: 0.5rem; border-left: 4px solid #0284C7;">
                            <p style="color: #0284C7; font-weight: bold; margin: 0; font-size: 0.85rem;">Marketing</p>
                            <p style="margin: 0.5rem 0; font-size: 1rem; font-weight: bold;">
                                <?= htmlspecialchars($assessment['marketing'] ?: '-') ?>
                            </p>
                        </div>
                    </div>

                    <!-- Checklist Summary -->
                    <div style="margin-bottom: 1.5rem;">
                        <h4 style="border-bottom: 2px solid #E5E7EB; padding-bottom: 0.5rem; margin-bottom: 1rem;">
                            Ringkasan Compliance Checklist
                        </h4>
                        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 1rem;">
                            <?php 
                            $checklist_items = [
                                'krit_jenis' => 'Kesesuaian jenis debitur',
                                'krit_wni' => 'Kewarganegaraan WNI',
                                'krit_kol' => 'Kolektibilitas debitur',
                                'usaha_pkpb' => 'Usaha bukan PKPB',
                                'dok_form' => 'Formulir permohonan',
                                'dok_ktp' => 'KTP debitur',
                                'leg_nib' => 'NIB/SIUP',
                                'keu_lap' => 'Laporan keuangan',
                                'ag_shm' => 'Sertifikat (SHM/SHGB)',
                                'bmpk' => 'Kesesuaian BMPK',
                                'an_krd' => 'Analisa Kredit',
                                'prod' => 'Produk Kredit'
                            ];
                            
                            foreach ($checklist_items as $key => $label) {
                                if (isset($checklist[$key])) {
                                    $status = $checklist[$key]['val'];
                                    $status_color = $status === 'comply' ? '#10B981' : ($status === 'not_comply' ? '#EF4444' : '#9CA3AF');
                                    $status_text = $status === 'comply' ? 'COMPLY' : ($status === 'not_comply' ? 'NOT COMPLY' : 'N/A');
                                    ?>
                                    <div style="background: #F9FAFB; padding: 0.75rem; border-radius: 0.5rem; border-left: 3px solid <?= $status_color ?>;">
                                        <div style="display: flex; justify-content: space-between; align-items: center;">
                                            <span style="font-weight: 500;"><?= htmlspecialchars($label) ?></span>
                                            <span style="background: <?= $status_color ?>; color: white; padding: 0.25rem 0.5rem; border-radius: 0.25rem; font-size: 0.75rem; font-weight: bold;">
                                                <?= $status_text ?>
                                            </span>
                                        </div>
                                        <?php if (!empty($checklist[$key]['ket'])): ?>
                                            <p style="margin: 0.5rem 0 0 0; color: #6B7280; font-size: 0.85rem;">
                                                <em><?= htmlspecialchars($checklist[$key]['ket']) ?></em>
                                            </p>
                                        <?php endif; ?>
                                    </div>
                                    <?php
                                }
                            }
                            ?>
                        </div>
                    </div>

                    <!-- Fasilitas Existing -->
                    <?php 
                    $fasilitas = json_decode($assessment['fasilitas_existing'], true) ?: [];
                    if (!empty($fasilitas)):
                    ?>
                    <div style="margin-bottom: 1.5rem; background: #F0FDF4; padding: 1rem; border-radius: 0.5rem; border-left: 4px solid #16A34A;">
                        <h4 style="margin-top: 0;">Fasilitas Kredit Existing</h4>
                        <table style="width: 100%; border-collapse: collapse; font-size: 0.9rem;">
                            <thead>
                                <tr style="background: #DCFCE7;">
                                    <th style="padding: 0.5rem; text-align: left; border-bottom: 1px solid #BBF7D0;">No Rek</th>
                                    <th style="padding: 0.5rem; text-align: left; border-bottom: 1px solid #BBF7D0;">Tgl Akad</th>
                                    <th style="padding: 0.5rem; text-align: left; border-bottom: 1px solid #BBF7D0;">J. Tempo</th>
                                    <th style="padding: 0.5rem; text-align: left; border-bottom: 1px solid #BBF7D0;">Kol</th>
                                    <th style="padding: 0.5rem; text-align: right; border-bottom: 1px solid #BBF7D0;">Plafond</th>
                                    <th style="padding: 0.5rem; text-align: right; border-bottom: 1px solid #BBF7D0;">Saldo</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($fasilitas as $fas): ?>
                                <tr style="border-bottom: 1px solid #DBEAFE;">
                                    <td style="padding: 0.5rem;"><?= htmlspecialchars($fas['rek']) ?></td>
                                    <td style="padding: 0.5rem;"><?= htmlspecialchars($fas['tgl']) ?></td>
                                    <td style="padding: 0.5rem;"><?= htmlspecialchars($fas['jt']) ?></td>
                                    <td style="padding: 0.5rem;"><?= htmlspecialchars($fas['kol']) ?></td>
                                    <td style="padding: 0.5rem; text-align: right;"><?= formatRupiah($fas['plafond']) ?></td>
                                    <td style="padding: 0.5rem; text-align: right;"><?= formatRupiah($fas['saldo']) ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>

                    <!-- Kesimpulan & Rekomendasi -->
                    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 1.5rem;">
                        <?php if (!empty($assessment['kesimpulan'])): ?>
                        <div style="background: #EDE9FE; padding: 1rem; border-radius: 0.5rem; border-left: 4px solid #7C3AED;">
                            <h5 style="margin-top: 0; color: #7C3AED;">Kesimpulan</h5>
                            <p style="margin: 0; color: #333; line-height: 1.6;">
                                <?= nl2br(htmlspecialchars($assessment['kesimpulan'])) ?>
                            </p>
                        </div>
                        <?php endif; ?>

                        <?php if (!empty($assessment['rekomendasi'])): ?>
                        <div style="background: #FEF3C7; padding: 1rem; border-radius: 0.5rem; border-left: 4px solid #D97706;">
                            <h5 style="margin-top: 0; color: #D97706;">Rekomendasi</h5>
                            <p style="margin: 0; color: #333; line-height: 1.6;">
                                <?= nl2br(htmlspecialchars($assessment['rekomendasi'])) ?>
                            </p>
                        </div>
                        <?php endif; ?>
                    </div>

                    <div style="margin-top: 1rem; padding: 0.75rem; background: #F3F4F6; border-radius: 0.5rem; font-size: 0.85rem; color: #6B7280;">
                        <p style="margin: 0;">
                            <strong>Created:</strong> <?= date('d F Y H:i', strtotime($assessment['created_at'])) ?>
                            <?php if ($assessment['updated_at'] && $assessment['updated_at'] !== $assessment['created_at']): ?>
                                | <strong>Updated:</strong> <?= date('d F Y H:i', strtotime($assessment['updated_at'])) ?>
                            <?php endif; ?>
                        </p>
                    </div>
                </div>
            <?php else: ?>
                <div style="padding: 2rem; text-align: center; color: #9CA3AF;">
                    <p style="margin: 0; font-size: 1rem;">
                        ℹ️ Assesmen kepatuhan belum dilakukan
                    </p>
                    <p style="margin: 0.5rem 0 0 0; font-size: 0.9rem;">
                        Hubungi departemen kepatuhan untuk melakukan assessment
                    </p>
                </div>
            <?php endif; ?>
        </div>

        <?php
        $canAtasanDecide = (
            ($_SESSION['role'] ?? '') !== 'analis'
            && (($_SESSION['role'] ?? '') === ($data['posisi_saat_ini'] ?? '') || ($_SESSION['role'] ?? '') === 'Superadmin')
            && in_array($data['status_pengajuan'] ?? '', pengajuanStatusesActivePipeline(), true)
        );
        if ($canAtasanDecide):
            $bagianRevisiOptions = [
                'RINGKASAN', 'AGUNAN', 'AGUNAN KENDARAAN', '6 C', 'SCORE',
                'CASH FLOW', 'Dokumen identitas', 'Foto agunan', 'Foto survei', 'Dokumen pendukung lainnya',
            ];
        ?>
        <h3 style="margin-top: 2rem;">Keputusan Pemeriksaan Atasan (<?= htmlspecialchars(getRoleDisplay((string) ($_SESSION['role'] ?? ''))) ?>)</h3>
        <div class="card" style="border:2px solid #1e293b; padding:1.25rem;">
            <div style="font-size:0.84rem; color:#475569; margin-bottom:0.85rem;">
                Nomor Pengajuan: <strong><?= htmlspecialchars($nomorPengajuanDetail) ?></strong>
                <?php if ($latestMasterDetail): ?>
                    • Versi MASTER Excel Diperiksa: <strong><?= htmlspecialchars($latestMasterDetail['original_filename']) ?> (v<?= (int) $latestMasterDetail['version_number'] ?>)</strong>
                <?php endif; ?>
            </div>
            <form method="POST" action="detail_action.php" id="formAtasanDecision" onsubmit="return validateAtasanDecision();">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCsrfToken(), ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="atasan_decision">
                <input type="hidden" name="id_pengajuan" value="<?= (int) $data['id_pengajuan'] ?>">

                <div style="display:flex; flex-wrap:wrap; gap:0.75rem; margin-bottom:1rem;">
                    <label style="display:inline-flex; align-items:center; gap:0.4rem; padding:0.5rem 0.9rem; border:1px solid #16a34a; border-radius:8px; background:#f0fdf4; cursor:pointer; font-weight:700; color:#166534;">
                        <input type="radio" name="keputusan" value="setuju" checked onchange="toggleAtasanBagian(this.value)"> A. Setujui &amp; Teruskan
                    </label>
                    <label style="display:inline-flex; align-items:center; gap:0.4rem; padding:0.5rem 0.9rem; border:1px solid #d97706; border-radius:8px; background:#fffbeb; cursor:pointer; font-weight:700; color:#92400e;">
                        <input type="radio" name="keputusan" value="revisi" onchange="toggleAtasanBagian(this.value)"> B. Minta Revisi
                    </label>
                    <label style="display:inline-flex; align-items:center; gap:0.4rem; padding:0.5rem 0.9rem; border:1px solid #dc2626; border-radius:8px; background:#fef2f2; cursor:pointer; font-weight:700; color:#991b1b;">
                        <input type="radio" name="keputusan" value="tolak" onchange="toggleAtasanBagian(this.value)"> C. Tolak Pengajuan
                    </label>
                </div>

                <div id="atasanRevisiBagianBox" style="display:none; background:#fffbeb; border:1px solid #fde68a; border-radius:8px; padding:0.9rem; margin-bottom:0.9rem;">
                    <strong style="display:block; font-size:0.84rem; margin-bottom:0.5rem; color:#92400e;">Pilih Bagian yang Harus Diperbaiki:</strong>
                    <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(200px, 1fr)); gap:0.4rem; font-size:0.82rem;">
                        <?php foreach ($bagianRevisiOptions as $optBg): ?>
                            <label style="display:inline-flex; align-items:center; gap:0.4rem; cursor:pointer;">
                                <input type="checkbox" name="revisi_bagian[]" value="<?= htmlspecialchars($optBg) ?>"> <?= htmlspecialchars($optBg) ?>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div style="margin-bottom:0.9rem;">
                    <label for="atasan_catatan" style="display:block; font-weight:600; font-size:0.84rem; margin-bottom:0.3rem;">
                        Catatan / Alasan Keputusan <span id="atasanCatatanReq" style="color:#dc2626; display:none;">(Wajib diisi)</span>
                    </label>
                    <textarea id="atasan_catatan" name="catatan" rows="3" style="width:100%; padding:0.55rem; border:1px solid #cbd5e1; border-radius:8px;" placeholder="Tuliskan catatan pemeriksaan, arahan revisi, atau alasan penolakan..."></textarea>
                </div>

                <button type="submit" class="btn btn-primary">✔ Simpan Keputusan Pemeriksaan</button>
            </form>
        </div>
        <script>
            function toggleAtasanBagian(val) {
                document.getElementById('atasanRevisiBagianBox').style.display = (val === 'revisi') ? 'block' : 'none';
                document.getElementById('atasanCatatanReq').style.display = (val === 'revisi' || val === 'tolak') ? 'inline' : 'none';
            }
            function validateAtasanDecision() {
                const checked = document.querySelector('#formAtasanDecision input[name="keputusan"]:checked')?.value || 'setuju';
                const note = (document.getElementById('atasan_catatan').value || '').trim();
                if ((checked === 'revisi' || checked === 'tolak') && note === '') {
                    alert('Catatan / alasan wajib diisi untuk keputusan Revisi atau Tolak.');
                    return false;
                }
                if (checked === 'revisi') {
                    const boxes = document.querySelectorAll('#atasanRevisiBagianBox input[type="checkbox"]:checked');
                    if (boxes.length === 0) {
                        alert('Pilih minimal satu bagian yang harus diperbaiki.');
                        return false;
                    }
                }
                return confirm('Simpan keputusan "' + checked.toUpperCase() + '" untuk pengajuan <?= htmlspecialchars($nomorPengajuanDetail, ENT_QUOTES) ?>?');
            }
        </script>
        <?php endif; ?>

        <h3 style="margin-top: 2rem;">Riwayat Approval & Timeline</h3>
        <div class="card">
            <div class="timeline">
                <!-- Input Log -->
                <div class="timeline-item">
                    <div class="timeline-title">Pengajuan Dibuat</div>
                    <div class="timeline-date"><?= date('d F Y H:i', strtotime($data['tanggal_pengajuan'])) ?></div>
                    <span class="timeline-actor">
                        <?= htmlspecialchars($data['nama_input']) ?>
                        <span class="actor-role">Analis</span>
                    </span>
                </div>

                <?php foreach ($timeline as $t): ?>
                    <div class="timeline-item <?= $t['is_auto_skip'] ? 'skipped' : '' ?>">
                        <?php if ($t['is_auto_skip']): ?>
                            <div class="timeline-title" style="color: var(--danger);">Eskalasi Otomatis (Skip Level)</div>
                            <div class="timeline-date">Posisi: <?= strtoupper(str_replace('_', ' ', $t['level_approval'])) ?></div>
                            <?php if (!empty($t['catatan'])): ?>
                                <div class="timeline-note">
                                    <?= htmlspecialchars($t['catatan']) ?>
                                    <?php if (!empty($t['revisi_bagian'])): ?>
                                        <br><small style="color:#b45309;"><strong>Bagian Revisi:</strong> <?= htmlspecialchars($t['revisi_bagian']) ?></small>
                                    <?php endif; ?>
                                    <?php if (!empty($t['master_version'])): ?>
                                        <br><small style="color:#475569;"><strong>MASTER Excel:</strong> v<?= (int) $t['master_version'] ?></small>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                        <?php else: ?>
                            <div class="timeline-title">Keputusan: <?= strtoupper($t['keputusan']) ?></div>
                            <div class="timeline-date"><?= date('d F Y H:i', strtotime($t['tanggal_approval'])) ?></div>
                            <span class="timeline-actor">
                                <?= htmlspecialchars($t['nama_approver']) ?>
                                <span class="actor-role"><?= strtoupper($t['role_approver']) ?></span>
                            </span>
                            <?php if (!empty($t['catatan'])): ?>
                                <div class="timeline-note">
                                    <?= htmlspecialchars($t['catatan']) ?>
                                    <?php if (!empty($t['revisi_bagian'])): ?>
                                        <br><small style="color:#b45309;"><strong>Bagian Revisi:</strong> <?= htmlspecialchars($t['revisi_bagian']) ?></small>
                                    <?php endif; ?>
                                    <?php if (!empty($t['master_version'])): ?>
                                        <br><small style="color:#475569;"><strong>MASTER Excel:</strong> v<?= (int) $t['master_version'] ?></small>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>

                <?php
                $timeline_proses = in_array($data['status_pengajuan'] ?? '', ['proses', 'diajukan', 'kasubag', 'kabag', 'kadiv', 'direksi'], true);
                ?>
                <?php if ($timeline_proses): ?>
                    <div class="timeline-item timeline-pending">
                        <div class="timeline-title" style="color: var(--secondary);">Sedang Diproses...</div>
                        <span class="timeline-actor">
                            Posisi Saat Ini:
                            <span class="actor-role"><?= strtoupper(str_replace('_', ' ', $data['posisi_saat_ini'])) ?></span>
                        </span>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <?php
        $statusHistoryRows = [];
        try {
            $stmtSH = $pdo->prepare("
                SELECT h.*, u.nama AS actor_name
                FROM pengajuan_status_history h
                LEFT JOIN users u ON h.id_user = u.id_user
                WHERE h.id_pengajuan = ?
                ORDER BY h.created_at ASC, h.id_history ASC
            ");
            $stmtSH->execute([(int) $data['id_pengajuan']]);
            $statusHistoryRows = $stmtSH->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {}
        if (!empty($statusHistoryRows)):
        ?>
        <h3 style="margin-top: 1.5rem;">Riwayat Perubahan Status (Append-Only)</h3>
        <div class="card">
            <div class="table-responsive">
                <table class="table-stack">
                    <thead>
                        <tr>
                            <th>Tanggal</th>
                            <th>Pengguna</th>
                            <th>Aktivitas</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($statusHistoryRows as $sh): ?>
                        <tr>
                            <td><?= date('d-m-Y H:i', strtotime($sh['created_at'])) ?></td>
                            <td><?= htmlspecialchars($sh['actor_name'] ?? '-') ?> <small class="text-muted">(<?= htmlspecialchars(getRoleDisplay((string) $sh['user_role'])) ?>)</small></td>
                            <td>
                                <?= htmlspecialchars($sh['aktivitas']) ?>
                                <?php if (!empty($sh['catatan'])): ?>
                                    <br><small class="text-muted"><?= htmlspecialchars($sh['catatan']) ?></small>
                                <?php endif; ?>
                            </td>
                            <td><span class="badge badge-process"><?= htmlspecialchars($sh['status_label']) ?></span></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php endif; ?>
    </div>

    <!-- Lightbox Modal -->
    <div id="lightboxModal" style="display:none; position:fixed; top:0; left:0; right:0; bottom:0; background:rgba(0,0,0,0.9); z-index:9999; align-items:center; justify-content:center; padding:2rem;">
        <div style="position:relative; max-width:90vw; max-height:90vh;">
            <button onclick="closeLightbox()" style="position:absolute; top:-2rem; right:0; background:none; border:none; color:#fff; font-size:2rem; cursor:pointer;">✕</button>
            <img id="lightboxImage" src="" style="max-width:100%; max-height:90vh; object-fit:contain;">
            <p id="lightboxCaption" style="color:#fff; text-align:center; margin-top:1rem; font-size:0.9rem;"></p>
        </div>
    </div>

    <script>
        function openLightbox(src, caption) {
            document.getElementById('lightboxImage').src = src;
            document.getElementById('lightboxCaption').textContent = caption || '';
            document.getElementById('lightboxModal').style.display = 'flex';
        }

        function closeLightbox() {
            document.getElementById('lightboxModal').style.display = 'none';
        }

        // Close lightbox when clicking outside image
        document.getElementById('lightboxModal').addEventListener('click', function(e) {
            if (e.target === this) {
                closeLightbox();
            }
        });

        // Close lightbox on Escape key
        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') {
                closeLightbox();
            }
        });

        function hapusAgunanFoto(id) {
            if (!confirm('Yakin ingin menghapus foto ini?')) {
                return;
            }

            let formData = new FormData();
            formData.append('id_pengajuan', <?= intval($id) ?>);
            formData.append('action', 'delete_agunan_foto');
            formData.append('foto_id', id);

            fetch('save_section.php', {
                method: 'POST',
                body: formData
            })
                .then(r => r.json())
                .then(data => {
                    if (data.success) {
                        document.getElementById('foto_' + id).remove();
                        alert('Foto berhasil dihapus');
                        location.reload();
                    } else {
                        alert('Gagal menghapus foto: ' + (data.message || 'Unknown error'));
                    }
                })
                .catch(err => {
                    alert('Error: ' + err.message);
                });
        }

        // Handle add new foto form
        document.getElementById('form_tambah_foto')?.addEventListener('submit', function(e) {
            e.preventDefault();

            let formData = new FormData(this);
            let file = document.getElementById('input_foto_baru').files[0];

            if (!file) {
                alert('Pilih file foto terlebih dahulu');
                return;
            }

            // Validate file size
            if (file.size > 5 * 1024 * 1024) {
                alert('Ukuran file terlalu besar (max 5 MB)');
                return;
            }

            // Validate file type
            if (!['image/jpeg', 'image/png'].includes(file.type)) {
                alert('Format file harus JPG atau PNG');
                return;
            }

            fetch('save_section.php', {
                method: 'POST',
                body: formData
            })
                .then(r => r.json())
                .then(data => {
                    if (data.success) {
                        alert('Foto berhasil diupload');
                        location.reload();
                    } else {
                        alert('Gagal upload foto: ' + (data.message || 'Unknown error'));
                    }
                })
                .catch(err => {
                    alert('Error: ' + err.message);
                });
        });

        function showRpcOverrideMsg(text, ok) {
            var el = document.getElementById('rpc-override-msg');
            if (!el) return;
            el.style.display = 'block';
            el.style.background = ok ? '#dcfce7' : '#fee2e2';
            el.style.color = ok ? '#166534' : '#991b1b';
            el.textContent = text;
        }

        function postRpcOverride(formData) {
            return fetch('<?= BASE_URL ?>/api/repayment_override.php', {
                method: 'POST',
                body: formData
            }).then(function (r) { return r.json(); });
        }

        document.getElementById('btn-apply-rpc-override')?.addEventListener('click', function () {
            var nilai = (document.getElementById('rpc_override_nilai')?.value || '').replace(/\D/g, '');
            var alasan = (document.getElementById('rpc_override_alasan')?.value || '').trim();
            if (!nilai || parseInt(nilai, 10) <= 0) {
                showRpcOverrideMsg('Nilai override tidak valid.', false);
                return;
            }
            if (alasan.length < 10) {
                showRpcOverrideMsg('Alasan override wajib diisi minimal 10 karakter.', false);
                return;
            }
            if (!confirm('Terapkan override repayment untuk pengajuan ini?')) return;

            var fd = new FormData();
            fd.append('csrf_token', window.__CSRF_TOKEN__ || '');
            fd.append('id_pengajuan', '<?= (int) $id ?>');
            fd.append('override_action', 'apply');
            fd.append('nilai_override', nilai);
            fd.append('alasan_override', alasan);

            postRpcOverride(fd).then(function (data) {
                if (data.success) {
                    location.reload();
                } else {
                    showRpcOverrideMsg(data.message || 'Gagal menerapkan override.', false);
                }
            }).catch(function (err) {
                showRpcOverrideMsg('Error: ' + err.message, false);
            });
        });

        document.getElementById('btn-revoke-rpc-override')?.addEventListener('click', function () {
            if (!confirm('Cabut override repayment dan kembalikan ke nilai hasil perhitungan sistem?')) return;
            var fd = new FormData();
            fd.append('csrf_token', window.__CSRF_TOKEN__ || '');
            fd.append('id_pengajuan', '<?= (int) $id ?>');
            fd.append('override_action', 'revoke');

            postRpcOverride(fd).then(function (data) {
                if (data.success) {
                    location.reload();
                } else {
                    showRpcOverrideMsg(data.message || 'Gagal mencabut override.', false);
                }
            }).catch(function (err) {
                showRpcOverrideMsg('Error: ' + err.message, false);
            });
        });
    </script>
</body>

</html>