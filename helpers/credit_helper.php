<?php
/**
 * ============================================================
 * CREDIT ANALYSIS HELPER FUNCTIONS
 * ============================================================
 * Banking-grade helper functions untuk validasi, scoring, dan
 * perhitungan kapasitas repayment. Semua operasi menggunakan
 * PDO prepared statements dan server-side validation.
 * 
 * Version: 1.0 (Banking Standard)
 * Last Updated: May 2, 2026
 * ============================================================
 */

// Prevent direct access
if (isset($_SERVER['SCRIPT_FILENAME']) && @realpath((string) $_SERVER['SCRIPT_FILENAME']) === @realpath(__FILE__)) {
    http_response_code(403);
    exit;
}

/**
 * Validate kriteria score (1-5 scale)
 * 1 = Sangat Baik (best)
 * 5 = Sangat Kurang (worst)
 * 
 * @param mixed $kriteria The score value to validate
 * @return true|string Returns true if valid, error message if invalid
 */
function validate_kriteria($kriteria) {
    if ($kriteria === null || $kriteria === '') {
        return "Kriteria wajib diisi";
    }

    if (!is_numeric($kriteria)) {
        return "Kriteria harus berupa angka";
    }

    $nilai = (int)$kriteria;
    if ($nilai < 1 || $nilai > 5) {
        return "Kriteria harus 1 sampai 5 (1=Tidak Baik, 2=Kurang Baik, 3=Cukup Baik, 4=Baik, 5=Sangat Baik)";
    }

    return true;
}

/**
 * Get grade and description for a score (1-5)
 * 
 * @param int $skor The score (1-5)
 * @return array|null Array with 'grade' and 'keterangan', or null if invalid
 */
function get_grade($skor) {
    $gradeMap = [
        1 => ['grade' => 'E', 'keterangan' => 'Tidak Baik'],
        2 => ['grade' => 'D', 'keterangan' => 'Kurang Baik'],
        3 => ['grade' => 'C', 'keterangan' => 'Cukup Baik'],
        4 => ['grade' => 'B', 'keterangan' => 'Baik'],
        5 => ['grade' => 'A', 'keterangan' => 'Sangat Baik']
    ];

    $skor = (int)$skor;
    return $gradeMap[$skor] ?? null;
}

/**
 * Calculate 6C analysis (Character, Capacity, Capital, Collateral, Condition, Constraint)
 * 
 * Returns detailed scoring with:
 * - Individual scores (1-5) per criteria
 * - Grades (A-E) for each
 * - Average score
 * - Overall classification
 * 
 * @param array $data Array with keys: character, capacity, capital, collateral, condition, constraint
 * @return array Result with 'detail', 'total', 'rata', or 'error' key
 */
function hitung_6c($data) {
    $total = 0;
    $detail = [];
    $requiredKeys = ['character', 'capacity', 'capital', 'collateral', 'condition', 'constraint'];

    // Validate all keys exist and are valid
    foreach ($requiredKeys as $key) {
        $val = $data[$key] ?? null;
        
        $valid = validate_kriteria($val);
        if ($valid !== true) {
            return ['error' => "Komponen $key: $valid"];
        }

        $skor = (int)$val;
        $grade = get_grade($skor);

        $detail[$key] = [
            'skor' => $skor,
            'grade' => $grade['grade'],
            'keterangan' => $grade['keterangan']
        ];

        $total += $skor;
    }

    $rata = $total / count($requiredKeys);

    return [
        'detail' => $detail,
        'total' => $total,
        'rata' => round($rata, 2),
        'klasifikasi' => klasifikasi_6c($rata)
    ];
}

/**
 * Classify overall 6C score (average)
 * 
 * RULES (semakin tinggi semakin baik):
 * - < 1.5   = Tidak Baik (average skor mendekati 1)
 * - < 2.5   = Kurang Baik (average skor mendekati 2)
 * - < 3.5   = Cukup Baik (average skor mendekati 3)
 * - < 4.5   = Baik (average skor mendekati 4)
 * - >= 4.5  = Sangat Baik (average skor mendekati 5)
 * 
 * @param float $rata Average score
 * @return string Classification
 */
function klasifikasi_6c($rata) {
    $rata = (float)$rata;
    
    if ($rata < 1.5) {
        return "Tidak Baik";
    } elseif ($rata < 2.5) {
        return "Kurang Baik";
    } elseif ($rata < 3.5) {
        return "Cukup Baik";
    } elseif ($rata < 4.5) {
        return "Baik";
    } else {
        return "Sangat Baik";
    }
}


function hitung_repayment($gaji, $pengeluaran, $angsuran = 0) {
    $gaji = (float)($gaji ?? 0);
    $pengeluaran = (float)($pengeluaran ?? 0);
    $angsuran = (float)($angsuran ?? 0);

    // Safety check: repayment shouldn't be negative (would indicate overspending)
    $repayment = $gaji - ($pengeluaran + $angsuran);
    
    return $repayment;
}

/**
 * Classify repayment capacity quality
 * 
 * RULES:
 * - >= 95% of income = Sangat Layak (excellent capacity)
 * - >= 95% of income = Layak (good capacity)
 * - >= 50% of income = Cukup (moderate capacity)
 * - <  50% of income = Tidak Layak (poor capacity)
 * 
 * @param float $nilai Repayment value (in percentage or amount)
 * @param float|null $gaji Optional: income for percentage-based calculation
 * @return string Classification
 */
function klasifikasi_repayment($nilai, $gaji = null) {
    $nilai = (float)$nilai;
    
    // If income is provided, calculate percentage
    if ($gaji !== null) {
        $gaji = (float)$gaji;
        if ($gaji <= 0) {
            return "Tidak Layak";
        }
        $persen = ($nilai / $gaji) * 100;
    } else {
        // Treat nilai as percentage already
        $persen = $nilai;
    }

    if ($persen >= 95) {
        return "Sangat Layak";
    } elseif ($persen >= 75) {
        return "Layak";
    } elseif ($persen >= 50) {
        return "Cukup";
    } else {
        return "Tidak Layak";
    }
}

/**
 * Label jenis kredit untuk master parameter repayment.
 *
 * @return array<string, string>
 */
function getJenisKreditRepaymentOptions() {
    return [
        'default' => 'Default (Semua Jenis)',
        'umum' => 'Umum / Wiraswasta',
        'pppk' => 'PPPK',
        'perangkat_desa' => 'Perangkat Desa',
        'perangkat' => 'Perangkat (alias untuk Perangkat Desa)',
        'kpr' => 'KPR',
        'kretamas' => 'Kredit Emas (Emas)',
        'emas' => 'Emas (alias untuk Kredit Emas)',
        'cashcolateral' => 'Cash Collateral (Cashcol)',
        'cashcol' => 'Cashcol (alias untuk Cash Collateral)',
    ];
}

/**
 * Normalize user-provided jenis kredit keys to canonical internal keys.
 * Accepts common aliases (perangkat, emas, cashcol) and returns
 * the canonical key used in master_parameter_repayment.
 *
 * @param string|null $jenis
 * @return string canonical jenis key
 */
function normalizeRepaymentJenisKey($jenis) {
    $j = trim((string) ($jenis ?? ''));
    $j = strtolower($j);
    if ($j === '') return 'umum';

    $map = [
        'perangkat' => 'perangkat_desa',
        'perangkat_desa' => 'perangkat_desa',
        'desa' => 'perangkat_desa',
        'kretamas' => 'kretamas',
        'emas' => 'kretamas',
        'cashcol' => 'cashcolateral',
        'cashcolateral' => 'cashcolateral',
        'pppk' => 'pppk',
        'umum' => 'umum',
        'default' => 'default',
    ];

    return $map[$j] ?? $j;
}

/**
 * Label dasar perhitungan repayment.
 *
 * @return array<string, string>
 */
function getDasarPerhitunganRepaymentOptions() {
    return [
        'net_cashflow' => 'Cashflow (Net Cashflow)',
        'gaji_bersih' => 'Gaji Bersih',
        'gaji_bersih_pendapatan' => 'Gaji Bersih / Pendapatan',
        'laba_bersih' => 'Laba Bersih',
    ];
}

/**
 * Kebijakan default repayment capacity (STEP 4).
 *
 * @return array<int, array{jenis:string,dasar:string,persen:float,ket:string}>
 */
function getRepaymentPolicyDefaults() {
    return [
        ['jenis' => 'umum', 'dasar' => 'net_cashflow', 'persen' => 75.00, 'ket' => 'Kebijakan default: Umum/Wiraswasta — Cashflow 75%.'],
        ['jenis' => 'perangkat_desa', 'dasar' => 'gaji_bersih', 'persen' => 75.00, 'ket' => 'Kebijakan default: Perangkat Desa — Gaji Bersih 75%.'],
        ['jenis' => 'pppk', 'dasar' => 'gaji_bersih', 'persen' => 95.00, 'ket' => 'Kebijakan default: PPPK — Gaji Bersih 95%.'],
        ['jenis' => 'kretamas', 'dasar' => 'gaji_bersih_pendapatan', 'persen' => 95.00, 'ket' => 'Kebijakan default: Kredit Emas — Gaji Bersih/Pendapatan 95%.'],
        ['jenis' => 'cashcolateral', 'dasar' => 'gaji_bersih_pendapatan', 'persen' => 95.00, 'ket' => 'Kebijakan default: Cash Collateral — Gaji Bersih/Pendapatan 95%.'],
    ];
}

/**
 * Fallback konfigurasi dari kebijakan default (bukan hardcode di formula).
 *
 * @param string|null $jenisKredit
 * @return array{persen_maks_angsuran:float,dasar_perhitungan:string}
 */
function getRepaymentPolicyFallbackConfig($jenisKredit = null) {
    $jenis = normalizeRepaymentJenisKey($jenisKredit ?? 'umum');
    foreach (getRepaymentPolicyDefaults() as $policy) {
        if ($policy['jenis'] === $jenis) {
            return [
                'persen_maks_angsuran' => (float) $policy['persen'],
                'dasar_perhitungan' => (string) $policy['dasar'],
            ];
        }
    }
    foreach (getRepaymentPolicyDefaults() as $policy) {
        if ($policy['jenis'] === 'umum') {
            return [
                'persen_maks_angsuran' => (float) $policy['persen'],
                'dasar_perhitungan' => (string) $policy['dasar'],
            ];
        }
    }
    return ['persen_maks_angsuran' => 75.0, 'dasar_perhitungan' => 'net_cashflow'];
}

/**
 * Status pengajuan yang masih boleh mengubah parameter repayment (belum final).
 */
function getRepaymentAnalisaEditableStatuses() {
    return ['draft', 'revisi', 'ditolak', 'diajukan_ulang', 'revisi_diajukan'];
}

/**
 * Normalisasi tanggal acuan parameter (Y-m-d).
 */
function normalizeRepaymentAsOfDate($date = null) {
    if ($date === null || $date === '') {
        return date('Y-m-d');
    }
    if ($date instanceof DateTimeInterface) {
        return $date->format('Y-m-d');
    }
    $str = trim((string) $date);
    if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $str, $m)) {
        return $m[1];
    }
    $ts = strtotime($str);
    return $ts ? date('Y-m-d', $ts) : date('Y-m-d');
}

/**
 * Metadata pengajuan untuk pemilihan parameter repayment.
 *
 * @return array{id_parameter_repayment:?int,tanggal_analisa:?string,tanggal_pengajuan:?string,status_pengajuan:string}|null
 */
function getPengajuanRepaymentMeta(PDO $pdo, $idPengajuan) {
    static $cache = [];
    $id = (int) $idPengajuan;
    if ($id <= 0) {
        return null;
    }
    if (isset($cache[$id])) {
        return $cache[$id];
    }
    try {
        $stmt = $pdo->prepare("
            SELECT id_parameter_repayment, tanggal_analisa, tanggal_pengajuan, status_pengajuan
            FROM pengajuan_kredit
            WHERE id_pengajuan = ?
            LIMIT 1
        ");
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        $cache[$id] = $row;
        return $row;
    } catch (Throwable $e) {
        error_log('getPengajuanRepaymentMeta: ' . $e->getMessage());
        return null;
    }
}

/**
 * Tanggal analisa pengajuan — acuan pemilihan parameter repayment.
 */
function resolveRepaymentTanggalAnalisa(PDO $pdo, $idPengajuan = null) {
    $id = (int) $idPengajuan;
    if ($id > 0) {
        $meta = getPengajuanRepaymentMeta($pdo, $id);
        if ($meta) {
            if (!empty($meta['tanggal_analisa'])) {
                return normalizeRepaymentAsOfDate($meta['tanggal_analisa']);
            }
            if (!empty($meta['tanggal_pengajuan'])) {
                return normalizeRepaymentAsOfDate($meta['tanggal_pengajuan']);
            }
        }
    }
    return normalizeRepaymentAsOfDate(null);
}

/**
 * Pengajuan final memakai parameter yang sudah dikunci (tidak ikut kebijakan baru).
 * UPDATE: Semua pengajuan yang sudah tersimpan (memiliki $meta) tidak akan
 * diperhitungkan ulang menggunakan parameter terbaru demi sinkronisasi data historis.
 */
function isPengajuanRepaymentParameterLocked(array $meta) {
    return true;
}

/**
 * Konfigurasi parameter repayment dari ID tertentu.
 */
function getRepaymentParameterConfigById(PDO $pdo, $idParameter, $jenisFallback = null) {
    $id = (int) $idParameter;
    if ($id <= 0) {
        return null;
    }
    try {
        $stmt = $pdo->prepare("
            SELECT id_parameter, persen_maks_angsuran, dasar_perhitungan, tgl_berlaku_mulai
            FROM master_parameter_repayment
            WHERE id_parameter = ?
            LIMIT 1
        ");
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $persen = (float) $row['persen_maks_angsuran'];
        if ($persen <= 0 || $persen > 100) {
            $fallback = getRepaymentPolicyFallbackConfig($jenisFallback);
            $persen = (float) $fallback['persen_maks_angsuran'];
        }
        return [
            'id_parameter' => $id,
            'persen_maks_angsuran' => $persen,
            'dasar_perhitungan' => (string) $row['dasar_perhitungan'],
            'tgl_efektif' => (string) ($row['tgl_berlaku_mulai'] ?? ''),
            'as_of_date' => null,
            'locked' => true,
        ];
    } catch (Throwable $e) {
        error_log('getRepaymentParameterConfigById: ' . $e->getMessage());
        return null;
    }
}

/**
 * Label tampilan dasar perhitungan.
 */
function getRepaymentDasarLabel($dasarPerhitungan) {
    $opts = getDasarPerhitunganRepaymentOptions();
    return $opts[$dasarPerhitungan] ?? (string) $dasarPerhitungan;
}

/**
 * Muat konfigurasi master parameter untuk form analis (PHP + JS).
 *
 * @param PDO $pdo
 * @param string|null $jenisPekerjaan
 * @param int|null $idPengajuan
 * @return array{RPC_CONFIG:array,RPC_PERSEN_MAKS:float,RPC_DASAR:string,RPC_DASAR_LABEL:string,RPC_AS_OF_DATE:string}
 */
function bootstrapRepaymentFormConfig(PDO $pdo, $jenisPekerjaan = null, $idPengajuan = null) {
    $options = [];
    $id = (int) ($idPengajuan ?? 0);
    if ($id > 0) {
        $options['idPengajuan'] = $id;
    }
    $config = getRepaymentParameterConfig($pdo, $jenisPekerjaan, $options);
    return [
        'RPC_CONFIG' => $config,
        'RPC_PERSEN_MAKS' => (float) $config['persen_maks_angsuran'],
        'RPC_DASAR' => (string) $config['dasar_perhitungan'],
        'RPC_DASAR_LABEL' => getRepaymentDasarLabel($config['dasar_perhitungan']),
        'RPC_AS_OF_DATE' => (string) ($config['as_of_date'] ?? normalizeRepaymentAsOfDate(null)),
    ];
}

/**
 * Ambil konfigurasi parameter repayment aktif per jenis kredit pada tanggal tertentu.
 * Hanya parameter disetujui + aktif. Untuk pengajuan existing memakai tanggal analisa.
 *
 * @param PDO $pdo
 * @param string|null $jenisKredit
 * @param array{idPengajuan?:int,asOfDate?:string|null} $options
 * @return array{persen_maks_angsuran:float,dasar_perhitungan:string,id_parameter:?int,tgl_efektif:?string,as_of_date:string,locked?:bool}
 */
function getRepaymentParameterConfig(PDO $pdo, $jenisKredit = null, array $options = []) {
    static $cache = [];
    $jenis = normalizeRepaymentJenisKey($jenisKredit ?? 'umum');

    $idPengajuan = (int) ($options['idPengajuan'] ?? 0);
    $asOfDate = isset($options['asOfDate']) && $options['asOfDate'] !== ''
        ? normalizeRepaymentAsOfDate($options['asOfDate'])
        : null;

    if ($idPengajuan > 0 && $asOfDate === null) {
        $meta = getPengajuanRepaymentMeta($pdo, $idPengajuan);
        if ($meta && !empty($meta['id_parameter_repayment']) && isPengajuanRepaymentParameterLocked($meta)) {
            $locked = getRepaymentParameterConfigById($pdo, (int) $meta['id_parameter_repayment'], $jenis);
            if ($locked) {
                $locked['as_of_date'] = resolveRepaymentTanggalAnalisa($pdo, $idPengajuan);
                return $locked;
            }
        }
        $asOfDate = resolveRepaymentTanggalAnalisa($pdo, $idPengajuan);
    }
    if ($asOfDate === null) {
        $asOfDate = normalizeRepaymentAsOfDate(null);
    }

    $cacheKey = $jenis . '|' . $asOfDate . '|' . $idPengajuan;
    if (isset($cache[$cacheKey])) {
        return $cache[$cacheKey];
    }

    $fallback = getRepaymentPolicyFallbackConfig($jenis);
    $fallback['id_parameter'] = null;
    $fallback['tgl_efektif'] = null;
    $fallback['as_of_date'] = $asOfDate;

    try {
        $tableExists = $pdo->query("SHOW TABLES LIKE 'master_parameter_repayment'")->rowCount() > 0;
        if (!$tableExists) {
            $cache[$cacheKey] = $fallback;
            return $fallback;
        }

        $fetch = function (string $targetJenis) use ($pdo, $asOfDate) {
            $stmt = $pdo->prepare("
                SELECT id_parameter, persen_maks_angsuran, dasar_perhitungan, tgl_berlaku_mulai
                FROM master_parameter_repayment
                WHERE status = 'aktif'
                  AND status_approval = 'disetujui'
                  AND jenis_kredit = ?
                  AND tgl_berlaku_mulai <= ?
                  AND (tgl_berlaku_sampai IS NULL OR tgl_berlaku_sampai >= ?)
                ORDER BY tgl_berlaku_mulai DESC, id_parameter DESC
                LIMIT 1
            ");
            $stmt->execute([$targetJenis, $asOfDate, $asOfDate]);
            return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        };

        $row = $fetch($jenis);
        if (!$row && $jenis !== 'default') {
            $row = $fetch('default');
        }
        if (!$row) {
            $cache[$cacheKey] = $fallback;
            return $fallback;
        }

        $persen = (float) $row['persen_maks_angsuran'];
        if ($persen <= 0 || $persen > 100) {
            $persen = (float) $fallback['persen_maks_angsuran'];
        }
        $config = [
            'id_parameter' => (int) $row['id_parameter'],
            'persen_maks_angsuran' => $persen,
            'dasar_perhitungan' => (string) ($row['dasar_perhitungan'] ?? $fallback['dasar_perhitungan']),
            'tgl_efektif' => (string) ($row['tgl_berlaku_mulai'] ?? ''),
            'as_of_date' => $asOfDate,
        ];
        $cache[$cacheKey] = $config;
        return $config;
    } catch (Throwable $e) {
        error_log('getRepaymentParameterConfig: ' . $e->getMessage());
        $cache[$cacheKey] = $fallback;
        return $fallback;
    }
}

/**
 * Hitung repayment + metadata parameter untuk disimpan ke pengajuan.
 *
 * @return array{rpc:float,id_parameter:?int,config:array}
 */
function hitungRepaymentUntukPengajuan(PDO $pdo, $jenisKredit, $idPengajuan, array $context) {
    $config = getRepaymentParameterConfig($pdo, $jenisKredit, ['idPengajuan' => (int) $idPengajuan]);
    $basis = resolveRepaymentBasisAmount($config['dasar_perhitungan'], $context);
    $rpc = max(0, $basis * ((float) $config['persen_maks_angsuran'] / 100));
    $idParameter = !empty($config['id_parameter']) ? (int) $config['id_parameter'] : null;
    return [
        'rpc' => $rpc,
        'id_parameter' => $idParameter,
        'config' => $config,
    ];
}

/**
 * Ambil persentase maksimal angsuran dari master parameter repayment.
 *
 * @param PDO $pdo
 * @param string|null $jenisKredit
 * @return float Persentase (contoh: 75.0)
 */
function getRepaymentPersenMaksimal(PDO $pdo, $jenisKredit = null, array $options = []) {
    $config = getRepaymentParameterConfig($pdo, $jenisKredit, $options);
    return (float) $config['persen_maks_angsuran'];
}

/**
 * Resolve nilai dasar perhitungan dari konteks form.
 *
 * @param string $dasarPerhitungan
 * @param array<string, float> $context
 * @return float
 */
function resolveRepaymentBasisAmount($dasarPerhitungan, array $context) {
    switch ($dasarPerhitungan) {
        case 'gaji_bersih':
            return (float) ($context['gaji_bersih'] ?? 0);
        case 'gaji_bersih_pendapatan':
            return (float) ($context['gaji_bersih'] ?? 0) + (float) ($context['pendapatan'] ?? 0);
        case 'laba_bersih':
            return (float) ($context['laba_bersih'] ?? 0);
        case 'net_cashflow':
        default:
            return (float) ($context['net_cashflow'] ?? 0);
    }
}

/**
 * Hitung repayment capacity dari konteks form sesuai parameter master.
 *
 * @param string|null $jenisKredit
 * @param array<string, float> $context
 * @return float
 */
function hitungRepaymentDariKonteks($jenisKredit, array $context, array $options = []) {
    global $pdo;
    $config = ($pdo instanceof PDO)
        ? getRepaymentParameterConfig($pdo, $jenisKredit, $options)
        : getRepaymentPolicyFallbackConfig($jenisKredit);

    $basis = resolveRepaymentBasisAmount($config['dasar_perhitungan'], $context);
    return $basis * ((float) $config['persen_maks_angsuran'] / 100);
}

/**
 * Calculate Repayment Capacity from master parameter (persen × dasar).
 *
 * @param float $nilaiDasar Nilai dasar perhitungan yang sudah sesuai parameter
 * @param string|null $jenisKredit jenis_pekerjaan untuk lookup master
 * @param array{idPengajuan?:int,asOfDate?:string|null} $options
 * @return float Repayment capacity (max monthly payment)
 */
function hitungRepayment($nilaiDasar, $jenisKredit = null, array $options = []) {
    $nilaiDasar = (float) ($nilaiDasar ?? 0);
    global $pdo;
    $config = ($pdo instanceof PDO)
        ? getRepaymentParameterConfig($pdo, $jenisKredit, $options)
        : getRepaymentPolicyFallbackConfig($jenisKredit);

    return $nilaiDasar * ((float) $config['persen_maks_angsuran'] / 100);
}

/**
 * Check if No SK (application number) is unique for a specific employee type.
 * Prevents duplicate No SK entries within the same type of credit.
 */
function is_unique_no_sk(PDO $pdo, $no_sk, $excludeId = 0, $jenisPekerjaan = null) {
    try {
        $no_sk = normalizeNoSkValue((string)$no_sk);

        if ($no_sk === '') {
            return false;
        }

        $sql = "SELECT COUNT(*) FROM pengajuan_kredit WHERE (UPPER(TRIM(COALESCE(bidang_usaha, ''))) = ? OR UPPER(TRIM(COALESCE(pppk_agunan_no_sk, ''))) = ?)";
        $params = [$no_sk, $no_sk];

        if ($jenisPekerjaan !== null && $jenisPekerjaan !== '') {
            $sql .= " AND jenis_pekerjaan = ?";
            $params[] = strtolower(trim((string)$jenisPekerjaan));
        }

        $sql .= " AND status_pengajuan NOT IN ('draft', 'revisi', 'revisi_diajukan', 'ditolak', 'selesai', 'batal')";

        if ($excludeId > 0) {
            $sql .= " AND id_pengajuan <> ?";
            $params[] = (int)$excludeId;
        }

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        $count = (int)$stmt->fetchColumn();
        return $count == 0;
    } catch (Exception $e) {
        return false;
    }
}

/**
 * Normalize nominal No SK value so same text with different spacing/case is treated the same.
 */
function normalizeNoSkValue($value): string {
    return strtoupper(preg_replace('/\s+/', ' ', trim((string)($value ?? ''))));
}

/**
 * Count how many valid PPPK/Perangkat Desa applications already use the same No SK,
 * separated by jenis_pekerjaan to avoid cross-type counting.
 *
 * Statuses considered as valid usage are those still active or already finalized,
 * while draft/revision/rejected/cancelled are excluded.
 */
function countValidPegawaiNoSkUsage(PDO $pdo, array $noSkValues, int $excludeId = 0, ?string $jenisPekerjaan = null): int {
    $normalizedValues = [];
    foreach ($noSkValues as $value) {
        $normalized = normalizeNoSkValue($value);
        if ($normalized !== '') {
            $normalizedValues[] = $normalized;
        }
    }

    if (empty($normalizedValues)) {
        return 0;
    }

    $sql = "SELECT COUNT(*) FROM pengajuan_kredit WHERE jenis_pekerjaan IN ('pppk', 'perangkat_desa')";
    if ($jenisPekerjaan !== null && $jenisPekerjaan !== '') {
        $sql .= " AND jenis_pekerjaan = ?";
    }

    $sql .= " AND status_pengajuan NOT IN ('draft', 'revisi', 'revisi_diajukan', 'ditolak', 'batal')";
    $sql .= " AND (";
    $params = [];

    if ($jenisPekerjaan !== null && $jenisPekerjaan !== '') {
        $params[] = strtolower(trim((string)$jenisPekerjaan));
    }

    foreach ($normalizedValues as $index => $value) {
        if ($index > 0) {
            $sql .= ' OR ';
        }
        $sql .= "(UPPER(TRIM(COALESCE(bidang_usaha, ''))) = ? OR UPPER(TRIM(COALESCE(pppk_agunan_no_sk, ''))) = ?)";
        $params[] = $value;
        $params[] = $value;
    }
    $sql .= ")";

    if ($excludeId > 0) {
        $sql .= " AND id_pengajuan <> ?";
        $params[] = (int)$excludeId;
    }

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return (int) $stmt->fetchColumn();
}

/**
 * Fail-safe validation: PPPK/Perangkat Desa can have max 5 active applications for the same No SK per jenis.
 */
function ensurePegawaiNoSkQuota(PDO $pdo, array $noSkValues, int $excludeId = 0, int $maxAllowed = 5, ?string $jenisPekerjaan = null): void {
    $normalized = [];
    foreach ($noSkValues as $value) {
        $candidate = normalizeNoSkValue($value);
        if ($candidate !== '') {
            $normalized[] = $candidate;
        }
    }

    if (empty($normalized)) {
        return;
    }

    if ($jenisPekerjaan === null || $jenisPekerjaan === '') {
        throw new InvalidArgumentException('Jenis pekerjaan wajib ditentukan untuk validasi kuota No SK pegawai.');
    }

    $count = countValidPegawaiNoSkUsage($pdo, $normalized, $excludeId, $jenisPekerjaan);
    if ($count >= $maxAllowed) {
        throw new Exception('No SK ini sudah dipakai pada ' . $count . ' pengajuan aktif untuk jenis ' . strtoupper($jenisPekerjaan) . '. Maksimal ' . $maxAllowed . ' pengajuan valid untuk No SK yang sama. Silakan gunakan No SK lain atau selesaikan pengajuan yang sudah ada.');
    }
}

/**
 * Log activity to audit_log table
 * Banking-standard audit trail for all operations
 * 
 * USAGE:
 * log_activity($pdo, $user_id, "Menyimpan analisa 6C untuk pengajuan #$id");
 * 
 * @param PDO $pdo Database connection
 * @param int $user_id User ID performing the action
 * @param string $aktivitas Description of the activity
 * @return bool True if logged successfully
 */
function log_activity(PDO $pdo, $user_id, $aktivitas) {
    try {
        $stmt = $pdo->prepare("INSERT INTO audit_log (id_user, aktivitas, waktu) VALUES (?, ?, NOW())");
        $stmt->execute([(int)$user_id, (string)$aktivitas]);
        return true;
    } catch (Exception $e) {
        // Log to error file instead if database fails
        error_log("Audit log failed: " . $e->getMessage());
        return false;
    }
}

/**
 * Validate and format currency input
 * Removes currency symbols and ensures numeric format
 * 
 * @param string|float $value The value to validate
 * @param string $fieldName Field name for error messages
 * @return float|null Validated value, or null if invalid
 */
function validate_currency($value, $fieldName = 'field') {
    if ($value === null || $value === '') {
        return 0;
    }

    // Remove common currency symbols and spaces
    $value = preg_replace('/[Rp\s.,-]/', '', (string)$value);
    
    if (!is_numeric($value)) {
        throw new Exception("$fieldName harus berupa angka");
    }

    $numeric = (float)$value;
    if ($numeric < 0) {
        throw new Exception("$fieldName tidak boleh negatif");
    }

    return $numeric;
}

/**
 * Safely escape HTML output (XSS protection)
 * 
 * @param string $text Text to escape
 * @param int $flags HTML entity flags
 * @return string Escaped text safe for HTML display
 */
function safe_output($text, $flags = ENT_QUOTES) {
    return htmlspecialchars((string)$text, $flags, 'UTF-8');
}

/**
 * Validate approval workflow status
 * Ensures status is within valid workflow states
 * 
 * @param string $status The status to validate
 * @return bool True if valid status
 */
function is_valid_approval_status($status) {
    $validStatuses = [
        'draft',
        'diajukan',
        'kasubag',
        'kabag',
        'kadiv',
        'direksi',
        'revisi',
        'revisi_diajukan',
        'ditolak',
        'disetujui',
        'proses',
        'diajukan_ulang',
        'selesai'
    ];

    return in_array((string)$status, $validStatuses, true);
}

/**
 * Get workflow status description
 * 
 * @param string $status The status code
 * @return string Status description in Indonesian
 */
function get_approval_status_label($status) {
    $labels = [
        'draft' => 'Draft (Belum Diajukan)',
        'diajukan' => 'Diajukan ke Atasan',
        'kasubag' => 'Menunggu Kasubag',
        'kabag' => 'Menunggu Kabag',
        'kadiv' => 'Menunggu Kadiv',
        'direksi' => 'Menunggu Direksi',
        'revisi' => 'Revisi dari Atasan',
        'revisi_diajukan' => 'Revisi Diajukan Kembali',
        'ditolak' => 'Ditolak',
        'disetujui' => 'Disetujui',
        'proses' => 'Dalam Proses',
        'diajukan_ulang' => 'Diajukan Ulang',
        'selesai' => 'Selesai'
    ];

    return $labels[(string)$status] ?? (string)$status;
}

/**
 * Calculate months remaining in contract
 * Useful for PPPK contract tenure validation
 * 
 * @param string $startDate Start date (YYYY-MM-DD format)
 * @param string $endDate End date (YYYY-MM-DD format)
 * @return int Number of months remaining (0 if expired)
 */
function hitung_bulan_sisa($startDate, $endDate) {
    try {
        $start = new DateTime($startDate);
        $end = new DateTime($endDate);
        $today = new DateTime('today');

        // If already expired, return 0
        if ($today > $end) {
            return 0;
        }

        // Calculate months between today and end date
        $interval = $today->diff($end);
        $months = ($interval->y * 12) + $interval->m;
        
        // Add 1 to include current month
        return max(0, $months + 1);
    } catch (Exception $e) {
        return 0;
    }
}

/**
 * Validate date format and logic
 * Ensures dates are in valid format and logically sound
 * 
 * @param string $date Date to validate (YYYY-MM-DD format)
 * @param string $fieldName Field name for error messages
 * @return string|false The validated date, or false if invalid
 */
function validate_date_format($date, $fieldName = 'Tanggal') {
    $date = trim((string)$date);
    
    if (empty($date)) {
        return false;
    }

    // Check format
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        throw new Exception("$fieldName harus format YYYY-MM-DD");
    }

    // Validate with DateTime
    $dt = DateTime::createFromFormat('Y-m-d', $date);
    if (!$dt || $dt->format('Y-m-d') !== $date) {
        throw new Exception("$fieldName tidak valid");
    }

    return $date;
}

/**
 * ============================================================
 * HELPER KEPUTUSAN KELAYAKAN (LENDING DECISION HELPER)
 * ============================================================
 * Menentukan status kelayakan berdasarkan skor rata-rata 6C.
 * Digunakan di seluruh modul: analisa, kesimpulan, memo, cetak.
 * ============================================================
 */

/**
 * Tentukan status kelayakan kredit berdasarkan skor 6C
 * 
 * KETENTUAN:
 * - 4.0 - 5.0  = LAYAK
 * - 3.0 - 3.9  = LAYAK DENGAN CATATAN
 * - < 3.0      = TIDAK LAYAK
 * 
 * @param float $skor_rata_rata Average score (0-5)
 * @return array Status dengan keys: status, label, warna, deskripsi
 */
function tentukan_status_kelayakan($skor_rata_rata) {
    $skor = (float)$skor_rata_rata;
    
    if ($skor >= 4.0 && $skor <= 5.0) {
        return [
            'status' => 'LAYAK',
            'label' => '✅ LAYAK',
            'warna' => '#10b981',  // green
            'deskripsi' => 'Pengajuan memenuhi kriteria kelayakan dan dapat disetujui.',
            'rekomendasi' => 'DISETUJUI',
            'kode' => 1
        ];
    } elseif ($skor >= 3.0 && $skor < 4.0) {
        return [
            'status' => 'LAYAK_DENGAN_CATATAN',
            'label' => '⚠️  LAYAK DENGAN CATATAN',
            'warna' => '#f59e0b',  // amber
            'deskripsi' => 'Pengajuan layak namun memerlukan perhatian khusus dan syarat tambahan.',
            'rekomendasi' => 'DISETUJUI DENGAN PERSYARATAN',
            'kode' => 2
        ];
    } else {
        return [
            'status' => 'TIDAK_LAYAK',
            'label' => '❌ TIDAK LAYAK',
            'warna' => '#ef4444',  // red
            'deskripsi' => 'Pengajuan tidak memenuhi kriteria kelayakan dan ditolak.',
            'rekomendasi' => 'DITOLAK',
            'kode' => 3
        ];
    }
}

/**
 * Get full text kesimpulan berdasarkan skor 6C
 * 
 * @param float $skor_rata_rata Average score (0-5)
 * @param string $nama_debitur Debtor name (optional)
 * @return string Full kesimpulan text
 */
function buat_kesimpulan_kelayakan($skor_rata_rata, $nama_debitur = '') {
    $status = tentukan_status_kelayakan($skor_rata_rata);
    $skor = number_format($skor_rata_rata, 2);
    
    $prefix = !empty($nama_debitur) ? "Atas nama $nama_debitur" : "Pengajuan kredit";
    
    if ($status['kode'] == 1) {
        $kesimpulan = "$prefix dengan skor rata-rata 6C sebesar $skor (dari skala 5.0) termasuk kategori LAYAK. ";
        $kesimpulan .= "Semua aspek penilaian (Character, Capacity, Capital, Collateral, Condition, Constraint) menunjukkan kredibilitas yang baik. ";
        $kesimpulan .= "Rekomendasi: PERSETUJUAN.";
    } elseif ($status['kode'] == 2) {
        $kesimpulan = "$prefix dengan skor rata-rata 6C sebesar $skor (dari skala 5.0) termasuk kategori LAYAK DENGAN CATATAN. ";
        $kesimpulan .= "Meski secara keseluruhan memenuhi kriteria, terdapat beberapa aspek yang perlu diperhatikan dan memerlukan syarat atau monitoring tambahan. ";
        $kesimpulan .= "Rekomendasi: PERSETUJUAN DENGAN PERSYARATAN.";
    } else {
        $kesimpulan = "$prefix dengan skor rata-rata 6C sebesar $skor (dari skala 5.0) termasuk kategori TIDAK LAYAK. ";
        $kesimpulan .= "Profil kredit menunjukkan risiko yang tinggi berdasarkan penilaian aspek 6C. ";
        $kesimpulan .= "Rekomendasi: PENOLAKAN.";
    }
    
    return $kesimpulan;
}

/**
 * Get warna HTML untuk display status di dashboard/report
 * 
 * @param float $skor_rata_rata Average score (0-5)
 * @return string Hex color code
 */
function get_status_kelayakan_warna($skor_rata_rata) {
    $status = tentukan_status_kelayakan($skor_rata_rata);
    return $status['warna'];
}

/**
 * Get label display untuk status kelayakan
 * 
 * @param float $skor_rata_rata Average score (0-5)
 * @return string Label dengan emoji
 */
function get_status_kelayakan_label($skor_rata_rata) {
    $status = tentukan_status_kelayakan($skor_rata_rata);
    return $status['label'];
}

/**
 * Get rekomendasi untuk approval/rejection
 * 
 * @param float $skor_rata_rata Average score (0-5)
 * @return string Rekomendasi singkat
 */
function get_rekomendasi_kelayakan($skor_rata_rata) {
    $status = tentukan_status_kelayakan($skor_rata_rata);
    return $status['rekomendasi'];
}
/**
 * ============================================================
 * HELPER FETCH DATA ANALIS UNTUK KEPATUHAN
 * ============================================================
 * Fetch data final analis (5C, agunan, repayment, kesimpulan)
 * untuk ditampilkan di role kepatuhan (compliance).
 * ============================================================
 */

/**
 * Fetch semua data analis untuk compliance review
 * 
 * Data yang di-fetch:
 * - Analisa 5C (scoring, rekomendasi)
 * - Analisa Agunan (tanah, kendaraan, emas, cash collateral)
 * - Repayment Capacity dari pengajuan
 * - Kesimpulan dari analisa_5c
 * 
 * @param PDO $pdo Database connection
 * @param int $id_pengajuan ID pengajuan kredit
 * @return array|null Array dengan keys: pengajuan, analisa_5c, agunan_detail, repayment, status
 */
function fetch_data_analis_untuk_kepatuhan(PDO $pdo, $id_pengajuan) {
    $id_pengajuan = (int)$id_pengajuan;
    
    if ($id_pengajuan <= 0) {
        return null;
    }

    try {
        // 1. Fetch pengajuan data
        $stmt = $pdo->prepare("SELECT * FROM pengajuan_kredit WHERE id_pengajuan = ?");
        $stmt->execute([$id_pengajuan]);
        $pengajuan = $stmt->fetch();
        
        if (!$pengajuan) {
            return null;
        }

        // 2. Fetch analisa 5C data
        $stmt = $pdo->prepare("SELECT * FROM analisa_5c WHERE id_pengajuan = ?");
        $stmt->execute([$id_pengajuan]);
        $analisa_5c = $stmt->fetch();

        // 3. Fetch agunan data (all types)
        $agunan_detail = [
            'tanah' => [],
            'kendaraan' => [],
            'emas' => [],
            'cashcolateral' => [],
            'foto_agunan' => []
        ];

        // Fetch tanah & bangunan
        $stmt = $pdo->prepare("SELECT * FROM jaminan_tanah_bangunan WHERE id_pengajuan = ? ORDER BY id_jaminan");
        $stmt->execute([$id_pengajuan]);
        $agunan_detail['tanah'] = $stmt->fetchAll() ?: [];

        // Fetch kendaraan
        $stmt = $pdo->prepare("SELECT * FROM jaminan_kendaraan WHERE id_pengajuan = ? ORDER BY id_jaminan");
        $stmt->execute([$id_pengajuan]);
        $agunan_detail['kendaraan'] = $stmt->fetchAll() ?: [];

        // Fetch emas
        $stmt = $pdo->prepare("SELECT * FROM jaminan_emas WHERE id_pengajuan = ? ORDER BY id_jaminan");
        $stmt->execute([$id_pengajuan]);
        $agunan_detail['emas'] = $stmt->fetchAll() ?: [];

        // Fetch cash collateral
        $stmt = $pdo->prepare("SELECT * FROM jaminan_cashcolateral WHERE id_pengajuan = ? ORDER BY id_jaminan");
        $stmt->execute([$id_pengajuan]);
        $agunan_detail['cashcolateral'] = $stmt->fetchAll() ?: [];

        // Fetch foto agunan
        $stmt = $pdo->prepare("SELECT * FROM agunan_foto WHERE id_pengajuan = ? ORDER BY id");
        $stmt->execute([$id_pengajuan]);
        $agunan_detail['foto_agunan'] = $stmt->fetchAll() ?: [];

        // 4. Calculate/fetch repayment capacity
        if (!function_exists('getRepaymentOverrideInfo')) {
            require_once __DIR__ . '/repayment_override.php';
        }
        $overrideInfo = getRepaymentOverrideInfo($pengajuan);
        $repayment = [
            'omzet_bulanan' => floatval($pengajuan['omset_per_bulan'] ?? 0),
            'pengeluaran' => floatval($pengajuan['total_pengeluaran_tetap'] ?? $pengajuan['biaya_operasional'] ?? 0),
            'angsuran_lain' => floatval($pengajuan['cicilan_lain'] ?? 0),
            'repayment_capacity' => floatval($pengajuan['repayment_capacity'] ?? 0),
            'repayment_capacity_dihitung' => floatval($pengajuan['repayment_capacity_dihitung'] ?? $pengajuan['repayment_capacity'] ?? 0),
            'repayment_override_aktif' => $overrideInfo['aktif'],
            'repayment_override_alasan' => $overrideInfo['alasan'],
            'angsuran_diajukan' => floatval($pengajuan['angsuran_diajukan'] ?? 0),
            'margin_keamanan' => floatval($pengajuan['repayment_capacity'] ?? 0) - floatval($pengajuan['angsuran_diajukan'] ?? 0),
            'status_kelayakan_repayment' => (floatval($pengajuan['repayment_capacity'] ?? 0) >= floatval($pengajuan['angsuran_diajukan'] ?? 0)) ? 'LAYAK' : 'TIDAK LAYAK'
        ];

        // 5. Get status summary
        $status = [
            'skor_5c_total' => floatval($analisa_5c['total_score'] ?? 0),
            'rekomendasi_5c' => $analisa_5c['rekomendasi'] ?? '-',
            'status_kelayakan_5c' => tentukan_status_kelayakan(floatval($analisa_5c['total_score'] ?? 0)),
            'ada_analisa_5c' => !empty($analisa_5c),
            'ada_agunan' => !empty($agunan_detail['tanah']) || !empty($agunan_detail['kendaraan']) || !empty($agunan_detail['emas']) || !empty($agunan_detail['cashcolateral']),
            'kesimpulan_5c' => $analisa_5c['catatan_5c'] ?? ''
        ];

        return [
            'pengajuan' => $pengajuan,
            'analisa_5c' => $analisa_5c,
            'agunan_detail' => $agunan_detail,
            'repayment' => $repayment,
            'status' => $status
        ];

    } catch (Exception $e) {
        error_log("Error fetching analis data for kepatuhan: " . $e->getMessage());
        return null;
    }
}


function validate_data_analis_untuk_kepatuhan(PDO $pdo, $id_pengajuan) {
    $id_pengajuan = (int)$id_pengajuan;
    
    $result = [
        'valid' => true,
        'missing' => [],
        'warnings' => []
    ];

    try {
        $data = fetch_data_analis_untuk_kepatuhan($pdo, $id_pengajuan);
        
        if (!$data) {
            $result['valid'] = false;
            $result['missing'][] = 'Data pengajuan tidak ditemukan';
            return $result;
        }

        // Check required: Analisa 5C
        if (!$data['status']['ada_analisa_5c']) {
            $result['valid'] = false;
            $result['missing'][] = 'Analisa 5C belum dikerjakan oleh analis';
        }

        // Check required: Agunan
        if (!$data['status']['ada_agunan']) {
            $result['warnings'][] = 'Tidak ada data agunan yang tercatat';
        }

        // Check: Repayment Capacity
        if ($data['repayment']['repayment_capacity'] <= 0) {
            $result['warnings'][] = 'Repayment Capacity belum dihitung atau negatif';
        }

        // Check: Kesimpulan
        if (empty($data['status']['kesimpulan_5c'])) {
            $result['warnings'][] = 'Kesimpulan analisa belum lengkap';
        }

        return $result;

    } catch (Exception $e) {
        $result['valid'] = false;
        $result['missing'][] = 'Terjadi error saat validasi: ' . $e->getMessage();
        return $result;
    }
}

// =========================================================================
// UNIFIED BANK WONOSOBO FINANCIAL, INSTALLMENT, BALANCE SHEET & 5C ENGINE
// =========================================================================

/**
 * Hitung usia debitur pada tanggal analisis (DATA AWAL NASABAH!D3:E5).
 *
 * @return array{tahun:?int,bulan:?int,hari:?int,label:string,label_panjang:string}
 */
function hitungUsiaPadaTanggal(?string $tanggalLahir, ?string $tanggalAnalisis = null): array
{
    $empty = ['tahun' => null, 'bulan' => null, 'hari' => null, 'label' => '-', 'label_panjang' => '-'];
    $tglLahir = trim((string) ($tanggalLahir ?? ''));
    if ($tglLahir === '' || $tglLahir === '0000-00-00') {
        return $empty;
    }
    try {
        $dob = new DateTime($tglLahir);
        $refStr = trim((string) ($tanggalAnalisis ?? ''));
        $ref = ($refStr !== '' && $refStr !== '0000-00-00') ? new DateTime($refStr) : new DateTime('today');
        if ($dob > $ref) {
            return $empty;
        }
        $diff = $dob->diff($ref);
        return [
            'tahun' => (int) $diff->y,
            'bulan' => (int) $diff->m,
            'hari' => (int) $diff->d,
            'label' => $diff->y . ' Tahun',
            'label_panjang' => $diff->y . ' TAHUN, ' . $diff->m . ' BULAN, ' . $diff->d . ' HARI',
        ];
    } catch (Throwable $e) {
        return $empty;
    }
}

/**
 * Normalisasi nama sistem angsuran sesuai sheet komite Bank Wonosobo.
 */
function normalizeSistemAngsuran(?string $raw, string $jenisPinjaman = '', string $tujuan = ''): string
{
    $s = strtoupper(trim((string) ($raw ?? '')));
    if ($s === 'TEMPO MENURUN' || strpos($s, 'TEMPO MENURUN') !== false) {
        return 'TEMPO MENURUN';
    }
    if ($s === 'TEMPO' || strpos($s, 'TEMPO') !== false) {
        return 'TEMPO';
    }
    if ($s === 'FLAT' || strpos($s, 'FLAT') !== false) {
        return 'FLAT';
    }
    if ($s === 'ANUITAS' || strpos($s, 'ANUITAS') !== false || strpos($s, 'EFEKTIF') !== false) {
        return 'ANUITAS';
    }
    $fallback = strtoupper(trim($jenisPinjaman . ' ' . $tujuan));
    if (strpos($fallback, 'TEMPO MENURUN') !== false) {
        return 'TEMPO MENURUN';
    }
    if (strpos($fallback, 'TEMPO') !== false) {
        return 'TEMPO';
    }
    if (strpos($fallback, 'FLAT') !== false) {
        return 'FLAT';
    }
    return 'ANUITAS';
}

/**
 * Ambil penanda jenis template pengajuan ('UMUM' atau 'PERANGKAT_DESA').
 * Kompatibel dengan data lama (default 'UMUM').
 */
function getPengajuanJenisTemplate(array $data): string
{
    $tpl = strtoupper(trim((string) ($data['jenis_template'] ?? 'UMUM')));
    return $tpl === 'PERANGKAT_DESA' ? 'PERANGKAT_DESA' : 'UMUM';
}

/**
 * Sinkronkan sistem angsuran ke CATATAN KOMITE pada MASTER Excel (cetak, detail, form).
 * Jika Excel menyatakan FLAT/TEMPO/ANUITAS, DB dan angsuran dihitung ulang agar sama dengan hasil cetak.
 * Untuk template PERANGKAT_DESA, gunakan jalur terpisah: Sisa Gaji & Angsuran Perbulan dari CATATAN KOMITE.
 */
function sinkronkanSistemAngsuranDariMasterExcel(PDO $pdo, array &$data): string
{
    $id = (int) ($data['id_pengajuan'] ?? 0);
    $jenis = (string) ($data['jenis_pinjaman'] ?? '');
    $tujuan = (string) ($data['tujuan_kredit'] ?? '');
    $current = normalizeSistemAngsuran($data['sistem_angsuran'] ?? '', $jenis, $tujuan);

    if (getPengajuanJenisTemplate($data) === 'PERANGKAT_DESA') {
        $komite = null;
        if ($id > 0) {
            try {
                require_once __DIR__ . '/PengajuanDocumentService.php';
                require_once __DIR__ . '/PerangkatDesaImporter.php';
                $stmt = $pdo->prepare("
                    SELECT storage_rel_path
                    FROM pengajuan_dokumen
                    WHERE id_pengajuan = ? AND folder_type = 'MASTER' AND is_latest = 1 AND is_deleted = 0
                    ORDER BY version_number DESC, id_dokumen DESC
                    LIMIT 1
                ");
                $stmt->execute([$id]);
                $rel = (string) ($stmt->fetchColumn() ?: '');
                if ($rel !== '') {
                    $abs = PengajuanDocumentService::resolveStorageAbsPath($rel);
                    if (is_file($abs)) {
                        $komite = PerangkatDesaImporter::extractCatatanKomiteFromFile($abs);
                    }
                }
            } catch (Throwable $e) {
                $komite = null;
            }
        }

        $sistem = (!empty($komite['sistem_angsuran']))
            ? normalizeSistemAngsuran((string) $komite['sistem_angsuran'], $jenis, $tujuan)
            : $current;
        $data['sistem_angsuran'] = $sistem;

        $overrideAktif = !empty($data['repayment_override_aktif']);
        $rcCurrent = (float) ($data['repayment_capacity'] ?? 0);
        $angsuranCurrent = (float) ($data['angsuran_diajukan'] ?? 0);

        $rcNew = (!$overrideAktif && !empty($komite['sisa_gaji_found']))
            ? (float) $komite['sisa_gaji']
            : $rcCurrent;
        if (!empty($komite['angsuran_found']) && (float) ($komite['angsuran_perbulan'] ?? 0) > 0) {
            $angsuranNew = (float) $komite['angsuran_perbulan'];
        } else {
            // Jika angsuran tersimpan rusak (mis. 9 dari "9 TAHUN") atau <= 0, hitung fallback dari plafon/tenor/bunga
            $plafon = (float) ($data['jumlah_kredit'] ?? 0);
            $bunga = (float) ($data['suku_bunga'] ?? 0);
            $tenor = max(1, (int) ($data['jangka_waktu'] ?? 12));
            $tempo = max(1, (int) ($data['jangka_tempo'] ?? 1));
            $grace = (int) ($data['grace_period'] ?? 0);
            if ($angsuranCurrent < 1000 && $plafon > 0) {
                $angsuranNew = (float) (hitungAngsuranKredit($plafon, $bunga, $tenor, $sistem, $tempo, $grace)['angsuran_bulanan'] ?? 0);
            } elseif ($angsuranCurrent < 1000) {
                $angsuranNew = 0.0;
            } else {
                $angsuranNew = $angsuranCurrent;
            }
        }

        $statusNew = ($angsuranNew > 0)
            ? (($rcNew >= $angsuranNew) ? 'LAYAK' : 'TIDAK LAYAK')
            : (($rcNew > 0) ? 'LAYAK' : 'TIDAK LAYAK');

        $data['repayment_capacity'] = $rcNew;
        $data['angsuran_diajukan'] = $angsuranNew;
        $data['status_kelayakan'] = $statusNew;

        if ($id > 0 && ($sistem !== $current || abs($rcNew - $rcCurrent) > 0.5 || abs($angsuranNew - $angsuranCurrent) > 0.5)) {
            try {
                $upd = $pdo->prepare("UPDATE pengajuan_kredit SET sistem_angsuran = ?, repayment_capacity = ?, angsuran_diajukan = ?, status_kelayakan = ? WHERE id_pengajuan = ?");
                $upd->execute([$sistem, $rcNew, $angsuranNew, $statusNew, $id]);
            } catch (Throwable $e) {
                // fallback ke nilai yang sudah disinkronkan di $data
            }
        }

        return $sistem;
    }

    $detected = [
        'sistem' => '',
        'angsuran' => 0.0,
        'sumber' => '',
        'repayment_capacity' => 0.0,
        'pendapatan_bersih' => 0.0,
        'keuntungan_bersih_usaha' => 0.0,
        'pendapatan_lain' => 0.0,
        'total_pengeluaran' => 0.0,
        'profil_risiko' => '',
    ];
    if ($id > 0) {
        try {
            require_once __DIR__ . '/PengajuanDocumentService.php';
            require_once __DIR__ . '/AnalisisKreditImporter.php';
            $stmt = $pdo->prepare("
                SELECT storage_rel_path
                FROM pengajuan_dokumen
                WHERE id_pengajuan = ? AND folder_type = 'MASTER' AND is_latest = 1 AND is_deleted = 0
                ORDER BY version_number DESC, id_dokumen DESC
                LIMIT 1
            ");
            $stmt->execute([$id]);
            $rel = (string) ($stmt->fetchColumn() ?: '');
            if ($rel !== '') {
                $abs = PengajuanDocumentService::resolveStorageAbsPath($rel);
                if (is_file($abs)) {
                    $detected = AnalisisKreditImporter::extractRingkasanAndKomiteFromFile($abs);
                }
            }
        } catch (Throwable $e) {
            // biarkan fallback DB / inferensi angsuran
        }
    }

    $fromKomite = !empty($detected['sistem'])
        && !empty($detected['sumber'])
        && strpos((string) $detected['sumber'], 'JENIS PINJAMAN') === false;
    $sistem = $fromKomite
        ? normalizeSistemAngsuran((string) $detected['sistem'], $jenis, $tujuan)
        : $current;

    $plafon = (float) ($data['jumlah_kredit'] ?? 0);
    $bunga = (float) ($data['suku_bunga'] ?? 0);
    $tenor = max(1, (int) ($data['jangka_waktu'] ?? 12));
    $tempo = max(1, (int) ($data['jangka_tempo'] ?? 1));
    $grace = (int) ($data['grace_period'] ?? 0);
    $angsuranStored = (float) ($data['angsuran_diajukan'] ?? 0);

    if (!$fromKomite && $plafon > 0 && $angsuranStored > 0) {
        $flatAmt = (float) (hitungAngsuranKredit($plafon, $bunga, $tenor, 'FLAT', $tempo, $grace)['angsuran_bulanan'] ?? 0);
        $anuAmt = (float) (hitungAngsuranKredit($plafon, $bunga, $tenor, 'ANUITAS', $tempo, $grace)['angsuran_bulanan'] ?? 0);
        if ($flatAmt > 0 && $anuAmt > 0 && abs($flatAmt - $anuAmt) > 1) {
            $dFlat = abs($flatAmt - $angsuranStored);
            $dAnu = abs($anuAmt - $angsuranStored);
            if ($dFlat < $dAnu && ($dFlat / max($angsuranStored, 1.0)) <= 0.04) {
                $sistem = 'FLAT';
            }
        }
    }

    $calc = hitungAngsuranKredit($plafon, $bunga, $tenor, $sistem, $tempo, $grace);
    $angsuranBaru = (float) ($detected['angsuran'] ?? 0);
    if ($angsuranBaru <= 0) {
        $angsuranBaru = (float) ($calc['angsuran_bulanan'] ?? 0);
    }

    $needAngsuranFix = false;
    if ($sistem !== 'ANUITAS' && $plafon > 0 && $angsuranStored > 0) {
        $anuAmt = (float) (hitungAngsuranKredit($plafon, $bunga, $tenor, 'ANUITAS', $tempo, $grace)['angsuran_bulanan'] ?? 0);
        $skemaAmt = (float) ($calc['angsuran_bulanan'] ?? 0);
        if ($anuAmt > 0 && abs($angsuranStored - $anuAmt) <= abs($angsuranStored - $skemaAmt)) {
            $needAngsuranFix = true;
        }
    }
    if ($angsuranStored <= 0 && $angsuranBaru > 0) {
        $needAngsuranFix = true;
    }
    if ($fromKomite && (float) ($detected['angsuran'] ?? 0) > 0) {
        $needAngsuranFix = true;
        $angsuranBaru = (float) $detected['angsuran'];
    }
    if ($sistem !== $current && $angsuranBaru > 0) {
        $needAngsuranFix = true;
    }

    $data['sistem_angsuran'] = $sistem;
    if ($needAngsuranFix) {
        $data['angsuran_diajukan'] = $angsuranBaru;
    }

    $overrideAktif = !empty($data['repayment_override_aktif']);
    $rcStored = (float) ($data['repayment_capacity'] ?? 0);
    $rcExcel = (float) ($detected['repayment_capacity'] ?? 0);
    $rcFinal = $rcStored;
    if (!$overrideAktif && $rcExcel > 0) {
        $rcFinal = $rcExcel;
        $data['repayment_capacity'] = $rcFinal;
        $data['repayment_capacity_dihitung'] = $rcFinal;
    }
    if ((float) ($data['omset_per_bulan'] ?? 0) <= 0 && (float) ($detected['keuntungan_bersih_usaha'] ?? 0) > 0) {
        $data['omset_per_bulan'] = (float) $detected['keuntungan_bersih_usaha'];
    }
    if ((float) ($data['pendapatan_lain'] ?? 0) <= 0 && (float) ($detected['pendapatan_lain'] ?? 0) > 0) {
        $data['pendapatan_lain'] = (float) $detected['pendapatan_lain'];
    }
    if ((float) ($data['total_pengeluaran_tetap'] ?? 0) <= 0 && (float) ($detected['total_pengeluaran'] ?? 0) > 0) {
        $data['total_pengeluaran_tetap'] = (float) $detected['total_pengeluaran'];
    }

    $angsuranFinal = (float) ($data['angsuran_diajukan'] ?? $angsuranStored);
    $statusStored = trim((string) ($data['status_kelayakan'] ?? ''));
    $statusFinal = $statusStored;
    if ($rcFinal > 0 || $angsuranFinal > 0) {
        $statusFinal = ($angsuranFinal > 0)
            ? (($rcFinal >= $angsuranFinal) ? 'LAYAK' : 'TIDAK LAYAK')
            : (($rcFinal > 0) ? 'LAYAK' : 'TIDAK LAYAK');
        $data['status_kelayakan'] = $statusFinal;
    }

    $profilRisikoStored = strtoupper(trim((string) ($data['profil_risiko'] ?? '')));
    $profilRisikoExcel = strtoupper(trim((string) ($detected['profil_risiko'] ?? '')));
    $profilRisikoFinal = $profilRisikoStored;
    if ($profilRisikoExcel !== '') {
        $profilRisikoFinal = $profilRisikoExcel;
        $data['profil_risiko'] = $profilRisikoFinal;
    }

    if ($id > 0 && (
        $sistem !== $current
        || abs($angsuranFinal - $angsuranStored) > 0.5
        || abs($rcFinal - $rcStored) > 0.5
        || $statusFinal !== $statusStored
        || $profilRisikoFinal !== $profilRisikoStored
    )) {
        try {
            $upd = $pdo->prepare("UPDATE pengajuan_kredit SET sistem_angsuran = ?, angsuran_diajukan = ?, repayment_capacity = ?, status_kelayakan = ?, profil_risiko = IF(? <> '', ?, profil_risiko) WHERE id_pengajuan = ?");
            $upd->execute([$sistem, $angsuranFinal, $rcFinal, $statusFinal, $profilRisikoFinal, $profilRisikoFinal, $id]);
        } catch (Throwable $e) {
            // tampilan tetap memakai nilai yang sudah disinkronkan di $data
        }
    }

    return $sistem;
}

/**
 * Hitung angsuran kredit sesuai sistem masing-masing (ANUITAS, FLAT, TEMPO, TEMPO MENURUN).
 * Tidak menyatukan semua sistem dalam satu rumus.
 *
 * @return array{
 *   sistem_angsuran:string,
 *   plafon:float,
 *   suku_bunga_tahunan:float,
 *   suku_bunga_bulanan_persen:float,
 *   jangka_waktu:int,
 *   jangka_tempo:int,
 *   grace_period:int,
 *   angsuran_pokok:float,
 *   angsuran_bunga:float,
 *   angsuran_bulanan:float,
 *   angsuran_per_periode:float,
 *   angsuran_grace:float,
 *   total_bunga:float,
 *   total_kewajiban:float,
 *   catatan_rumus:string,
 *   warnings:array<int,string>
 * }
 */
function hitungAngsuranKredit(
    float $plafon,
    float $sukuBungaTahunan,
    int $jangkaWaktuBulan,
    string $sistemAngsuran = 'ANUITAS',
    int $jangkaTempo = 1,
    int $gracePeriod = 0
): array {
    $sistem = normalizeSistemAngsuran($sistemAngsuran);
    $n = max(1, $jangkaWaktuBulan);
    $tempo = max(1, $jangkaTempo);
    $grace = max(0, min($gracePeriod, $n - 1));
    $rBulan = ($sukuBungaTahunan / 100.0) / 12.0;
    $warnings = [];

    $angsuranPokok = 0.0;
    $angsuranBunga = 0.0;
    $angsuranBulanan = 0.0;
    $angsuranPeriode = 0.0;
    $angsuranGrace = 0.0;
    $totalBunga = 0.0;
    $totalKewajiban = 0.0;
    $catatan = '';

    if ($plafon <= 0 || $jangkaWaktuBulan <= 0) {
        return [
            'sistem_angsuran' => $sistem,
            'plafon' => $plafon,
            'suku_bunga_tahunan' => $sukuBungaTahunan,
            'suku_bunga_bulanan_persen' => $rBulan * 100.0,
            'jangka_waktu' => $jangkaWaktuBulan,
            'jangka_tempo' => $tempo,
            'grace_period' => $grace,
            'angsuran_pokok' => 0.0,
            'angsuran_bunga' => 0.0,
            'angsuran_bulanan' => 0.0,
            'angsuran_per_periode' => 0.0,
            'angsuran_grace' => 0.0,
            'total_bunga' => 0.0,
            'total_kewajiban' => 0.0,
            'catatan_rumus' => 'Data plafon atau jangka waktu belum diisi.',
            'warnings' => [],
        ];
    }

    switch ($sistem) {
        case 'FLAT':
            // Referensi: KOMITE FLAT & NERACA!AE26:AE28
            // Angsuran Pokok = Plafon / Jangka Waktu; Angsuran Bunga = Plafon × Bunga Bulanan
            $nEff = max(1, $n - $grace);
            $jmlBayar = max(1, (int) ceil($nEff / $tempo));
            $jmlGraceBayar = (int) floor($grace / $tempo);

            $angsuranPokok = $plafon / $nEff;
            $angsuranBunga = $plafon * $rBulan;
            $angsuranBulanan = $angsuranPokok + $angsuranBunga;

            $pokokPeriode = $plafon / $jmlBayar;
            $bungaPeriode = $angsuranBunga * $tempo;
            $angsuranPeriode = $pokokPeriode + $bungaPeriode;
            $angsuranGrace = $bungaPeriode;

            $totalBunga = ($angsuranBunga * $nEff) + ($angsuranBunga * $grace);
            $totalKewajiban = $plafon + $totalBunga;
            $catatan = 'FLAT: Pokok = Plafon / Tenor; Bunga = Plafon × (Bunga Tahunan / 12).';
            break;

        case 'TEMPO':
            // Referensi: KOMITE TEMPO
            // Bunga dibayar periodik selama tenor, pokok dibayar penuh pada saat jatuh tempo
            $angsuranPokok = 0.0;
            $angsuranBunga = $plafon * $rBulan;
            $angsuranBulanan = $angsuranBunga;
            $angsuranPeriode = $angsuranBunga * $tempo;
            $totalBunga = $angsuranBunga * $n;
            $totalKewajiban = $plafon + $totalBunga;
            $catatan = 'TEMPO: Angsuran rutin berupa bunga (' . number_format($rBulan * 100, 2, ',', '.') . '%/bln); pokok Rp ' . number_format($plafon, 0, ',', '.') . ' dibayar saat jatuh tempo.';
            break;

        case 'TEMPO MENURUN':
            // Referensi: TEMPO MENURUN
            // Bunga = Bunga Bulanan × Sisa Pokok Bulan Sebelumnya; Jangka waktu maksimal 12 bulan
            if ($n > 12) {
                $warnings[] = 'Sistem TEMPO MENURUN maksimal jangka waktu 12 bulan sesuai ketentuan workbook.';
            }
            $angsuranPokok = 0.0;
            $angsuranBunga = $plafon * $rBulan; // Bulan ke-1 (maksimal bunga)
            $angsuranBulanan = $angsuranBunga;
            $angsuranPeriode = $angsuranBunga * $tempo;
            // Estimasi total bunga dengan asumsi penurunan pokok merata sebagai referensi proyeksi
            $pokokRata = $plafon / $n;
            $totalBungaEst = 0.0;
            for ($m = 0; $m < $n; $m++) {
                $sisaPrev = max(0.0, $plafon - ($pokokRata * $m));
                $totalBungaEst += $sisaPrev * $rBulan;
            }
            $totalBunga = $totalBungaEst;
            $totalKewajiban = $plafon + $totalBunga;
            $catatan = 'TEMPO MENURUN: Bunga bulan berjalan = Bunga Bulanan × Pokok Bulan Sebelumnya (Maks. Angsuran Bunga Awal = ' . number_format($angsuranBunga, 0, ',', '.') . ').';
            break;

        case 'ANUITAS':
        default:
            // Referensi: KOMITE ANUITAS & DATA AWAL NASABAH!D16: =-PMT(B16/12, B15, B14)
            $nEff = max(1, $n - $grace);
            $jmlBayar = max(1, (int) ceil($nEff / $tempo));
            $jmlGraceBayar = (int) floor($grace / $tempo);
            $rPeriode = $rBulan * $tempo;

            if ($rBulan > 0) {
                $angsuranBulanan = ($plafon * $rBulan) / (1.0 - pow(1.0 + $rBulan, -$nEff));
                $angsuranPeriode = ($plafon * $rPeriode) / (1.0 - pow(1.0 + $rPeriode, -$jmlBayar));
            } else {
                $angsuranBulanan = $plafon / $nEff;
                $angsuranPeriode = $plafon / $jmlBayar;
            }
            $angsuranBunga = $plafon * $rBulan; // Bulan 1
            $angsuranPokok = $angsuranBulanan - $angsuranBunga; // Bulan 1
            $angsuranGrace = $plafon * $rPeriode;

            $totalKewajiban = ($angsuranPeriode * $jmlBayar) + ($angsuranGrace * $jmlGraceBayar);
            $totalBunga = max(0.0, $totalKewajiban - $plafon);
            $catatan = 'ANUITAS: PMT(Bunga/12, Tenor, Plafon).';
            break;
    }

    return [
        'sistem_angsuran' => $sistem,
        'plafon' => round($plafon, 2),
        'suku_bunga_tahunan' => round($sukuBungaTahunan, 4),
        'suku_bunga_bulanan_persen' => round($rBulan * 100.0, 4),
        'jangka_waktu' => $jangkaWaktuBulan,
        'jangka_tempo' => $tempo,
        'grace_period' => $grace,
        'angsuran_pokok' => round($angsuranPokok, 2),
        'angsuran_bunga' => round($angsuranBunga, 2),
        'angsuran_bulanan' => round($angsuranBulanan, 2),
        'angsuran_per_periode' => round($angsuranPeriode, 2),
        'angsuran_grace' => round($angsuranGrace, 2),
        'total_bunga' => round($totalBunga, 2),
        'total_kewajiban' => round($totalKewajiban, 2),
        'catatan_rumus' => $catatan,
        'warnings' => $warnings,
    ];
}

/**
 * Hitung analisis usaha, pengeluaran rutin, pendapatan bersih, dan repayment capacity secara terpadu.
 * Memisahkan secara tegas: Penghasilan Profil, Omzet Usaha, Keuntungan Bersih Usaha,
 * Pendapatan Bersih Setelah Pengeluaran, dan Repayment Capacity.
 *
 * @return array<string, mixed>
 */
function hitungAnalisisUsahaDanRepayment(array $row, ?PDO $pdo = null): array
{
    $jenisPek = normalizeJenisPekerjaan((string) ($row['jenis_pekerjaan'] ?? 'umum'));
    $isPegawai = in_array($jenisPek, ['pppk', 'perangkat_desa'], true);

    $penghasilanProfil = isset($row['penghasilan_profil']) && $row['penghasilan_profil'] !== '' && $row['penghasilan_profil'] !== null
        ? (float) $row['penghasilan_profil']
        : null;

    $omzet = (float) ($row['omset_per_bulan'] ?? 0);
    $pendapatanLain = (float) ($row['pendapatan_lain'] ?? 0);

    // Rincian biaya usaha
    $hpp = (float) ($row['biaya_bahan_baku'] ?? 0);
    $biayaTk = (float) ($row['biaya_gaji'] ?? 0);
    $biayaOpsUsaha = (float) ($row['biaya_operasional_usaha'] ?? 0);
    $biayaSewa = (float) ($row['biaya_sewa'] ?? 0);
    $biayaListrik = (float) ($row['biaya_listrik'] ?? 0);
    $biayaAir = (float) ($row['biaya_air'] ?? 0);
    $biayaTransport = (float) ($row['biaya_transportasi'] ?? 0);
    $biayaLain = (float) ($row['biaya_lainnya'] ?? 0);

    $sumRincianBiaya = $hpp + $biayaTk + $biayaOpsUsaha + $biayaSewa + $biayaListrik + $biayaAir + $biayaTransport + $biayaLain;
    $biayaOpsStored = (float) ($row['biaya_operasional'] ?? 0);
    if ($sumRincianBiaya <= 0 && $biayaOpsStored > 0) {
        $totalBiayaUsaha = $biayaOpsStored;
        $biayaOpsUsaha = $biayaOpsStored;
    } else {
        $totalBiayaUsaha = $sumRincianBiaya;
    }

    if ($isPegawai) {
        $totalPendapatanUsaha = $omzet + ($jenisPek === 'perangkat_desa' ? 0.0 : $pendapatanLain);
        $keuntunganBersihUsaha = $totalPendapatanUsaha;
    } else {
        $totalPendapatanUsaha = $omzet + $pendapatanLain;
        $keuntunganBersihUsaha = $totalPendapatanUsaha - $totalBiayaUsaha;
    }

    // Pengeluaran rutin per bulan
    $pengRt = (float) ($row['pengeluaran_rumah_tangga'] ?? 0);
    $pengListrikAir = (float) ($row['pengeluaran_listrik_air'] ?? 0);
    $pengSosial = (float) ($row['pengeluaran_sosial_lain'] ?? 0);
    $pengAngsuranBank = (float) ($row['cicilan_lain'] ?? 0);
    $pengAngsuranBawon = (float) ($row['angsuran_bank_wonosobo_existing'] ?? 0);

    $sumRincianPengeluaran = $pengRt + $pengListrikAir + $pengSosial + $pengAngsuranBank + $pengAngsuranBawon;
    $biayaHidupStored = (float) ($row['biaya_hidup'] ?? 0);
    $totalTetapStored = (float) ($row['total_pengeluaran_tetap'] ?? 0);

    if ($pengRt == 0 && $pengListrikAir == 0 && $pengSosial == 0 && $biayaHidupStored > 0) {
        // Legacy fallback when itemized routine expenses weren't saved
        $pengRt = $biayaHidupStored;
        $sumRincianPengeluaran = $biayaHidupStored + $pengAngsuranBank + $pengAngsuranBawon;
    }
    $totalPengeluaranRutin = $sumRincianPengeluaran > 0 ? $sumRincianPengeluaran : $totalTetapStored;

    $pendapatanBersih = $keuntunganBersihUsaha - $totalPengeluaranRutin;

    // Master parameter repayment
    $idPengajuan = (int) ($row['id_pengajuan'] ?? 0);
    $persenRpc = 75.0;
    $dasarRpc = $isPegawai ? 'gaji_bersih' : 'net_cashflow';
    if ($pdo instanceof PDO) {
        $cfg = getRepaymentParameterConfig($pdo, $jenisPek, $idPengajuan > 0 ? ['idPengajuan' => $idPengajuan] : []);
        $persenRpc = (float) ($cfg['persen_maks_angsuran'] ?? 75.0);
        $dasarRpc = (string) ($cfg['dasar_perhitungan'] ?? $dasarRpc);
    } elseif ($jenisPek === 'pppk') {
        $persenRpc = 95.0;
    }

    $basisAmount = resolveRepaymentBasisAmount($dasarRpc, [
        'net_cashflow' => $pendapatanBersih,
        'gaji_bersih' => $omzet,
        'pendapatan' => $totalPendapatanUsaha,
        'laba_bersih' => $keuntunganBersihUsaha,
    ]);
    $rpcDihitung = max(0.0, round($basisAmount * ($persenRpc / 100.0), 2));

    $overrideAktif = !empty($row['repayment_override_aktif']) && (int) $row['repayment_override_aktif'] === 1;
    $rpcEfektif = $overrideAktif && isset($row['repayment_override_nilai'])
        ? (float) $row['repayment_override_nilai']
        : $rpcDihitung;

    // Validasi perbedaan antara Penghasilan Profil Nasabah vs Hasil Analisis Usaha
    $validasiCatatan = [];
    if ($penghasilanProfil !== null && $penghasilanProfil > 0 && !$isPegawai) {
        $selisihLaba = abs($penghasilanProfil - $keuntunganBersihUsaha);
        $selisihNet = abs($penghasilanProfil - $pendapatanBersih);
        if ($selisihLaba > 1000 && $selisihNet > 1000) {
            $validasiCatatan[] = sprintf(
                'Penghasilan Profil Nasabah (Rp %s) berbeda dengan Keuntungan Bersih Usaha (Rp %s) dan Pendapatan Bersih (Rp %s). Keduanya dipertahankan sesuai sumber masing-masing.',
                number_format($penghasilanProfil, 0, ',', '.'),
                number_format($keuntunganBersihUsaha, 0, ',', '.'),
                number_format($pendapatanBersih, 0, ',', '.')
            );
        }
    }

    return [
        'jenis_pekerjaan' => $jenisPek,
        'is_pegawai' => $isPegawai,
        'penghasilan_profil' => $penghasilanProfil,
        'omzet_per_bulan' => round($omzet, 2),
        'pendapatan_lain' => round($pendapatanLain, 2),
        'total_pendapatan_kotor' => round($totalPendapatanUsaha, 2),
        'hpp' => round($hpp, 2),
        'biaya_tenaga_kerja' => round($biayaTk, 2),
        'biaya_operasional_usaha' => round($biayaOpsUsaha, 2),
        'biaya_sewa' => round($biayaSewa, 2),
        'biaya_listrik' => round($biayaListrik, 2),
        'biaya_air' => round($biayaAir, 2),
        'biaya_transportasi' => round($biayaTransport, 2),
        'biaya_lainnya' => round($biayaLain, 2),
        'total_biaya_usaha' => round($totalBiayaUsaha, 2),
        'keuntungan_bersih_usaha' => round($keuntunganBersihUsaha, 2),
        'pengeluaran_rumah_tangga' => round($pengRt, 2),
        'pengeluaran_listrik_air' => round($pengListrikAir, 2),
        'pengeluaran_sosial_lain' => round($pengSosial, 2),
        'pengeluaran_angsuran_bank' => round($pengAngsuranBank, 2),
        'pengeluaran_angsuran_bawon' => round($pengAngsuranBawon, 2),
        'total_pengeluaran_rutin' => round($totalPengeluaranRutin, 2),
        'pendapatan_bersih' => round($pendapatanBersih, 2),
        'persen_repayment' => $persenRpc,
        'dasar_repayment' => $dasarRpc,
        'repayment_capacity_dihitung' => $rpcDihitung,
        'repayment_capacity' => round($rpcEfektif, 2),
        'repayment_override_aktif' => $overrideAktif,
        'validasi_catatan' => $validasiCatatan,
    ];
}

/**
 * Rekonstruksi logika akuntansi Neraca Sebelum & Sesudah Kredit.
 * Aturan ketat:
 * - Modal tidak boleh dijadikan angka penyeimbang otomatis.
 * - Kewajiban tidak boleh dihilangkan.
 * - Dana kredit tidak boleh dihitung dua kali.
 * - Pembelian aset (mis. tanah) tidak otomatis masuk Kas, dan wajib memiliki nilai + bukti transaksi.
 * - Status SEIMBANG hanya jika valid, seimbang, dan seluruh komponen terverifikasi.
 *
 * @return array<string, mixed>
 */
function hitungNeracaSebelumDanSesudah(array $n, float $plafonBaru = 0.0, string $tujuanKredit = ''): array
{
    // 1. NERACA SEBELUM KREDIT
    $kasSeb = (float) ($n['aktiva_kas'] ?? 0);
    $tabSeb = (float) ($n['aktiva_tabungan'] ?? 0);
    $tanahSeb = (float) ($n['aktiva_tanah'] ?? 0);
    $kendSeb = (float) ($n['aktiva_kendaraan'] ?? 0);
    $stokSeb = (float) ($n['aktiva_stok'] ?? 0);
    $lainSeb = (float) ($n['aktiva_lainnya'] ?? 0);
    $totAktivaSeb = $kasSeb + $tabSeb + $tanahSeb + $kendSeb + $stokSeb + $lainSeb;

    $pajakSeb = (float) ($n['pasiva_hutang_lain'] ?? 0);
    $bankLainSeb = (float) ($n['pasiva_hutang_bank'] ?? 0);
    $bawonSeb = (float) ($n['pasiva_hutang_bawon'] ?? 0);
    $totKewajibanSeb = $pajakSeb + $bankLainSeb + $bawonSeb;

    $modalSebExplicit = array_key_exists('modal_sebelum_input', $n) && $n['modal_sebelum_input'] !== null && $n['modal_sebelum_input'] !== ''
        ? (float) $n['modal_sebelum_input']
        : null;
    $modalSebStored = isset($n['pasiva_modal']) && $n['pasiva_modal'] !== null && $n['pasiva_modal'] !== ''
        ? (float) $n['pasiva_modal']
        : null;

    $modalSeb = $modalSebExplicit ?? $modalSebStored;
    $totPasivaSeb = $totKewajibanSeb + ($modalSeb ?? 0.0);
    $selisihSeb = $totAktivaSeb - $totPasivaSeb;

    $notesSeb = [];
    if ($modalSeb === null && $totAktivaSeb > 0) {
        $statusSeb = 'DATA BELUM LENGKAP';
        $notesSeb[] = 'Modal sendiri sebelum kredit belum diisi secara eksplisit.';
    } elseif ($totAktivaSeb == 0 && $totPasivaSeb == 0) {
        $statusSeb = 'DATA BELUM LENGKAP';
        $notesSeb[] = 'Data neraca sebelum kredit masih kosong.';
    } elseif (abs($selisihSeb) <= 1.0) {
        $statusSeb = 'SEIMBANG';
    } else {
        $statusSeb = 'TIDAK SEIMBANG';
        $notesSeb[] = 'Selisih Neraca Sebelum Kredit: Rp ' . number_format($selisihSeb, 0, ',', '.');
    }

    // 2. REKONSTRUKSI TRANSAKSI KREDIT -> NERACA SESUDAH KREDIT
    $pencairan = isset($n['pencairan_kredit']) && (float) $n['pencairan_kredit'] > 0
        ? (float) $n['pencairan_kredit']
        : $plafonBaru;

    $penggunaan = strtoupper(trim((string) ($n['penggunaan_dana_kredit'] ?? '')));
    if ($penggunaan === '' && $tujuanKredit !== '') {
        $tUp = strtoupper($tujuanKredit);
        if (strpos($tUp, 'TANAH') !== false || strpos($tUp, 'RUMAH') !== false || strpos($tUp, 'BANGUNAN') !== false) {
            $penggunaan = 'PEMBELIAN_TANAH';
        } elseif (strpos($tUp, 'KENDARAAN') !== false || strpos($tUp, 'MOBIL') !== false || strpos($tUp, 'MOTOR') !== false) {
            $penggunaan = 'PEMBELIAN_KENDARAAN';
        } elseif (strpos($tUp, 'LUNAS') !== false || strpos($tUp, 'TAKE OVER') !== false) {
            $penggunaan = 'PELUNASAN_HUTANG';
        } elseif (strpos($tUp, 'MODAL KERJA') !== false || strpos($tUp, 'STOK') !== false || strpos($tUp, 'DAGANG') !== false) {
            $penggunaan = 'MODAL_KERJA';
        } elseif (strpos($tUp, 'KONSUM') !== false) {
            $penggunaan = 'KONSUMTIF_LAINNYA';
        } else {
            $penggunaan = 'BELUM_DITENTUKAN';
        }
    }

    $hargaAset = isset($n['harga_aset_dibeli']) && $n['harga_aset_dibeli'] !== null && $n['harga_aset_dibeli'] !== ''
        ? (float) $n['harga_aset_dibeli']
        : null;
    $buktiAda = !empty($n['bukti_transaksi_ada']) && (int) $n['bukti_transaksi_ada'] === 1;
    $perubahanModal = (float) ($n['perubahan_modal_sesudah'] ?? 0);

    // Cek apakah kolom sesudah diisi manual secara eksplisit
    $hasManualSesudah = isset($n['aktiva_kas_sesudah']) && $n['aktiva_kas_sesudah'] !== null && $n['aktiva_kas_sesudah'] !== '';

    $notesSes = [];
    $dataLengkapSes = true;

    if ($hasManualSesudah) {
        $kasSes = (float) ($n['aktiva_kas_sesudah'] ?? $kasSeb);
        $tabSes = (float) ($n['aktiva_tabungan_sesudah'] ?? $tabSeb);
        $tanahSes = (float) ($n['aktiva_tanah_sesudah'] ?? $tanahSeb);
        $kendSes = (float) ($n['aktiva_kendaraan_sesudah'] ?? $kendSeb);
        $stokSes = (float) ($n['aktiva_stok_sesudah'] ?? $stokSeb);
        $lainSes = (float) ($n['aktiva_lainnya_sesudah'] ?? $lainSeb);

        $pajakSes = (float) ($n['pasiva_hutang_lain_sesudah'] ?? $pajakSeb);
        $bankLainSes = (float) ($n['pasiva_hutang_bank_sesudah'] ?? $bankLainSeb);
        $bawonSes = isset($n['pasiva_pinjaman_bawon_sesudah']) && $n['pasiva_pinjaman_bawon_sesudah'] !== null
            ? (float) $n['pasiva_pinjaman_bawon_sesudah']
            : ($bawonSeb + $pencairan);
    } else {
        // Rekonstruksi otomatis dari Neraca Awal + Transaksi Kredit yang terverifikasi
        $kasSes = $kasSeb;
        $tabSes = $tabSeb;
        $tanahSes = $tanahSeb;
        $kendSes = $kendSeb;
        $stokSes = $stokSeb;
        $lainSes = $lainSeb;

        $pajakSes = $pajakSeb;
        $bankLainSes = $bankLainSeb;
        $bawonSes = $bawonSeb + $pencairan;

        if ($pencairan > 0) {
            if ($penggunaan === 'PEMBELIAN_TANAH' || $penggunaan === 'PEMBELIAN_ASET') {
                if ($hargaAset !== null && $hargaAset > 0 && $buktiAda) {
                    $tanahSes += $hargaAset;
                    $sisaDana = $pencairan - $hargaAset;
                    if ($sisaDana > 0) {
                        $tabSes += $sisaDana;
                    } elseif ($sisaDana < 0) {
                        // Kekurangan dana diambil dari tabungan/kas jika cukup
                        $kurang = abs($sisaDana);
                        if ($tabSes >= $kurang) {
                            $tabSes -= $kurang;
                        } else {
                            $sisaKurang = $kurang - $tabSes;
                            $tabSes = 0.0;
                            $kasSes -= $sisaKurang;
                        }
                    }
                } else {
                    $dataLengkapSes = false;
                    $notesSes[] = 'Pembelian tanah/aset dari kredit Rp ' . number_format($pencairan, 0, ',', '.') . ' belum memiliki harga aset terverifikasi dan/atau bukti transaksi. Dana tidak otomatis ditambahkan ke Kas.';
                }
            } elseif ($penggunaan === 'PEMBELIAN_KENDARAAN') {
                if ($hargaAset !== null && $hargaAset > 0 && $buktiAda) {
                    $kendSes += $hargaAset;
                    $sisaDana = $pencairan - $hargaAset;
                    if ($sisaDana > 0) $tabSes += $sisaDana;
                } else {
                    $dataLengkapSes = false;
                    $notesSes[] = 'Pembelian kendaraan dari kredit belum memiliki harga aset & bukti transaksi lengkap.';
                }
            } elseif ($penggunaan === 'MODAL_KERJA') {
                if ($hargaAset !== null && $hargaAset > 0) {
                    $stokSes += $hargaAset;
                    if ($pencairan > $hargaAset) {
                        $kasSes += ($pencairan - $hargaAset);
                    }
                } else {
                    $kasSes += $pencairan;
                }
            } elseif ($penggunaan === 'PELUNASAN_HUTANG') {
                $bayarHutang = ($hargaAset !== null && $hargaAset > 0) ? $hargaAset : min($bankLainSeb, $pencairan);
                $bankLainSes = max(0.0, $bankLainSeb - $bayarHutang);
                if ($pencairan > $bayarHutang) {
                    $kasSes += ($pencairan - $bayarHutang);
                }
            } elseif ($penggunaan === 'TUNAI_KAS_TABUNGAN') {
                $tabSes += $pencairan;
            } else {
                $dataLengkapSes = false;
                $notesSes[] = 'Penggunaan dana kredit (' . ($penggunaan ?: 'BELUM DITENTUKAN') . ') belum terverifikasi penambahannya ke pos aktiva atau perubahan modal.';
            }
        }
    }

    // Validasi khusus untuk pembelian tanah/aset agar tidak pernah seimbang semu
    if (($penggunaan === 'PEMBELIAN_TANAH' || $penggunaan === 'PEMBELIAN_ASET') && $pencairan > 0) {
        $deltaTanah = $tanahSes - $tanahSeb;
        if (!$buktiAda || ($hargaAset === null || $hargaAset <= 0) || $deltaTanah <= 0) {
            $dataLengkapSes = false;
            $msg = 'Tujuan kredit pembelian tanah Rp ' . number_format($pencairan, 0, ',', '.') . ': ';
            if ($deltaTanah <= 0) {
                $msg .= 'penambahan nilai aktiva tanah belum dimasukkan ke proyeksi aktiva sesudah kredit; ';
            }
            if ($hargaAset === null || $hargaAset <= 0) {
                $msg .= 'data harga pembelian belum terisi; ';
            }
            if (!$buktiAda) {
                $msg .= 'bukti transaksi belum tersedia.';
            }
            if (!in_array(trim($msg), $notesSes, true)) {
                $notesSes[] = trim($msg);
            }
        }
    }

    // Modal sesudah kredit TIDAK boleh dijadikan angka penyeimbang otomatis!
    $modalSes = ($modalSeb ?? 0.0) + $perubahanModal;
    // Deteksi jika modal tersimpan di DB/Excel lebih kecil atau berbeda dari modal awal + perubahan modal (indikasi plug)
    if (isset($n['pasiva_modal_sesudah']) && $n['pasiva_modal_sesudah'] !== null && $n['pasiva_modal_sesudah'] !== '') {
        $storedModalSes = (float) $n['pasiva_modal_sesudah'];
        if ($modalSeb !== null && abs($storedModalSes - $modalSes) > 1.0 && abs($perubahanModal) < 1.0) {
            $notesSes[] = sprintf(
                'Peringatan Audit: Modal sesudah kredit tersimpan (Rp %s) berbeda dengan Modal Awal + Perubahan Modal (Rp %s) — terindikasi sebagai angka penyeimbang otomatis.',
                number_format($storedModalSes, 0, ',', '.'),
                number_format($modalSes, 0, ',', '.')
            );
        }
    }

    $totAktivaSes = $kasSes + $tabSes + $tanahSes + $kendSes + $stokSes + $lainSes;
    $totKewajibanSes = $pajakSes + $bankLainSes + $bawonSes;
    $totPasivaSes = $totKewajibanSes + $modalSes;
    $selisihSes = $totAktivaSes - $totPasivaSes;

    if (!$dataLengkapSes || $modalSeb === null) {
        $statusSes = 'DATA BELUM LENGKAP';
    } elseif (abs($selisihSes) <= 1.0 && $statusSeb === 'SEIMBANG') {
        $statusSes = 'SEIMBANG';
    } else {
        $statusSes = 'TIDAK SEIMBANG';
        $notesSes[] = 'Total Aktiva Sesudah Kredit (Rp ' . number_format($totAktivaSes, 0, ',', '.') . ') ≠ Total Pasiva Sesudah Kredit (Rp ' . number_format($totPasivaSes, 0, ',', '.') . '). Selisih: Rp ' . number_format($selisihSes, 0, ',', '.');
    }

    return [
        'sebelum' => [
            'kas' => round($kasSeb, 2),
            'tabungan' => round($tabSeb, 2),
            'tanah' => round($tanahSeb, 2),
            'kendaraan' => round($kendSeb, 2),
            'stok' => round($stokSeb, 2),
            'lainnya' => round($lainSeb, 2),
            'total_aktiva' => round($totAktivaSeb, 2),
            'pajak_pbb' => round($pajakSeb, 2),
            'pinjaman_bank_lain' => round($bankLainSeb, 2),
            'pinjaman_bawon' => round($bawonSeb, 2),
            'total_kewajiban' => round($totKewajibanSeb, 2),
            'modal' => $modalSeb !== null ? round($modalSeb, 2) : null,
            'total_pasiva' => round($totPasivaSeb, 2),
            'selisih' => round($selisihSeb, 2),
            'status' => $statusSeb,
            'catatan' => $notesSeb,
        ],
        'sesudah' => [
            'kas' => round($kasSes, 2),
            'tabungan' => round($tabSes, 2),
            'tanah' => round($tanahSes, 2),
            'kendaraan' => round($kendSes, 2),
            'stok' => round($stokSes, 2),
            'lainnya' => round($lainSes, 2),
            'total_aktiva' => round($totAktivaSes, 2),
            'pajak_pbb' => round($pajakSes, 2),
            'pinjaman_bank_lain' => round($bankLainSes, 2),
            'pinjaman_bawon' => round($bawonSes, 2),
            'total_kewajiban' => round($totKewajibanSes, 2),
            'modal' => round($modalSes, 2),
            'perubahan_modal' => round($perubahanModal, 2),
            'total_pasiva' => round($totPasivaSes, 2),
            'selisih' => round($selisihSes, 2),
            'status' => $statusSes,
            'catatan' => $notesSes,
            'pencairan_kredit' => round($pencairan, 2),
            'penggunaan_dana_kredit' => $penggunaan,
            'harga_aset_dibeli' => $hargaAset,
            'bukti_transaksi_ada' => $buktiAda,
        ],
    ];
}

/**
 * Penilaian 5C & Scoring sesuai sheet `6 C` dan `SCORE` Bank Wonosobo.
 * Bobot resmi sheet SCORE:
 * - Character: 20%
 * - Capacity: 30% (dari rasio Repayment Capacity / Angsuran × 100)
 * - Capital: 20% (dari rasio Total Asset / Total Hutang × 100)
 * - Condition of Economy: 10%
 * - Collateral: 20% (dari rasio Nilai Taksasi Jaminan / Plafond × 100)
 *
 * @return array<string, mixed>
 */
function hitungScoring5CBankWonosobo(array $params): array
{
    $charScore = isset($params['character_score']) ? (int) round((float) $params['character_score']) : 0;
    if (!empty($params['character_items']) && is_array($params['character_items'])) {
        $vals = array_values(array_filter(array_map('intval', $params['character_items']), static fn($v) => $v >= 1 && $v <= 5));
        if (!empty($vals)) {
            $charScore = (int) round(array_sum($vals) / count($vals));
        }
    }
    $charScore = max(1, min(5, $charScore ?: 4));

    $condScore = isset($params['condition_score']) ? (int) round((float) $params['condition_score']) : 0;
    if (!empty($params['condition_items']) && is_array($params['condition_items'])) {
        $vals = array_values(array_filter(array_map('intval', $params['condition_items']), static fn($v) => $v >= 1 && $v <= 5));
        if (!empty($vals)) {
            $condScore = (int) round(array_sum($vals) / count($vals));
        }
    }
    $condScore = max(1, min(5, $condScore ?: 4));

    // Capacity ratio & score (SCORE!D11:F15)
    $rpc = (float) ($params['repayment_capacity'] ?? 0);
    $angsuran = (float) ($params['angsuran'] ?? 0);
    $capRatio = ($angsuran > 0) ? round(($rpc / $angsuran) * 100.0, 2) : 0.0;
    if ($angsuran > 0) {
        if ($capRatio >= 150.0) $capScore = 5;
        elseif ($capRatio >= 125.0) $capScore = 4;
        elseif ($capRatio >= 100.0) $capScore = 3;
        elseif ($capRatio >= 75.0) $capScore = 2;
        else $capScore = 1;
    } else {
        $capScore = max(1, min(5, (int) ($params['capacity_score'] ?? 1)));
    }

    // Capital ratio & score (SCORE!H11:I15)
    $totalAsset = (float) ($params['total_aktiva'] ?? 0);
    $totalHutang = (float) ($params['total_hutang'] ?? 0);
    if ($totalHutang > 0) {
        $capitalRatio = round(($totalAsset / $totalHutang) * 100.0, 2);
        if ($capitalRatio >= 500.0) $capitalScore = 5;
        elseif ($capitalRatio >= 400.0) $capitalScore = 4;
        elseif ($capitalRatio >= 300.0) $capitalScore = 3;
        elseif ($capitalRatio >= 200.0) $capitalScore = 2;
        else $capitalScore = 1;
    } elseif ($totalAsset > 0) {
        $capitalRatio = 999.0;
        $capitalScore = 5;
    } else {
        $capitalRatio = 0.0;
        $capitalScore = max(1, min(5, (int) ($params['capital_score'] ?? 1)));
    }

    // Collateral ratio & score (SCORE!L11:M15)
    $nilaiTaksasi = (float) ($params['nilai_taksasi_jaminan'] ?? 0);
    $plafon = (float) ($params['plafon'] ?? 0);
    $collRatio = ($plafon > 0) ? round(($nilaiTaksasi / $plafon) * 100.0, 2) : 0.0;
    if ($plafon > 0) {
        if ($collRatio >= 150.0) $collScore = 5;
        elseif ($collRatio >= 125.0) $collScore = 4;
        elseif ($collRatio >= 100.0) $collScore = 3;
        elseif ($collRatio >= 75.0) $collScore = 2;
        else $collScore = 1;
    } else {
        $collScore = max(1, min(5, (int) ($params['collateral_score'] ?? 1)));
    }

    $wChar = round($charScore * 0.20, 2);
    $wCap = round($capScore * 0.30, 2);
    $wCapital = round($capitalScore * 0.20, 2);
    $wCond = round($condScore * 0.10, 2);
    $wColl = round($collScore * 0.20, 2);
    $weightedTotal = round($wChar + $wCap + $wCapital + $wCond + $wColl, 2);

    // Kategori keputusan sesuai tabel SCORE!L18:M22
    if ($weightedTotal >= 4.95) {
        $keputusan = 'LAYAK SEKALI';
    } elseif ($weightedTotal >= 4.0) {
        $keputusan = 'LAYAK';
    } elseif ($weightedTotal >= 3.0) {
        $keputusan = 'LAYAK DENGAN CATATAN';
    } else {
        $keputusan = 'DITOLAK';
    }

    return [
        'aspek' => [
            'character' => ['nilai' => $charScore, 'bobot' => 20, 'skor' => $wChar],
            'capacity' => ['nilai' => $capScore, 'bobot' => 30, 'skor' => $wCap, 'rasio' => $capRatio],
            'capital' => ['nilai' => $capitalScore, 'bobot' => 20, 'skor' => $wCapital, 'rasio' => $capitalRatio],
            'condition' => ['nilai' => $condScore, 'bobot' => 10, 'skor' => $wCond],
            'collateral' => ['nilai' => $collScore, 'bobot' => 20, 'skor' => $wColl, 'rasio' => $collRatio],
        ],
        'weighted_score' => $weightedTotal,
        'keputusan' => $keputusan,
        'capacity_ratio' => $capRatio,
        'capital_ratio' => $capitalRatio,
        'collateral_ratio' => $collRatio,
    ];
}