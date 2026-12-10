<?php
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../helpers/credit_helper.php';
require_once __DIR__ . '/../helpers/repayment_override.php';
require_once __DIR__ . '/../helpers/repayment_snapshot.php';
requireSameRole('analis');

// Type assertion for static analysis — $pdo is guaranteed initialized by functions.php
/** @var PDO $pdo */
// @phpstan-ignore-next-line
if (!isset($pdo) || !($pdo instanceof PDO)) {
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'Database connection error']);
    exit;
}

header('Content-Type: application/json');

// Function stubs for static analysis (actual implementations in repayment_snapshot.php)
if (!function_exists('captureRepaymentParameterSnapshot')) {
    /**
     * Stub for static analysis - actual implementation in helpers/repayment_snapshot.php
     * @param PDO $pdo
     * @param int $id_pengajuan
     * @param string $jenis_kredit
     * @param float $nilai_dasar
     * @param array|null $overrideData
     * @return array
     */
    function captureRepaymentParameterSnapshot(
        PDO $pdo,
        int $id_pengajuan,
        string $jenis_kredit,
        float $nilai_dasar,
        ?array $overrideData = null
    ): array {
        return [];
    }
}

if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
    echo json_encode(['success' => false, 'message' => 'Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.']);
    exit;
}

// Ensure optional columns exist to prevent SQL errors on older schemas.
try {
    $col = $pdo->query("SHOW COLUMNS FROM pengajuan_kredit LIKE 'sk_avalis'")->fetch();
    if (!$col) {
        $pdo->exec("ALTER TABLE pengajuan_kredit ADD COLUMN sk_avalis VARCHAR(255) NULL AFTER jabatan");
    }
    $col = $pdo->query("SHOW COLUMNS FROM pengajuan_kredit LIKE 'pppk_agunan_no_sk'")->fetch();
    if (!$col) {
        $pdo->exec("ALTER TABLE pengajuan_kredit ADD COLUMN pppk_agunan_no_sk VARCHAR(100) NULL AFTER sk_avalis");
    }
    $col = $pdo->query("SHOW COLUMNS FROM pengajuan_kredit LIKE 'file_sk_pppk'")->fetch();
    if (!$col) {
        $pdo->exec("ALTER TABLE pengajuan_kredit ADD COLUMN file_sk_pppk VARCHAR(255) NULL AFTER file_jaminan");
    }
    $col = $pdo->query("SHOW COLUMNS FROM pengajuan_kredit LIKE 'note_analis'")->fetch();
    if (!$col) {
        $pdo->exec("ALTER TABLE pengajuan_kredit ADD COLUMN note_analis TEXT NULL");
    }
    $col = $pdo->query("SHOW COLUMNS FROM jaminan_kendaraan LIKE 'warna'")->fetch();
    if (!$col) {
        $pdo->exec("ALTER TABLE jaminan_kendaraan ADD COLUMN warna VARCHAR(50) NULL");
    }
} catch (Exception $e) {
    // Non-fatal: if DB user lacks ALTER privilege or DB engine/version incompatible,
    // queries below will still throw but original error will be logged. Ignore here.
}

// ============================================================
// INPUT VALIDATION FUNCTIONS
// ============================================================

/**
 * Validate and sanitize text input: trim, limit length, prevent injection
 */
function validateText(mixed $value, int $maxLength = 100, string $fieldName = 'field', bool $allowUpper = true): string
{
    $value = trim((string)$value);
    
    if (strlen($value) > $maxLength) {
        throw new Exception("$fieldName melebihi batas $maxLength karakter (panjang: " . strlen($value) . ")");
    }
    
    // Basic HTML/injection prevention
    $value = htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    
    if ($allowUpper) {
        $value = strtoupper($value);
    }
    
    return $value;
}

/**
 * Validate and sanitize numeric strings
 */
function validateNumber(mixed $value, string $fieldName = 'field'): string
{
    $value = trim((string)$value);
    
    if (!preg_match('/^[0-9]{1,}$/', $value)) {
        throw new Exception("$fieldName harus angka saja");
    }
    
    return $value;
}

/**
 * Validate decimal numbers
 */
function validateDecimal(mixed $value, string $fieldName = 'field'): float
{
    $value = floatval($value);
    
    if ($value < 0) {
        throw new Exception("$fieldName tidak boleh negatif");
    }
    
    return $value;
}

/**
 * Validate date format
 */
function validateDate(mixed $value, string $fieldName = 'field'): ?string
{
    $value = trim((string)$value);
    
    if (empty($value)) {
        return null;
    }
    
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        throw new Exception("$fieldName format harus YYYY-MM-DD");
    }
    
    $date = DateTime::createFromFormat('Y-m-d', $value);
    if (!$date || $date->format('Y-m-d') !== $value) {
        throw new Exception("$fieldName tanggal tidak valid");
    }
    
    return $value;
}

function ensureUniqueNik(PDO $pdo, string $nik, int $excludeId = 0): void
{
    $sql = "SELECT COUNT(*) FROM pengajuan_kredit WHERE nik = ? AND status_pengajuan NOT IN ('selesai', 'ditolak', 'batal')";
    $params = [$nik];
    if ($excludeId > 0) {
        $sql .= " AND id_pengajuan <> ?";
        $params[] = $excludeId;
    }

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $count = (int) $stmt->fetchColumn();

    $maxAllowed = 5;
    if ($count >= $maxAllowed) {
        throw new Exception('NIK ini sudah memiliki ' . $count . ' pengajuan kredit aktif. Maksimal ' . $maxAllowed . ' pengajuan dengan NIK yang sama. Silakan selesaikan atau batalkan salah satu pengajuan terlebih dahulu.');
    }
}

$section = $_POST['section'] ?? '';
$id_pengajuan = intval($_POST['id_pengajuan'] ?? 0);

require_once __DIR__ . '/../includes/checkpoint_helper.php';
$before_snapshot_for_audit = captureAllDbState($pdo, $id_pengajuan);
$current_user_id = $_SESSION['user_id'] ?? 0;
register_shutdown_function('processAuditDiffAndCheckpoint', $pdo, $id_pengajuan, $section, $before_snapshot_for_audit, $current_user_id);

/**
 * Helper: Get SQL condition for editable states (analis can edit these)
 * Includes: draft, revisi (from kabag), ditolak (rejected), diajukan_ulang (resubmit)
 */
function getAnalisEditableCondition() {
    return "status_pengajuan IN ('draft','revisi','ditolak','diajukan_ulang','revisi_diajukan')";
}
const ANALIS_DRAFT_LIKE = "status_pengajuan IN ('draft','revisi','ditolak','diajukan_ulang','revisi_diajukan')";

$jenis_pekerjaan_post = isset($_POST['jenis_pekerjaan']) ? normalizeJenisPekerjaan((string) $_POST['jenis_pekerjaan']) : 'umum';
$allowed_jenis_pekerjaan = ['umum', 'pppk', 'perangkat_desa', 'kpr', 'kretamas', 'cashcolateral'];
if (!in_array($jenis_pekerjaan_post, $allowed_jenis_pekerjaan, true)) {
    $jenis_pekerjaan_post = 'umum';
}

$pegawai_jenis_list = ['pppk', 'perangkat_desa'];
if (in_array($jenis_pekerjaan_post, $pegawai_jenis_list, true)) {
    foreach ([
        'nama_usaha',
        'bidang_usaha',
        'lama_usaha',
        'omset_per_bulan',
        'biaya_bahan_baku',
        'biaya_gaji',
        'biaya_listrik',
        'biaya_air',
        'biaya_sewa',
        'biaya_transportasi',
        'biaya_lainnya',
        'biaya_hidup',
        'cicilan_lain',
        'usaha',
    ] as $_spam_usaha_key) {
        unset($_POST[$_spam_usaha_key]);
    }
}

try {
    switch ($section) {

        // ============================================================
        // SECTION 1: DATA PEMOHON — creates new record (draft)
        // ============================================================
        case 'pemohon':
            // Validation & Normalization
            $nik = trim($_POST['nik'] ?? '');
            if (!preg_match('/^[0-9]{16}$/', $nik)) {
                echo json_encode(['success' => false, 'message' => 'NIK harus 16 digit angka.']);
                exit;
            }
            $hp = trim($_POST['no_hp'] ?? '');
            if (!preg_match('/^[0-9]{10,15}$/', $hp)) {
                echo json_encode(['success' => false, 'message' => 'No HP harus 10-15 digit angka.']);
                exit;
            }
            $nama = strtoupper(preg_replace('/\s+/', ' ', trim($_POST['nama_debitur'] ?? '')));
            if (empty($nama)) {
                echo json_encode(['success' => false, 'message' => 'Nama Debitur wajib diisi.']);
                exit;
            }
            $id_nasabah = strtoupper(trim($_POST['id_nasabah'] ?? ''));
            $cif = strtoupper(trim($_POST['cif'] ?? ''));
            $jenis_kelamin = strtoupper(trim($_POST['jenis_kelamin'] ?? ''));
            if (!in_array($jenis_kelamin, ['L', 'P'], true)) {
                $jenis_kelamin = '';
            }
            $npwp = strtoupper(trim($_POST['npwp'] ?? ''));
            $nib = strtoupper(trim($_POST['nib'] ?? ''));
            $profil_risiko = strtoupper(trim($_POST['profil_risiko'] ?? ''));
            $penghasilan_profil = parseRupiahValue($_POST['penghasilan_profil'] ?? 0);
            $nama_analis = trim((string) ($_POST['nama_analis'] ?? ''));
            $tanggal_analisa_input = trim((string) ($_POST['tanggal_analisa'] ?? ''));
            $tanggal_analisa_val = date('Y-m-d');
            if ($tanggal_analisa_input !== '') {
                try {
                    $tanggal_analisa_val = validateDate($tanggal_analisa_input, 'Tanggal analisa');
                } catch (Exception $e) {
                    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
                    exit;
                }
            }
            $alamat_ktp = strtoupper(preg_replace('/\s+/', ' ', trim($_POST['alamat_ktp'] ?? '')));
            if (empty($alamat_ktp)) {
                echo json_encode(['success' => false, 'message' => 'Alamat sesuai KTP wajib diisi.']);
                exit;
            }

            $tempat_lahir = strtoupper(trim($_POST['tempat_lahir'] ?? ''));
            try {
                $tanggal_lahir = validateDate($_POST['tanggal_lahir'] ?? '', 'Tanggal lahir');
            } catch (Exception $e) {
                echo json_encode(['success' => false, 'message' => $e->getMessage()]);
                exit;
            }
            $pekerjaan = strtoupper(trim($_POST['pekerjaan'] ?? ''));
            $alamat_pekerjaan = strtoupper(trim($_POST['alamat_pekerjaan'] ?? ''));

            $status_kawin = $_POST['status_perkawinan'] ?? 'lajang';
            $pasangan = ($status_kawin == 'menikah') ? strtoupper(preg_replace('/\s+/', ' ', trim($_POST['nama_pasangan'] ?? ''))) : '-';
            $tempat_lahir_pasangan = ($status_kawin == 'menikah') ? strtoupper(trim($_POST['tempat_lahir_pasangan'] ?? '')) : null;
            $tanggal_lahir_pasangan = null;
            if ($status_kawin == 'menikah' && !empty($_POST['tanggal_lahir_pasangan'])) {
                try {
                    $tanggal_lahir_pasangan = validateDate($_POST['tanggal_lahir_pasangan'], 'Tanggal lahir pasangan');
                } catch (Exception $e) {
                    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
                    exit;
                }
            }
            $pekerjaan_pasangan = ($status_kawin == 'menikah') ? strtoupper(trim($_POST['pekerjaan_pasangan'] ?? '')) : null;
            $alamat_pekerjaan_pasangan = ($status_kawin == 'menikah') ? strtoupper(trim($_POST['alamat_pekerjaan_pasangan'] ?? '')) : null;

            $dukuh = strtoupper(trim($_POST['dukuh'] ?? ''));
            $desa = strtoupper(trim($_POST['desa'] ?? ''));
            $kecamatan = strtoupper(trim($_POST['kecamatan'] ?? ''));
            $kota_kabupaten = strtoupper(trim($_POST['kota_kabupaten'] ?? ''));
            $kode_pos = trim($_POST['kode_pos'] ?? '');
            $alamat_dom = strtoupper(preg_replace('/\s+/', ' ', trim($_POST['alamat_domisili'] ?? '')));
            if (empty($alamat_dom))
                $alamat_dom = '-';
            $jumlah_tanggungan = intval($_POST['jumlah_tanggungan'] ?? 0);
            $nama_ibu_kandung = strtoupper(trim($_POST['nama_ibu_kandung'] ?? ''));

            $nama_instansi = strtoupper(trim($_POST['nama_instansi'] ?? ''));
            $alamat_instansi = strtoupper(trim($_POST['alamat_instansi'] ?? ''));
            $telepon_kantor = trim($_POST['telepon_kantor'] ?? '');
            $departemen_bagian = strtoupper(trim($_POST['departemen_bagian'] ?? ''));
            $jabatan = strtoupper(trim($_POST['jabatan'] ?? ''));
            $sk_avalis = strtoupper(trim($_POST['sk_avalis'] ?? ''));

            $pinjaman_ke = intval($_POST['pinjaman_ke'] ?? 1);
            if ($pinjaman_ke < 1) {
                $pinjaman_ke = 1;
            }

            // Handle file upload
            $file_pendukung = '';
            if (isset($_FILES['file_pendukung'])) {
                if ($_FILES['file_pendukung']['error'] == UPLOAD_ERR_OK) {
                    $uploadDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR;
                    if (!is_dir($uploadDir)) {
                        mkdir($uploadDir, 0755, true);
                    }
                $ext = strtolower(pathinfo($_FILES['file_pendukung']['name'], PATHINFO_EXTENSION));
                $allowedPendukung = ['jpg', 'jpeg', 'png', 'webp', 'pdf'];
                if (!in_array($ext, $allowedPendukung, true)) {
                    echo json_encode(['success' => false, 'message' => 'Format file pendukung harus JPG, PNG, WEBP, atau PDF.']);
                    exit;
                }
                $mimeErr = bankKreditVerifyUploadMime($_FILES['file_pendukung']['tmp_name'], $_FILES['file_pendukung']['name']);
                if ($mimeErr !== null) {
                    echo json_encode(['success' => false, 'message' => $mimeErr]);
                    exit;
                }
                $newFileName = uniqid('file_pendukung_') . '.' . $ext;
                if (!move_uploaded_file($_FILES['file_pendukung']['tmp_name'], $uploadDir . $newFileName)) {
                    $errInfo = error_get_last();
                    echo json_encode(['success' => false, 'message' => 'Gagal menyimpan file pendukung. Error: ' . json_encode($errInfo) . ' | uploadDir: ' . $uploadDir]);
                    exit;
                }
                $file_pendukung = $newFileName;
                } elseif ($_FILES['file_pendukung']['error'] != UPLOAD_ERR_NO_FILE) {
                    $upload_errors = [
                        UPLOAD_ERR_INI_SIZE => 'Ukuran file melebihi batas upload_max_filesize di php.ini',
                        UPLOAD_ERR_FORM_SIZE => 'Ukuran file melebihi batas MAX_FILE_SIZE di form HTML',
                        UPLOAD_ERR_PARTIAL => 'File hanya terupload sebagian',
                        UPLOAD_ERR_NO_TMP_DIR => 'Folder temporary tidak ditemukan (missing a temporary folder)',
                        UPLOAD_ERR_CANT_WRITE => 'Gagal menulis file ke disk',
                        UPLOAD_ERR_EXTENSION => 'Upload dihentikan oleh extension PHP'
                    ];
                    $errCode = $_FILES['file_pendukung']['error'];
                    $errMsg = $upload_errors[$errCode] ?? 'Unknown upload error code: ' . $errCode;
                    echo json_encode(['success' => false, 'message' => 'Gagal upload file pendukung: ' . $errMsg]);
                    exit;
                }
            }

            try {
                $pdo->beginTransaction();

                if ($id_pengajuan > 0) {
                    // Pastikan NIK tidak melebihi kuota aktif 5 pengajuan sebelum update.
                    try {
                        ensureUniqueNik($pdo, $nik, $id_pengajuan);
                    } catch (Exception $ex) {
                        echo json_encode(['success' => false, 'message' => $ex->getMessage()]);
                        exit;
                    }

                    // Cek apakah sudah terikat akad / status disetujui, jika ya skip pinjaman_ke
                    $stmt_check = $pdo->prepare("SELECT status_pengajuan FROM pengajuan_kredit WHERE id_pengajuan = ?");
                    $stmt_check->execute([$id_pengajuan]);
                    $curr_status = $stmt_check->fetchColumn();

                    $sql = "UPDATE pengajuan_kredit SET 
                            nama_debitur=?, id_nasabah=?, cif=?, jenis_kelamin=?, nik=?, npwp=?, tempat_lahir=?, tanggal_lahir=?, pekerjaan=?, alamat_pekerjaan=?,
                            status_perkawinan=?, nama_pasangan=?, tempat_lahir_pasangan=?, tanggal_lahir_pasangan=?, pekerjaan_pasangan=?, alamat_pekerjaan_pasangan=?,
                            alamat_ktp=?, dukuh=?, desa=?, kecamatan=?, kota_kabupaten=?, kode_pos=?, alamat_domisili=?, no_hp=?, jumlah_tanggungan=?, nama_ibu_kandung=?,
                            nib=?, profil_risiko=?, penghasilan_profil=?, nama_analis=?";
                            
                    $params = [
                        $nama, $id_nasabah, $cif, $jenis_kelamin, $nik, $npwp, $tempat_lahir, $tanggal_lahir, $pekerjaan, $alamat_pekerjaan,
                        $status_kawin, $pasangan, $tempat_lahir_pasangan, $tanggal_lahir_pasangan, $pekerjaan_pasangan, $alamat_pekerjaan_pasangan,
                        $alamat_ktp, $dukuh, $desa, $kecamatan, $kota_kabupaten, $kode_pos, $alamat_dom, $hp, $jumlah_tanggungan, $nama_ibu_kandung,
                        $nib, $profil_risiko, $penghasilan_profil, $nama_analis
                    ];

                    // Hanya update field instansi/jabatan jika bukan pppk atau perangkat_desa
                    if (!in_array($jenis_pekerjaan_post, ['pppk', 'perangkat_desa'], true)) {
                        $sql .= ", nama_instansi=?, alamat_instansi=?, telepon_kantor=?, departemen_bagian=?, jabatan=?, sk_avalis=?";
                        $params = array_merge($params, [
                            $nama_instansi, $alamat_instansi, $telepon_kantor, $departemen_bagian, $jabatan, $sk_avalis
                        ]);
                    }

                    if (in_array($curr_status, ['draft', 'revisi', 'ditolak'], true)) {
                        $sql .= ", pinjaman_ke=?";
                        $params[] = $pinjaman_ke;
                    }

                    $sql .= ", jenis_pekerjaan=?";
                    $params[] = $jenis_pekerjaan_post;

                    if ($file_pendukung) {
                        $stmtOldFp = $pdo->prepare("SELECT file_pendukung FROM pengajuan_kredit WHERE id_pengajuan=?");
                        $stmtOldFp->execute([$id_pengajuan]);
                        $oldFp = trim((string) ($stmtOldFp->fetchColumn() ?? ''));
                        $mergedFp = $oldFp !== '' ? ($oldFp . '|' . $file_pendukung) : $file_pendukung;
                        $sql .= ", file_pendukung=?";
                        $params[] = $mergedFp;
                    }

                    $sql .= " WHERE id_pengajuan=?";
                    $params[] = $id_pengajuan;

                    $stmt = $pdo->prepare($sql);
                    $stmt->execute($params);

                    if ($tanggal_analisa_input !== '') {
                        $pdo->prepare("UPDATE pengajuan_kredit SET tanggal_analisa = ? WHERE id_pengajuan = ?")
                            ->execute([$tanggal_analisa_val, $id_pengajuan]);
                    } else {
                        $pdo->prepare("UPDATE pengajuan_kredit SET tanggal_analisa = COALESCE(tanggal_analisa, ?) WHERE id_pengajuan = ?")
                            ->execute([$tanggal_analisa_val, $id_pengajuan]);
                    }

                    // 📋 Audit log
                    log_activity($pdo, $_SESSION['user_id'] ?? 0, "Memperbarui Data Pemohon (ID Pengajuan: $id_pengajuan)");

                    $pdo->commit();
                    echo json_encode(['success' => true, 'message' => 'Data pemohon berhasil diperbarui', 'id_pengajuan' => $id_pengajuan]);
                }
                else {
                    // Cek NIK sudah unique sebelum INSERT
                    try {
                        ensureUniqueNik($pdo, $nik);
                    } catch (Exception $ex) {
                        echo json_encode(['success' => false, 'message' => $ex->getMessage()]);
                        exit;
                    }
                    
                    // INSERT new draft
                    $sql = "INSERT INTO pengajuan_kredit 
                        (nama_debitur, id_nasabah, cif, jenis_kelamin, nik, npwp, tempat_lahir, tanggal_lahir, pekerjaan, alamat_pekerjaan,
                         status_perkawinan, nama_pasangan, tempat_lahir_pasangan, tanggal_lahir_pasangan, pekerjaan_pasangan, alamat_pekerjaan_pasangan,
                         alamat_ktp, dukuh, desa, kecamatan, kota_kabupaten, kode_pos, alamat_domisili, no_hp, jumlah_tanggungan, nama_ibu_kandung,
                         nib, profil_risiko, penghasilan_profil, nama_analis,
                         nama_instansi, alamat_instansi, telepon_kantor, departemen_bagian, jabatan, sk_avalis, pinjaman_ke, jenis_pekerjaan,
                         tanggal_analisa,
                         file_pendukung, nama_usaha, bidang_usaha, lama_usaha, omset_per_bulan, biaya_operasional, laba_bersih, repayment_capacity,
                         jumlah_kredit, jangka_waktu, tujuan_kredit, jenis_kredit, jenis_jaminan, status_pengajuan, input_by) 
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?,
                                ?, ?, ?, ?, ?, ?,
                                ?, ?, ?, ?, ?, ?, ?, ?, ?, ?,
                                ?, ?, ?, ?,
                                ?, ?, ?, ?, ?, ?, ?, ?,
                                ?,
                                ?, '', '', '', 0, 0, 0, 0,
                                0, 0, '', 'KMK', 'tanah_bangunan', 'draft', ?)";
                    $params = [
                        $nama,
                        $id_nasabah,
                        $cif,
                        $jenis_kelamin,
                        $nik,
                        $npwp,
                        $tempat_lahir,
                        $tanggal_lahir,
                        $pekerjaan,
                        $alamat_pekerjaan,
                        $status_kawin,
                        $pasangan,
                        $tempat_lahir_pasangan,
                        $tanggal_lahir_pasangan,
                        $pekerjaan_pasangan,
                        $alamat_pekerjaan_pasangan,
                        $alamat_ktp,
                        $dukuh,
                        $desa,
                        $kecamatan,
                        $kota_kabupaten,
                        $kode_pos,
                        $alamat_dom,
                        $hp,
                        $jumlah_tanggungan,
                        $nama_ibu_kandung,
                        $nib,
                        $profil_risiko,
                        $penghasilan_profil,
                        $nama_analis,
                        $nama_instansi,
                        $alamat_instansi,
                        $telepon_kantor,
                        $departemen_bagian,
                        $jabatan,
                        $sk_avalis,
                        $pinjaman_ke,
                        $jenis_pekerjaan_post,
                        $tanggal_analisa_val,
                        $file_pendukung,
                        $_SESSION['user_id']
                    ];
                    $stmt = $pdo->prepare($sql);
                    $stmt->execute($params);
                    $id_pengajuan = $pdo->lastInsertId();

                    // 📋 Audit log
                    log_activity($pdo, $_SESSION['user_id'] ?? 0, "Membuat Data Pemohon Baru (ID Pengajuan: $id_pengajuan)");

                    $pdo->commit();
                    echo json_encode(['success' => true, 'message' => 'Data pemohon berhasil disimpan', 'id_pengajuan' => $id_pengajuan]);
                }
            }
            catch (Exception $ex) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                // Log the error for debugging
                logError('save_section pemohon error', [
                    'message' => $ex->getMessage(),
                    'code' => $ex->getCode(),
                    'line' => $ex->getLine(),
                    'user_id' => $_SESSION['user_id'] ?? null,
                    'post_keys' => array_keys($_POST)
                ]);
                echo json_encode(['success' => false, 'message' => 'Gagal menyimpan: ' . $ex->getMessage()]);
            }
            break;

        // ============================================================
        // SECTION: PENGHASILAN PEGAWAI (PPPK / PERANGKAT DESA)
        // Memetakan ke kolom pengajuan_kredit (tanpa tab usaha di form).
        // ============================================================
        case 'penghasilan_pegawai':
            if ($id_pengajuan <= 0) {
                echo json_encode(['success' => false, 'message' => 'Simpan Data Pemohon terlebih dahulu!']);
                exit;
            }
            if (!in_array($jenis_pekerjaan_post, $pegawai_jenis_list, true)) {
                echo json_encode(['success' => false, 'message' => 'Tab penghasilan ini hanya untuk PPPK atau Perangkat Desa.']);
                exit;
            }

            $angsuran_diajukan = parseRupiahValue($_POST['angsuran_diajukan'] ?? 0);
            if ($angsuran_diajukan < 0) {
                $angsuran_diajukan = 0;
            }
            $status_kelayakan = '';
            $rpc = 0.0;
            $net_cashflow = 0.0;

            if ($jenis_pekerjaan_post === 'pppk') {
                // --- Tanggal perjanjian (form baru) ---
                $tgl_awal  = trim($_POST['pppk_tgl_awal'] ?? '');
                $tgl_akhir = trim($_POST['pppk_tgl_akhir'] ?? '');

                // Fallback ke field lama jika form baru kosong (backward compat)
                if ($tgl_awal === '') {
                    $tgl_awal = strtoupper(trim($_POST['pppk_masa_kontrak'] ?? '-'));
                }
                if ($tgl_akhir === '') {
                    $tgl_akhir = strtoupper(trim($_POST['pppk_sisa_kontrak'] ?? '-'));
                }

                // Hitung sisa masa kerja server-side jika format tanggal valid
                $sisa_bulan_server = intval($_POST['pppk_sisa_kerja_bulan'] ?? 0);
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $tgl_akhir)) {
                    $today = new DateTime('today');
                    $akhir = DateTime::createFromFormat('Y-m-d', $tgl_akhir);
                    if ($akhir && $akhir > $today) {
                        $diff = $today->diff($akhir);
                        $sisa_bulan_server = ($diff->y * 12) + $diff->m;
                    }
                }

                $gaji_pp    = parseRupiahValue($_POST['pppk_gaji'] ?? 0);
                $biaya_hidup = parseRupiahValue($_POST['pppk_biaya_hidup'] ?? 0);

                // --- Angsuran Bank Wonosobo (array dinamis, form baru) ---
                $angsuran_nominal_arr = $_POST['pppk_angsuran_nominal'] ?? [];
                if (is_array($angsuran_nominal_arr) && count($angsuran_nominal_arr) > 0) {
                    $cic = 0;
                    foreach ($angsuran_nominal_arr as $v) {
                        $cic += parseRupiahValue($v);
                    }
                } else {
                    // Fallback: pppk_total_angsuran dari hidden field, atau field lama
                    $cic = parseRupiahValue($_POST['pppk_total_angsuran'] ?? $_POST['pppk_angsuran_lain'] ?? 0);
                }

                // Repayment Capacity dari master parameter (dasar + persen per jenis kredit)
                $biaya_operasional = 0.0;
                $laba = $gaji_pp;
                $total_pengeluaran = $biaya_hidup + $cic;
                $net_cashflow = $laba - $total_pengeluaran;

                // === START LOGIKA REVISI FINANSIAL ===
                $is_revisi_unlock = false;
                $rpc_lama = 0.0;
                if ($id_pengajuan > 0) {
                    $stmtO = $pdo->prepare("SELECT status_pengajuan, laba_bersih, biaya_hidup, cicilan_lain, repayment_capacity_dihitung, repayment_capacity FROM pengajuan_kredit WHERE id_pengajuan = ?");
                    $stmtO->execute([$id_pengajuan]);
                    $old = $stmtO->fetch(PDO::FETCH_ASSOC);

                    if ($old && $old['status_pengajuan'] === 'revisi') {
                        if ((float)$old['laba_bersih'] !== (float)$laba || (float)$old['biaya_hidup'] !== (float)$biaya_hidup || (float)$old['cicilan_lain'] !== (float)$cic) {
                            $rpc_lama = (float)($old['repayment_capacity_dihitung'] ?? $old['repayment_capacity'] ?? 0);
                            $pdo->prepare("UPDATE pengajuan_kredit SET id_parameter_repayment = NULL, tanggal_analisa = ? WHERE id_pengajuan = ?")
                                ->execute([date('Y-m-d'), $id_pengajuan]);
                            $is_revisi_unlock = true;
                        }
                    }
                }
                // === END LOGIKA REVISI FINANSIAL ===

                $repaymentResult = persistRepaymentCalculationForPengajuan($pdo, $id_pengajuan, 'pppk', [
                    'net_cashflow' => $net_cashflow,
                    'gaji_bersih' => $gaji_pp,
                    'pendapatan' => $gaji_pp,
                    'laba_bersih' => $laba,
                ]);
                $rpc = $repaymentResult['rpc'];
                $rpc_dihitung = $repaymentResult['rpc_dihitung'];
                $id_param_repayment = $repaymentResult['id_parameter'];
                $snapshot_json = $repaymentResult['snapshot_json'];

                // STEP 9: Capture repayment parameter snapshot
                $snapshotResult = captureRepaymentParameterSnapshot($pdo, $id_pengajuan, 'pppk', $gaji_pp, [
                    'override_aktif' => (int)($overrideData['override_aktif'] ?? 0),
                    'override_by' => (int)($overrideData['override_by'] ?? 0),
                    'override_alasan' => $overrideData['override_alasan'] ?? null,
                ]);
                if ($snapshotResult['success']) {
                    // Snapshot captured successfully
                    logError('repayment_snapshot_pppk', ['id_snapshot' => $snapshotResult['id_snapshot'], 'rpc' => $rpc]);
                }

                $pppk_no_sk = normalizeNoSkValue($_POST['pppk_no_sk'] ?? '');
                try {
                    ensurePegawaiNoSkQuota($pdo, [$pppk_no_sk], $id_pengajuan, 5, $jenis_pekerjaan_post);
                } catch (Exception $e) {
                    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
                    exit;
                }
                if ($pppk_no_sk !== '' && !is_unique_no_sk($pdo, $pppk_no_sk, $id_pengajuan, $jenis_pekerjaan_post)) {
                    echo json_encode(['success' => false, 'message' => '❌ No SK Jaminan sudah digunakan pada pengajuan lain untuk jenis ' . strtoupper($jenis_pekerjaan_post) . '. Silakan gunakan No SK yang berbeda.']);
                    exit;
                }

                // Klasifikasi repayment quality
                $klasifikasi_rpc = klasifikasi_repayment($rpc, $gaji_pp);

                // Tentukan status kelayakan
                if ($angsuran_diajukan > 0) {
                    $status_kelayakan = ($rpc >= $angsuran_diajukan) ? 'LAYAK' : 'TIDAK LAYAK';
                } else {
                    $status_kelayakan = '';
                }

                $stmt = $pdo->prepare("UPDATE pengajuan_kredit SET 
                    nama_usaha=?, departemen_bagian=?, lama_usaha=?,
                    omset_per_bulan=?, biaya_bahan_baku=0, biaya_gaji=0, biaya_listrik=0, biaya_air=0, biaya_sewa=0, biaya_transportasi=0, biaya_lainnya=0,
                    biaya_operasional=?, laba_bersih=?, penyusutan=0, cashflow_usaha=?,
                    biaya_hidup=?, cicilan_lain=?, total_pengeluaran_tetap=?,
                    net_cashflow=?, repayment_capacity=?, repayment_capacity_dihitung=?, id_parameter_repayment=?, repayment_parameter_snapshot=?, angsuran_diajukan=?, status_kelayakan=?,
                    bidang_usaha=?, sk_avalis=?, pppk_agunan_no_sk=?
                    WHERE id_pengajuan=? AND " . getAnalisEditableCondition());

                $execParams = [
                    'PPPK', $tgl_akhir, $tgl_awal,
                    $gaji_pp,
                    $biaya_operasional, $laba, $laba,
                    $biaya_hidup, $cic, $total_pengeluaran,
                    $net_cashflow, $rpc, $rpc_dihitung, $id_param_repayment, $snapshot_json, $angsuran_diajukan, $status_kelayakan,
                    $pppk_no_sk, '', ''
                ];
                $execParams[] = $id_pengajuan;
                $stmt->execute($execParams);
            }
            else { // perangkat_desa
                $jabatan = strtoupper(preg_replace('/\s+/', ' ', trim($_POST['desk_jabatan'] ?? '')));
                $sk_d = strtoupper(preg_replace('/\s+/', ' ', trim($_POST['desk_jaminan'] ?? '')));
                if ($jabatan === '') {
                    echo json_encode(['success' => false, 'message' => 'Jabatan wajib diisi.']);
                    exit;
                }

                $tgl_mulai = trim($_POST['desk_tgl_mulai'] ?? '');
                $tgl_akhir = trim($_POST['desk_tgl_akhir'] ?? '');

                if ($tgl_mulai === '' || $tgl_akhir === '') {
                    echo json_encode(['success' => false, 'message' => 'Tanggal mulai dan tanggal akhir jabatan wajib diisi.']);
                    exit;
                }

                $tetap = parseRupiahValue($_POST['desk_penghasilan_tetap'] ?? '0');
                $tambahan = parseRupiahValue($_POST['desk_tambahan_penghasilan'] ?? '0');
                $omset_total = $tetap + $tambahan;

                $biaya_hidup = parseRupiahValue($_POST['desk_biaya_hidup'] ?? '0');

                $angsuran_nominal_arr = $_POST['desk_angsuran_nominal'] ?? [];
                if (is_array($angsuran_nominal_arr) && count($angsuran_nominal_arr) > 0) {
                    $cic = 0;
                    foreach ($angsuran_nominal_arr as $v) {
                        $cic += parseRupiahValue($v);
                    }
                } else {
                    $cic = parseRupiahValue($_POST['desk_total_angsuran'] ?? $_POST['desk_angsuran_lain'] ?? '0');
                }

                $laba = $omset_total;
                $total_pengeluaran = $biaya_hidup + $cic;
                $net_cashflow = $laba - $total_pengeluaran;

                $is_revisi_unlock = false;
                $rpc_lama = 0.0;
                if ($id_pengajuan > 0) {
                    $stmtO = $pdo->prepare("SELECT status_pengajuan, laba_bersih, biaya_hidup, cicilan_lain, repayment_capacity_dihitung, repayment_capacity FROM pengajuan_kredit WHERE id_pengajuan = ?");
                    $stmtO->execute([$id_pengajuan]);
                    $old = $stmtO->fetch(PDO::FETCH_ASSOC);

                    if ($old && $old['status_pengajuan'] === 'revisi') {
                        if ((float)$old['laba_bersih'] !== (float)$laba || (float)$old['biaya_hidup'] !== (float)$biaya_hidup || (float)$old['cicilan_lain'] !== (float)$cic) {
                            $rpc_lama = (float)($old['repayment_capacity_dihitung'] ?? $old['repayment_capacity'] ?? 0);
                            $pdo->prepare("UPDATE pengajuan_kredit SET id_parameter_repayment = NULL, tanggal_analisa = ? WHERE id_pengajuan = ?")
                                ->execute([date('Y-m-d'), $id_pengajuan]);
                            $is_revisi_unlock = true;
                        }
                    }
                }

                $repaymentResult = persistRepaymentCalculationForPengajuan($pdo, $id_pengajuan, 'perangkat_desa', [
                    'net_cashflow' => $net_cashflow,
                    'gaji_bersih' => $tetap + $tambahan,
                    'pendapatan' => $tetap + $tambahan,
                    'laba_bersih' => $laba,
                ]);
                $rpc = $repaymentResult['rpc'];
                $rpc_dihitung = $repaymentResult['rpc_dihitung'];
                $id_param_repayment = $repaymentResult['id_parameter'];
                $snapshot_json = $repaymentResult['snapshot_json'];

                $snapshotResult = captureRepaymentParameterSnapshot($pdo, $id_pengajuan, 'perangkat_desa', $tetap + $tambahan, [
                    'override_aktif' => (int)($overrideData['override_aktif'] ?? 0),
                    'override_by' => (int)($overrideData['override_by'] ?? 0),
                    'override_alasan' => $overrideData['override_alasan'] ?? null,
                ]);
                if ($snapshotResult['success']) {
                    // Snapshot captured successfully
                    logError('repayment_snapshot_perangkat_desa', ['id_snapshot' => $snapshotResult['id_snapshot'], 'rpc' => $rpc]);
                }

                if ($angsuran_diajukan > 0) {
                    $status_kelayakan = ($rpc >= $angsuran_diajukan) ? 'LAYAK' : 'TIDAK LAYAK';
                } else {
                    $status_kelayakan = '';
                }

                $sk_d = normalizeNoSkValue($_POST['desk_jaminan'] ?? '');
                try {
                    ensurePegawaiNoSkQuota($pdo, [$sk_d], $id_pengajuan, 5, $jenis_pekerjaan_post);
                } catch (Exception $e) {
                    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
                    exit;
                }
                if ($sk_d !== '' && !is_unique_no_sk($pdo, $sk_d, $id_pengajuan, $jenis_pekerjaan_post)) {
                    echo json_encode(['success' => false, 'message' => '❌ No SK Jaminan sudah digunakan pada pengajuan lain untuk jenis ' . strtoupper($jenis_pekerjaan_post) . '. Silakan gunakan No SK yang berbeda.']);
                    exit;
                }

                $nama_usaha_desa = 'PERANGKAT DESA' . ($jabatan !== '' ? ' - ' . $jabatan : '');
                $stmt = $pdo->prepare("UPDATE pengajuan_kredit SET 
                    jabatan=?, pekerjaan=?,
                    nama_usaha=?, bidang_usaha=?, lama_usaha=?, departemen_bagian=?,
                    omset_per_bulan=?, biaya_bahan_baku=0, biaya_gaji=0, biaya_listrik=0, biaya_air=0, biaya_sewa=0, biaya_transportasi=0, biaya_lainnya=0,
                    biaya_operasional=0, laba_bersih=?, penyusutan=0, cashflow_usaha=?,
                    biaya_hidup=?, cicilan_lain=?, total_pengeluaran_tetap=?,
                    net_cashflow=?, repayment_capacity=?, repayment_capacity_dihitung=?, id_parameter_repayment=?, repayment_parameter_snapshot=?, angsuran_diajukan=?, status_kelayakan=?,
                    sk_avalis=?, pppk_agunan_no_sk=?
                    WHERE id_pengajuan=? AND " . getAnalisEditableCondition());

                $execParams = [
                    $jabatan,
                    'PERANGKAT DESA',
                    $nama_usaha_desa,
                    $sk_d,
                    $tgl_mulai, $tgl_akhir,
                    $omset_total,
                    $laba,
                    $tambahan,
                    $biaya_hidup,
                    $cic,
                    $total_pengeluaran,
                    $net_cashflow,
                    $rpc,
                    $rpc_dihitung,
                    $id_param_repayment,
                    $snapshot_json,
                    $angsuran_diajukan,
                    $status_kelayakan,
                    '',
                    ''
                ];
                $execParams[] = $id_pengajuan;
                $stmt->execute($execParams);
            }
            break;

        // ============================================================
        // SECTION: JAMINAN PPPK
        // ============================================================
        case 'jaminan_pegawai':
            if ($id_pengajuan <= 0) {
                echo json_encode(['success' => false, 'message' => 'Simpan Data Pemohon terlebih dahulu!']);
                exit;
            }

            $sk_avalis = strtoupper(preg_replace('/\s+/', ' ', trim($_POST['jaminan_sk_avalis'] ?? '')));
            $agunan_no_sk = strtoupper(trim($_POST['jaminan_no_sk_agunan'] ?? ''));

            // Upload File SK Jaminan
            $file_sk_saved = null;
            if (isset($_FILES['jaminan_file_sk']) && $_FILES['jaminan_file_sk']['error'] === UPLOAD_ERR_OK) {
                $uploadDir = __DIR__ . '/../assets/uploads/';
                if (!is_dir($uploadDir)) { mkdir($uploadDir, 0755, true); }

                $skFile = $_FILES['jaminan_file_sk'];
                if ($skFile['size'] > 2 * 1024 * 1024) {
                    echo json_encode(['success' => false, 'message' => 'File SK terlalu besar. Maksimal 2MB.']);
                    exit;
                }
                $ext = strtolower(pathinfo($skFile['name'], PATHINFO_EXTENSION));
                if (!in_array($ext, ['pdf', 'jpg', 'jpeg', 'png'])) {
                    echo json_encode(['success' => false, 'message' => 'Format file SK tidak didukung. Gunakan PDF, JPG, atau PNG.']);
                    exit;
                }
                $newName = 'sk_jaminan_' . $id_pengajuan . '_' . time() . '.' . $ext;
                if (move_uploaded_file($skFile['tmp_name'], $uploadDir . $newName)) {
                    $file_sk_saved = $newName;
                }
            }

            $fileSkSql = $file_sk_saved !== null ? ', file_sk_pppk=?' : '';

            if ($jenis_pekerjaan_post === 'perangkat_desa') {
                $stmt = $pdo->prepare("UPDATE pengajuan_kredit SET 
                    sk_avalis=?, pppk_agunan_no_sk=?" . $fileSkSql . "
                    WHERE id_pengajuan=? AND " . getAnalisEditableCondition());

                $execParams = [$sk_avalis, $agunan_no_sk];
                if ($file_sk_saved !== null) { $execParams[] = $file_sk_saved; }
                $execParams[] = $id_pengajuan;
                $stmt->execute($execParams);

                log_activity($pdo, $_SESSION['user_id'] ?? 0, "Menyimpan Data SK/Avalis Perangkat Desa (ID Pengajuan: $id_pengajuan)");
                echo json_encode(['success' => true, 'message' => 'Data SK / Avalis berhasil disimpan!', 'id_pengajuan' => $id_pengajuan]);
                break;
            }

            $bidang_usaha = strtoupper(preg_replace('/\s+/', ' ', trim($_POST['jaminan_bidang_usaha'] ?? '')));

            try {
                ensurePegawaiNoSkQuota($pdo, [$bidang_usaha], $id_pengajuan, 5, $jenis_pekerjaan_post);
            } catch (Exception $e) {
                echo json_encode(['success' => false, 'message' => $e->getMessage()]);
                exit;
            }

            if ($bidang_usaha !== '' && !is_unique_no_sk($pdo, $bidang_usaha, $id_pengajuan, $jenis_pekerjaan_post)) {
                echo json_encode(['success' => false, 'message' => '❌ No SK Jaminan sudah digunakan pada pengajuan lain untuk jenis ' . strtoupper($jenis_pekerjaan_post) . '. Silakan gunakan No SK yang berbeda.']);
                exit;
            }

            $stmt = $pdo->prepare("UPDATE pengajuan_kredit SET 
                bidang_usaha=?, sk_avalis=?, pppk_agunan_no_sk=?" . $fileSkSql . "
                WHERE id_pengajuan=? AND " . getAnalisEditableCondition());
                
            $execParams = [$bidang_usaha, $sk_avalis, $agunan_no_sk];
            if ($file_sk_saved !== null) { $execParams[] = $file_sk_saved; }
            $execParams[] = $id_pengajuan;
            $stmt->execute($execParams);

            log_activity($pdo, $_SESSION['user_id'] ?? 0, "Menyimpan Data Jaminan PPPK (ID Pengajuan: $id_pengajuan)");
            echo json_encode(['success' => true, 'message' => 'Data jaminan berhasil disimpan!', 'id_pengajuan' => $id_pengajuan]);
            break;

        // ============================================================
        // SECTION 2: DATA USAHA & ANALISA KEMAMPUAN BAYAR
        // ============================================================
        case 'usaha':
            if ($id_pengajuan <= 0) {
                echo json_encode(['success' => false, 'message' => 'Simpan Data Pemohon terlebih dahulu!']);
                exit;
            }
            if (in_array($jenis_pekerjaan_post, $pegawai_jenis_list, true)) {
                echo json_encode(['success' => false, 'message' => 'Jenis pekerjaan ini tidak memakai data usaha. Isi tab Penghasilan.']);
                exit;
            }

            // A. Data Usaha
            $usaha = strtoupper(trim($_POST['nama_usaha'] ?? '-'));
            $alamat_usaha = strtoupper(trim($_POST['alamat_usaha'] ?? ''));
            $bidang = strtoupper(trim($_POST['bidang_usaha'] ?? '-'));
            $lama = strtoupper(trim($_POST['lama_usaha'] ?? '-'));
            $status_kepemilikan_usaha = strtoupper(trim($_POST['status_kepemilikan_usaha'] ?? ''));

            // B. Omzet & Pendapatan Lain
            $omset = parseRupiahValue($_POST['omset_per_bulan'] ?? 0);
            $pendapatan_lain = parseRupiahValue($_POST['pendapatan_lain'] ?? 0);
            if ($omset < 0) $omset = 0;
            if ($pendapatan_lain < 0) $pendapatan_lain = 0;

            // C. Rincian Biaya Usaha
            $b_bahan_baku = parseRupiahValue($_POST['biaya_bahan_baku'] ?? 0);
            $b_gaji = parseRupiahValue($_POST['biaya_gaji'] ?? 0);
            $b_operasional_usaha = parseRupiahValue($_POST['biaya_operasional_usaha'] ?? 0);
            $b_listrik = parseRupiahValue($_POST['biaya_listrik'] ?? 0);
            $b_air = parseRupiahValue($_POST['biaya_air'] ?? 0);
            $b_sewa = parseRupiahValue($_POST['biaya_sewa'] ?? 0);
            $b_transportasi = parseRupiahValue($_POST['biaya_transportasi'] ?? 0);
            $b_lainnya = parseRupiahValue($_POST['biaya_lainnya'] ?? 0);
            $total_biaya = $b_bahan_baku + $b_gaji + $b_operasional_usaha + $b_listrik + $b_air + $b_sewa + $b_transportasi + $b_lainnya;

            // D. Keuntungan Bersih Usaha = (Omzet + Pendapatan Lain) - Total Biaya Usaha
            $laba = ($omset + $pendapatan_lain) - $total_biaya;

            // E. Pengeluaran Rutin Debitur (terperinci + kompatibel dengan biaya_hidup)
            $peng_rt = parseRupiahValue($_POST['pengeluaran_rumah_tangga'] ?? 0);
            $peng_listrik_air = parseRupiahValue($_POST['pengeluaran_listrik_air'] ?? 0);
            $peng_sosial = parseRupiahValue($_POST['pengeluaran_sosial_lain'] ?? 0);
            $angsuran_bawon_existing = parseRupiahValue($_POST['angsuran_bank_wonosobo_existing'] ?? 0);
            $biaya_hidup_post = parseRupiahValue($_POST['biaya_hidup'] ?? 0);
            $biaya_hidup = ($peng_rt + $peng_listrik_air + $peng_sosial) > 0
                ? ($peng_rt + $peng_listrik_air + $peng_sosial)
                : $biaya_hidup_post;
            $cic = parseRupiahValue($_POST['cicilan_lain'] ?? 0);
            $total_pengeluaran = $biaya_hidup + $cic + $angsuran_bawon_existing;

            // F. Pendapatan Bersih (Laba Usaha - Total Pengeluaran Rutin)
            $net_cashflow = $laba - $total_pengeluaran;

            // === START LOGIKA REVISI FINANSIAL ===
            $is_revisi_unlock = false;
            $rpc_lama = 0.0;
            if ($id_pengajuan > 0) {
                $stmtO = $pdo->prepare("SELECT status_pengajuan, laba_bersih, biaya_hidup, cicilan_lain, repayment_capacity_dihitung, repayment_capacity FROM pengajuan_kredit WHERE id_pengajuan = ?");
                $stmtO->execute([$id_pengajuan]);
                $old = $stmtO->fetch(PDO::FETCH_ASSOC);

                if ($old && $old['status_pengajuan'] === 'revisi') {
                    if ((float)$old['laba_bersih'] !== (float)$laba || (float)$old['biaya_hidup'] !== (float)$biaya_hidup || (float)$old['cicilan_lain'] !== (float)$cic) {
                        $rpc_lama = (float)($old['repayment_capacity_dihitung'] ?? $old['repayment_capacity'] ?? 0);
                        $pdo->prepare("UPDATE pengajuan_kredit SET id_parameter_repayment = NULL, tanggal_analisa = ? WHERE id_pengajuan = ?")
                            ->execute([date('Y-m-d'), $id_pengajuan]);
                        $is_revisi_unlock = true;
                    }
                }
            }
            // === END LOGIKA REVISI FINANSIAL ===

            // G. Repayment Capacity dari master parameter
            $repaymentResult = persistRepaymentCalculationForPengajuan($pdo, $id_pengajuan, $jenis_pekerjaan_post, [
                'net_cashflow' => $net_cashflow,
                'gaji_bersih' => 0,
                'pendapatan' => $omset + $pendapatan_lain,
                'laba_bersih' => $laba,
            ]);
            $rpc = $repaymentResult['rpc'];
            $rpc_dihitung = $repaymentResult['rpc_dihitung'];
            $id_param_repayment = $repaymentResult['id_parameter'];
            $snapshot_json = $repaymentResult['snapshot_json'];
            
            // STEP 9: Capture repayment parameter snapshot for business type (umum, kretamas, etc.)
            $snapshotResult = captureRepaymentParameterSnapshot($pdo, $id_pengajuan, $jenis_pekerjaan_post, $laba, [
                'override_aktif' => (int)($overrideData['override_aktif'] ?? 0),
                'override_by' => (int)($overrideData['override_by'] ?? 0),
                'override_alasan' => $overrideData['override_alasan'] ?? null,
            ]);
            if ($snapshotResult['success']) {
                // Snapshot captured successfully
                logError('repayment_snapshot_usaha', ['id_snapshot' => $snapshotResult['id_snapshot'], 'jenis' => $jenis_pekerjaan_post, 'rpc' => $rpc]);
            }

            // H. Uji Kelayakan
            $angsuran_diajukan = parseRupiahValue($_POST['angsuran_diajukan'] ?? 0);
            $status_kelayakan = '';
            if ($angsuran_diajukan > 0) {
                $status_kelayakan = ($rpc >= $angsuran_diajukan) ? 'LAYAK' : 'TIDAK LAYAK';
            }

            // I. Upload Foto (Max 2 MB)
            $uploadDir = __DIR__ . '/../assets/uploads/';
            if (!is_dir($uploadDir)) {
                mkdir($uploadDir, 0755, true);
            }
            try { $pdo->exec("ALTER TABLE pengajuan_kredit ADD COLUMN foto_data_pendukung VARCHAR(255) NULL AFTER foto_usaha"); } catch(Exception $e) {}

            $file_updates = "";
            $file_params = [];

            $uploaded_usaha = [];
            if (isset($_FILES['foto_usaha'])) {
                $is_array = is_array($_FILES['foto_usaha']['name']);
                $count = $is_array ? count($_FILES['foto_usaha']['name']) : 1;
                
                for ($i = 0; $i < $count; $i++) {
                    $err = $is_array ? $_FILES['foto_usaha']['error'][$i] : $_FILES['foto_usaha']['error'];
                    if ($err == UPLOAD_ERR_OK) {
                        $size = $is_array ? $_FILES['foto_usaha']['size'][$i] : $_FILES['foto_usaha']['size'];
                        $name = $is_array ? $_FILES['foto_usaha']['name'][$i] : $_FILES['foto_usaha']['name'];
                        $tmp  = $is_array ? $_FILES['foto_usaha']['tmp_name'][$i] : $_FILES['foto_usaha']['tmp_name'];
                        
                        if ($size <= 2 * 1024 * 1024) {
                            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
                            $allowed = ['jpg', 'jpeg', 'png', 'webp'];
                            if (in_array($ext, $allowed)) {
                                $mimeErr = bankKreditVerifyUploadMime($tmp, $name);
                                if ($mimeErr !== null) {
                                    echo json_encode(['success' => false, 'message' => $mimeErr]);
                                    exit;
                                }
                                $newFileName = uniqid('foto_usaha_') . '.' . $ext;
                                if (move_uploaded_file($tmp, $uploadDir . $newFileName)) {
                                    $uploaded_usaha[] = $newFileName;
                                }
                            } else {
                                echo json_encode(['success' => false, 'message' => 'Format Foto Usaha tidak valid (JPG, PNG, WEBP).']);
                                exit;
                            }
                        } else {
                            echo json_encode(['success' => false, 'message' => 'Ukuran salah satu Foto Usaha melebihi 2 MB!']);
                            exit;
                        }
                    }
                }
            }

            if (!empty($uploaded_usaha)) {
                $stmt = $pdo->prepare("SELECT foto_usaha FROM pengajuan_kredit WHERE id_pengajuan = ? AND " . getAnalisEditableCondition());
                $stmt->execute([$id_pengajuan]);
                $existing = $stmt->fetchColumn();
                $all_files = trim((string)$existing) ? explode('|', $existing) : [];
                $all_files = array_merge($all_files, $uploaded_usaha);
                $final_string = implode('|', $all_files);

                $file_updates .= ", foto_usaha=?";
                $file_params[] = $final_string;
            }

            $uploaded_pendukung = [];
            if (isset($_FILES['foto_data_pendukung'])) {
                $is_array = is_array($_FILES['foto_data_pendukung']['name']);
                $count = $is_array ? count($_FILES['foto_data_pendukung']['name']) : 1;
                
                for ($i = 0; $i < $count; $i++) {
                    $err = $is_array ? $_FILES['foto_data_pendukung']['error'][$i] : $_FILES['foto_data_pendukung']['error'];
                    if ($err == UPLOAD_ERR_OK) {
                        $size = $is_array ? $_FILES['foto_data_pendukung']['size'][$i] : $_FILES['foto_data_pendukung']['size'];
                        $name = $is_array ? $_FILES['foto_data_pendukung']['name'][$i] : $_FILES['foto_data_pendukung']['name'];
                        $tmp  = $is_array ? $_FILES['foto_data_pendukung']['tmp_name'][$i] : $_FILES['foto_data_pendukung']['tmp_name'];
                        
                        if ($size <= 2 * 1024 * 1024) {
                            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
                            $allowed = ['jpg', 'jpeg', 'png', 'webp', 'pdf'];
                            if (in_array($ext, $allowed)) {
                                $mimeErr = bankKreditVerifyUploadMime($tmp, $name);
                                if ($mimeErr !== null) {
                                    echo json_encode(['success' => false, 'message' => $mimeErr]);
                                    exit;
                                }
                                $newFileName = uniqid('data_pendukung_') . '.' . $ext;
                                if (move_uploaded_file($tmp, $uploadDir . $newFileName)) {
                                    $uploaded_pendukung[] = $newFileName;
                                }
                            } else {
                                echo json_encode(['success' => false, 'message' => 'Format Foto Data Pendukung tidak valid.']);
                                exit;
                            }
                        } else {
                            echo json_encode(['success' => false, 'message' => 'Ukuran salah satu Foto Data Pendukung melebihi 2 MB!']);
                            exit;
                        }
                    }
                }
            }

            if (!empty($uploaded_pendukung)) {
                $stmt = $pdo->prepare("SELECT foto_data_pendukung FROM pengajuan_kredit WHERE id_pengajuan = ? AND " . getAnalisEditableCondition());
                $stmt->execute([$id_pengajuan]);
                $existing = $stmt->fetchColumn();
                $all_files = trim((string)$existing) ? explode('|', $existing) : [];
                $all_files = array_merge($all_files, $uploaded_pendukung);
                $final_string = implode('|', $all_files);

                $file_updates .= ", foto_data_pendukung=?";
                $file_params[] = $final_string;
            }

            $sql = "UPDATE pengajuan_kredit SET 
                nama_usaha=?, alamat_usaha=?, bidang_usaha=?, lama_usaha=?, status_kepemilikan_usaha=?,
                omset_per_bulan=?, pendapatan_lain=?,
                biaya_bahan_baku=?, biaya_gaji=?, biaya_operasional_usaha=?, biaya_listrik=?, biaya_air=?, biaya_sewa=?, biaya_transportasi=?, biaya_lainnya=?,
                biaya_operasional=?,
                laba_bersih=?,
                penyusutan=?, cashflow_usaha=?,
                pengeluaran_rumah_tangga=?, pengeluaran_listrik_air=?, pengeluaran_sosial_lain=?, angsuran_bank_wonosobo_existing=?,
                biaya_hidup=?, cicilan_lain=?, total_pengeluaran_tetap=?,
                net_cashflow=?,
                repayment_capacity=?, repayment_capacity_dihitung=?, id_parameter_repayment=?, repayment_parameter_snapshot=?,
                angsuran_diajukan=?, status_kelayakan=? {$file_updates}
                WHERE id_pengajuan=? AND " . ANALIS_DRAFT_LIKE;

            $params = [
                $usaha, $alamat_usaha, $bidang, $lama, $status_kepemilikan_usaha, $omset, $pendapatan_lain,
                $b_bahan_baku, $b_gaji, $b_operasional_usaha, $b_listrik, $b_air, $b_sewa, $b_transportasi, $b_lainnya,
                $total_biaya, $laba, 0, $laba,
                $peng_rt, $peng_listrik_air, $peng_sosial, $angsuran_bawon_existing,
                $biaya_hidup, $cic, $total_pengeluaran,
                $net_cashflow, $rpc, $rpc_dihitung, $id_param_repayment, $snapshot_json, $angsuran_diajukan, $status_kelayakan
            ];
            $params = array_merge($params, $file_params, [$id_pengajuan]);

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            
            if (isset($is_revisi_unlock) && $is_revisi_unlock) {
                log_activity($pdo, $_SESSION['user_id'] ?? 0,
                    "REVISI FINANSIAL UMUM: Terdeteksi perubahan cashflow. Parameter direset ke yang terbaru. Repayment lama: Rp " . number_format($rpc_lama,0) . " -> Baru: Rp " . number_format($rpc,0,',','.'));
                $msg = 'Data berhasil disimpan. NOTIFIKASI: Revisi data finansial mengubah hasil perhitungan Repayment Capacity menjadi Rp ' . number_format($rpc,0,',','.');
            } else {
                $msg = 'Data Usaha & Analisa Kemampuan Bayar berhasil disimpan!';
            }
            
            echo json_encode(['success' => true, 'message' => $msg]);
            break;

        // ============================================================
        // SECTION 3: STRUKTUR KREDIT
        // ============================================================
        case 'struktur':
            if ($id_pengajuan <= 0) {
                echo json_encode(['success' => false, 'message' => 'Simpan Data Pemohon terlebih dahulu!']);
                exit;
            }
            $jumlah = parseRupiahValue($_POST['jumlah_kredit'] ?? 0);
            $suku_bunga = parseRupiahValue($_POST['suku_bunga'] ?? 0);
            $waktu = intval($_POST['jangka_waktu'] ?? 0);
            $jangka_tempo = intval($_POST['jangka_tempo'] ?? 1);
            $grace_period = intval($_POST['grace_period'] ?? 0);
            $tujuan = strtoupper(trim($_POST['tujuan_kredit'] ?? ''));
            $jenis_kredit = $_POST['jenis_kredit'] ?? 'KMK';
            $jenis_pinjaman = strtoupper(trim($_POST['jenis_pinjaman'] ?? ''));
            $jenis_penggunaan = strtoupper(trim($_POST['jenis_penggunaan'] ?? ''));
            $sektor_ekonomi = strtoupper(trim($_POST['sektor_ekonomi'] ?? ''));
            $sistem_angsuran = normalizeSistemAngsuran($_POST['sistem_angsuran'] ?? 'ANUITAS', $jenis_pinjaman, $tujuan);
            if ($jumlah < 0 || $suku_bunga < 0 || $waktu < 0 || $grace_period < 0) {
                echo json_encode(['success' => false, 'message' => 'Nilai struktur kredit tidak boleh negatif.']);
                exit;
            }

            // Validate grace period < tenor
            if ($grace_period >= $waktu && $waktu > 0) {
                $grace_period = $waktu - 1;
            }

            $angsuranHitung = hitungAngsuranKredit($jumlah, $suku_bunga, max(1, $waktu), $sistem_angsuran, max(1, $jangka_tempo), $grace_period);
            $angsuran_post = parseRupiahValue($_POST['angsuran_diajukan'] ?? 0);
            $angsuran_struktur = ($angsuranHitung['angsuran_bulanan'] ?? 0) > 0 ? (float) $angsuranHitung['angsuran_bulanan'] : $angsuran_post;

            // === START LOGIKA REVISI FINANSIAL (STRUKTUR) ===
            $is_revisi_unlock = false;
            $rpc_lama = 0.0;
            $rpc_baru = 0.0;
            if ($id_pengajuan > 0) {
                $stmtO = $pdo->prepare("SELECT status_pengajuan, jumlah_kredit, jangka_waktu, jenis_kredit, jenis_pekerjaan, net_cashflow, laba_bersih, repayment_capacity_dihitung, repayment_capacity FROM pengajuan_kredit WHERE id_pengajuan = ?");
                $stmtO->execute([$id_pengajuan]);
                $old = $stmtO->fetch(PDO::FETCH_ASSOC);
                
                if ($old && $old['status_pengajuan'] === 'revisi') {
                    if ((float)$old['jumlah_kredit'] !== $jumlah || (int)$old['jangka_waktu'] !== $waktu || $old['jenis_kredit'] !== $jenis_kredit) {
                        $rpc_lama = (float)($old['repayment_capacity_dihitung'] ?? $old['repayment_capacity'] ?? 0);
                        $pdo->prepare("UPDATE pengajuan_kredit SET id_parameter_repayment = NULL, tanggal_analisa = ? WHERE id_pengajuan = ?")
                            ->execute([date('Y-m-d'), $id_pengajuan]);
                        
                        $repaymentResult = persistRepaymentCalculationForPengajuan($pdo, $id_pengajuan, $old['jenis_pekerjaan'] ?? 'umum', [
                            'net_cashflow' => (float)($old['net_cashflow'] ?? 0),
                            'gaji_bersih' => (float)($old['laba_bersih'] ?? 0),
                            'pendapatan' => (float)($old['laba_bersih'] ?? 0),
                            'laba_bersih' => (float)($old['laba_bersih'] ?? 0),
                        ]);
                        
                        $rpc_baru = $repaymentResult['rpc'];
                        // Lakukan pre-update untuk parameter baru sebelum update struktur dilakukan
                        $pdo->prepare("UPDATE pengajuan_kredit SET repayment_capacity=?, repayment_capacity_dihitung=?, id_parameter_repayment=?, repayment_parameter_snapshot=? WHERE id_pengajuan=?")
                            ->execute([$repaymentResult['rpc'], $repaymentResult['rpc_dihitung'], $repaymentResult['id_parameter'], $repaymentResult['snapshot_json'], $id_pengajuan]);
                        
                        $is_revisi_unlock = true;
                    }
                }
            }
            // === END LOGIKA REVISI FINANSIAL (STRUKTUR) ===

            $stmt = $pdo->prepare("UPDATE pengajuan_kredit SET jumlah_kredit=?, suku_bunga=?, jangka_waktu=?, jangka_tempo=?, grace_period=?, tujuan_kredit=?, jenis_kredit=?, jenis_pinjaman=?, jenis_penggunaan=?, sektor_ekonomi=?, sistem_angsuran=?, angsuran_diajukan=? WHERE id_pengajuan=? AND " . getAnalisEditableCondition());
            $stmt->execute([$jumlah, $suku_bunga, $waktu, $jangka_tempo, $grace_period, $tujuan, $jenis_kredit, $jenis_pinjaman, $jenis_penggunaan, $sektor_ekonomi, $sistem_angsuran, $angsuran_struktur, $id_pengajuan]);

            // Sinkronkan status_kelayakan terhadap repayment_capacity apabila sudah dihitung
            if ($angsuran_struktur > 0) {
                $stmtRpcChk = $pdo->prepare("SELECT repayment_capacity FROM pengajuan_kredit WHERE id_pengajuan=?");
                $stmtRpcChk->execute([$id_pengajuan]);
                $currRpcVal = (float) ($stmtRpcChk->fetchColumn() ?? 0);
                if ($currRpcVal > 0 && ($jenis_pekerjaan_post ?? '') !== 'cashcolateral') {
                    $stKel = ($currRpcVal >= $angsuran_struktur) ? 'LAYAK' : 'TIDAK LAYAK';
                    $pdo->prepare("UPDATE pengajuan_kredit SET status_kelayakan=? WHERE id_pengajuan=?")->execute([$stKel, $id_pengajuan]);
                }
            }

            // Untuk Cash Collateral, status kelayakan dihitung dari Taksasi vs Jumlah Kredit
            if (($jenis_pekerjaan_post ?? '') === 'cashcolateral') {
                $stmtT = $pdo->prepare("SELECT SUM(nilai_taksasi) FROM jaminan_cashcolateral WHERE id_pengajuan=?");
                $stmtT->execute([$id_pengajuan]);
                $taksasi = floatval($stmtT->fetchColumn());
                
                $status_kelayakan = ($taksasi >= $jumlah) ? 'LAYAK' : 'TIDAK LAYAK';
                $pdo->prepare("UPDATE pengajuan_kredit SET status_kelayakan=? WHERE id_pengajuan=?")
                    ->execute([$status_kelayakan, $id_pengajuan]);
            }

            if (isset($is_revisi_unlock) && $is_revisi_unlock) {
                log_activity($pdo, $_SESSION['user_id'] ?? 0, 
                    "REVISI FINANSIAL STRUKTUR: Terdeteksi perubahan plafon/tenor/jenis_kredit. Parameter direset ke yang terbaru. Repayment lama: Rp " . number_format($rpc_lama,0) . " -> Baru: Rp " . number_format($rpc_baru,0)
                );
                $msg = 'Struktur Kredit Data berhasil disimpan. NOTIFIKASI: Revisi mengubah hasil perhitungan Repayment Capacity menjadi Rp ' . number_format($rpc_baru,0,',','.');
            } else {
                $msg = 'Struktur Kredit berhasil disimpan!';
            }

            echo json_encode(['success' => true, 'message' => $msg]);
            break;

        // ============================================================
        // SECTION 4: DATA AGUNAN (MULTI-AGUNAN SUPPORT)
        // ============================================================
        case 'agunan':
            if ($id_pengajuan <= 0) {
                echo json_encode(['success' => false, 'message' => 'Simpan Data Pemohon terlebih dahulu!']);
                exit;
            }

            $uploadDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR;
            if (!is_dir($uploadDir)) {
                mkdir($uploadDir, 0755, true);
            }

            // --- Handle foto_usaha (single file, not per-agunan) ---
            $foto_usaha_col = '';
            if (isset($_FILES['foto_usaha']) && $_FILES['foto_usaha']['error'] == UPLOAD_ERR_OK) {
                $ext = strtolower(pathinfo($_FILES['foto_usaha']['name'], PATHINFO_EXTENSION));
                $allowed = ['jpg', 'jpeg', 'png', 'gif', 'pdf', 'webp'];
                if (in_array($ext, $allowed)) {
                    $mimeErr = bankKreditVerifyUploadMime($_FILES['foto_usaha']['tmp_name'], $_FILES['foto_usaha']['name']);
                    if ($mimeErr !== null) {
                        echo json_encode(['success' => false, 'message' => $mimeErr]);
                        exit;
                    }
                    $newFileName = uniqid('foto_usaha_') . '.' . $ext;
                    move_uploaded_file($_FILES['foto_usaha']['tmp_name'], $uploadDir . $newFileName);
                    $foto_usaha_col = $newFileName;
                }
            }

            // Update foto_usaha on pengajuan_kredit if uploaded
            if ($foto_usaha_col) {
                $pdo->prepare("UPDATE pengajuan_kredit SET foto_usaha=? WHERE id_pengajuan=? AND " . ANALIS_DRAFT_LIKE)
                    ->execute([$foto_usaha_col, $id_pengajuan]);
            }

            // --- BEGIN: AGUNAN OPTIONAL LOGIC FOR PPPK & PERANGKAT DESA ---
            // Jika jenis_pekerjaan adalah PPPK atau PERANGKAT_DESA, agunan bersifat opsional
            $is_agunan_optional = in_array($jenis_pekerjaan_post, ['pppk', 'perangkat_desa'], true);
            
            // Check if there's any agunan data submitted
            $jenis_jaminan_arr = $_POST['jenis_jaminan'] ?? [];
            if (!is_array($jenis_jaminan_arr)) {
                $jenis_jaminan_arr = [$jenis_jaminan_arr];
            }
            
            // Filter out empty entries to check if truly no data
            $jenis_jaminan_arr_filtered = array_filter(array_map('trim', $jenis_jaminan_arr));
            
            // Jika agunan optional dan tidak ada data, sukses tanpa simpan
            if ($is_agunan_optional && empty($jenis_jaminan_arr_filtered)) {
                // Delete any existing agunan data for this pengajuan
                $pdo->prepare("DELETE FROM jaminan_tanah_bangunan WHERE id_pengajuan=?")->execute([$id_pengajuan]);
                $pdo->prepare("DELETE FROM jaminan_kendaraan WHERE id_pengajuan=?")->execute([$id_pengajuan]);
                $pdo->prepare("DELETE FROM jaminan_emas WHERE id_pengajuan=?")->execute([$id_pengajuan]);
                $pdo->prepare("DELETE FROM agunan_foto WHERE id_pengajuan=?")->execute([$id_pengajuan]);
                
                echo json_encode(['success' => true, 'message' => '✅ Data Agunan tidak diisi (Opsional). Pengajuan tetap dapat dilanjutkan.']);
                exit;
            }
            // --- END: AGUNAN OPTIONAL LOGIC ---

            // --- Begin transaction for multi-agunan ---
            try {
                $pdo->beginTransaction();

                // --- Draft-Based Multiple Agunan Update Logic ---
                // Dapatkan ID agunan yang sudah ada (untuk di-update daripada delete semua)
                $existing_tanah = $pdo->prepare("SELECT id_jaminan FROM jaminan_tanah_bangunan WHERE id_pengajuan=? ORDER BY id_jaminan ASC");
                $existing_tanah->execute([$id_pengajuan]);
                $existing_tanah_arr = $existing_tanah->fetchAll(PDO::FETCH_COLUMN);

                $existing_kend = $pdo->prepare("SELECT id_jaminan FROM jaminan_kendaraan WHERE id_pengajuan=? ORDER BY id_jaminan ASC");
                $existing_kend->execute([$id_pengajuan]);
                $existing_kend_arr = $existing_kend->fetchAll(PDO::FETCH_COLUMN);

                $existing_emas = $pdo->prepare("SELECT id_jaminan FROM jaminan_emas WHERE id_pengajuan=? ORDER BY id_jaminan ASC");
                $existing_emas->execute([$id_pengajuan]);
                $existing_emas_arr = $existing_emas->fetchAll(PDO::FETCH_COLUMN);

                // Get array of jenis_jaminan per agunan
                $jenis_jaminan_arr = $_POST['jenis_jaminan'] ?? [];
                if (!is_array($jenis_jaminan_arr)) {
                    // backward compatibility: if single value, wrap in array
                    $jenis_jaminan_arr = [$jenis_jaminan_arr];
                }

                $count_saved = 0;
                $first_jenis = 'tanah_bangunan'; // default for pengajuan_kredit.jenis_jaminan

                foreach ($jenis_jaminan_arr as $i => $jenis) {
                    $jenis = trim($jenis);
                    if (empty($jenis))
                        continue;

                    if ($count_saved === 0) {
                        $first_jenis = $jenis; // track first jenis for pengajuan_kredit column
                    }

                    if ($jenis === 'tanah_bangunan') {
                        // --- TANAH & BANGUNAN ---
                        // Safely get array values with index check
                        $luas_tanah = parseRupiahValue($_POST['luas_tanah'][$i] ?? 0);
                        $luas_tanah_sppt = parseRupiahValue($_POST['luas_tanah_sppt'][$i] ?? 0);
                        $harga_tanah_sppt = parseRupiahValue($_POST['harga_tanah_sppt'][$i] ?? 0);
                        $harga_tanah_pasar = parseRupiahValue($_POST['harga_tanah_pasar'][$i] ?? 0);
                        $luas_bangunan_1 = parseRupiahValue($_POST['luas_bangunan'][$i] ?? 0);
                        $luas_bangunan_2 = parseRupiahValue($_POST['luas_bangunan_2'][$i] ?? 0);
                        $harga_bangunan = parseRupiahValue($_POST['harga_bangunan_m2'][$i] ?? 0);
                        $alamat = $_POST['alamat'][$i] ?? '';
                        $jenis_surat = $_POST['jenis_surat'][$i] ?? 'SHM';
                        $nomor_surat = $_POST['nomor_surat'][$i] ?? '';
                        $atas_nama = $_POST['atas_nama'][$i] ?? '';
                        $kategori = $_POST['kategori_agunan'][$i] ?? 'rumah_tinggal';
                        $masa_covernote = null;
                        if ($jenis_surat === 'Covernote' && !empty($_POST['masa_covernote_multi'][$i])) {
                            $masa_covernote = $_POST['masa_covernote_multi'][$i];
                        }

                        // Skip jika data kunci kosong (defensive)
                        if ($luas_tanah <= 0 && $luas_tanah_sppt <= 0 && $harga_tanah_pasar <= 0 && empty($alamat) && empty($nomor_surat)) {
                            continue;
                        }

                        // Calculations — synced with frontend logic
                        $taksasi_pct = 0.50; // default for AJB / Letter C / Covernote
                        if ($kategori === 'sawah_tegal') {
                            $taksasi_pct = 0.70;
                        } else {
                            if ($jenis_surat === 'SHM' || $jenis_surat === 'SHGB') {
                                $taksasi_pct = 0.75;
                            } else {
                                $taksasi_pct = 0.50;
                            }
                        }

                        $nilai_wajar_sppt = $luas_tanah_sppt * $harga_tanah_sppt;
                        $nilai_taksasi_sppt = $nilai_wajar_sppt * $taksasi_pct;
                        $nilai_likuidasi_sppt = $nilai_wajar_sppt * 0.55;

                        // For pasar: use luas_tanah (SHM), fallback to luas_tanah_sppt for non-SHM
                        $luas_for_pasar = $luas_tanah > 0 ? $luas_tanah : $luas_tanah_sppt;
                        $val_tanah = $luas_for_pasar * $harga_tanah_pasar;
                        $val_bangunan = ($luas_bangunan_1 + $luas_bangunan_2) * $harga_bangunan;
                        $nilai_pasar_total = $val_tanah + $val_bangunan;
                        $nilai_taksasi_total = $nilai_pasar_total * $taksasi_pct;
                        $nilai_likuidasi_total = $nilai_pasar_total * 0.55;

                        // Handle manual taksasi override
                        $tipe_valuasi_tanah = $_POST['tipe_valuasi_tanah'][$i] ?? 'otomatis';
                        $nilai_taksasi_manual_tanah = null;
                        $persen_taksasi_tanah = null;
                        if ($tipe_valuasi_tanah === 'manual') {
                            $nilai_taksasi_manual_tanah = parseRupiahValue($_POST['nilai_taksasi_manual_tanah'][$i] ?? 0);
                            if (isset($_POST['persen_taksasi_tanah'][$i]) && $_POST['persen_taksasi_tanah'][$i] !== '') {
                                $persen_taksasi_tanah = parseRupiahValue($_POST['persen_taksasi_tanah'][$i]);
                            }
                            if ($nilai_taksasi_manual_tanah > 0) {
                                // Use manually computed taksasi value (from persen_taksasi_tanah input)
                                $nilai_taksasi_total = $nilai_taksasi_manual_tanah;
                                $nilai_likuidasi_total = $nilai_pasar_total > 0 ? ($nilai_pasar_total * 0.55) : ($nilai_taksasi_manual_tanah * 0.70);
                            } else {
                                // Percentage field was left blank — treat as auto (already calculated above)
                                $tipe_valuasi_tanah = 'otomatis';
                                $nilai_taksasi_manual_tanah = null;
                                $persen_taksasi_tanah = null;
                            }
                        }

                        $current_id = array_shift($existing_tanah_arr);
                        
                        if ($current_id) {
                            $stmt = $pdo->prepare("UPDATE jaminan_tanah_bangunan SET 
                                alamat_agunan=?, jenis_surat=?, masa_covernote=?, nomor_surat=?, atas_nama=?, kategori_agunan=?, 
                                luas_tanah=?, luas_tanah_sppt=?, harga_tanah_sppt=?, nilai_wajar_sppt=?, nilai_taksasi_sppt=?, nilai_likuidasi_sppt=?,
                                harga_tanah_pasar=?, luas_bangunan=?, luas_bangunan_2=?, harga_bangunan_m2=?, 
                                nilai_pasar=?, nilai_taksasi=?, nilai_likuidasi=?, tipe_valuasi=?, nilai_taksasi_manual=?, persentase_taksasi=?
                                WHERE id_jaminan=?");
                            $stmt->execute([
                                $alamat, $jenis_surat, $masa_covernote, $nomor_surat, $atas_nama, $kategori,
                                $luas_tanah, $luas_tanah_sppt, $harga_tanah_sppt, $nilai_wajar_sppt, $nilai_taksasi_sppt, $nilai_likuidasi_sppt,
                                $harga_tanah_pasar, $luas_bangunan_1, $luas_bangunan_2, $harga_bangunan,
                                $nilai_pasar_total, $nilai_taksasi_total, $nilai_likuidasi_total, $tipe_valuasi_tanah, $nilai_taksasi_manual_tanah, $persen_taksasi_tanah,
                                $current_id
                            ]);
                            $id_jaminan = $current_id;
                        } else {
                            $stmt = $pdo->prepare("INSERT INTO jaminan_tanah_bangunan 
                                (id_pengajuan, alamat_agunan, jenis_surat, masa_covernote, nomor_surat, atas_nama, kategori_agunan, 
                                 luas_tanah, luas_tanah_sppt, harga_tanah_sppt, nilai_wajar_sppt, nilai_taksasi_sppt, nilai_likuidasi_sppt,
                                 harga_tanah_pasar, luas_bangunan, luas_bangunan_2, harga_bangunan_m2, 
                                 nilai_pasar, nilai_taksasi, nilai_likuidasi, tipe_valuasi, nilai_taksasi_manual, persentase_taksasi) 
                                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                            $stmt->execute([
                                $id_pengajuan, $alamat, $jenis_surat, $masa_covernote, $nomor_surat, $atas_nama, $kategori,
                                $luas_tanah, $luas_tanah_sppt, $harga_tanah_sppt, $nilai_wajar_sppt, $nilai_taksasi_sppt, $nilai_likuidasi_sppt,
                                $harga_tanah_pasar, $luas_bangunan_1, $luas_bangunan_2, $harga_bangunan,
                                $nilai_pasar_total, $nilai_taksasi_total, $nilai_likuidasi_total, $tipe_valuasi_tanah, $nilai_taksasi_manual_tanah, $persen_taksasi_tanah
                            ]);
                            $id_jaminan = $pdo->lastInsertId();
                        }
                        
                        $count_saved++;

                    }
                    else if ($jenis === 'kendaraan') {
                        // --- KENDARAAN ---
                        $merk = $_POST['merk'][$i] ?? '';
                        $tipe_kend = $_POST['tipe'][$i] ?? '';
                        $tahun = $_POST['tahun'][$i] ?? '';
                        $nopol = $_POST['nopol'][$i] ?? '';
                        $norangka = $_POST['norangka'][$i] ?? '';
                        $nomesin = $_POST['nomesin'][$i] ?? '';
                        $bpkb_nama = $_POST['bpkb_nama'][$i] ?? '';
                        $warna = $_POST['warna'][$i] ?? '';
                        $nilai_pasar = parseRupiahValue($_POST['nilai_pasar'][$i] ?? 0);
                        // Skip jika data kunci kosong (defensive)
                        if (empty($merk) && empty($nopol) && $nilai_pasar <= 0) {
                            continue;
                        }

                        $umur = 0;
                        if (!empty($tahun)) {
                            $umur = date('Y') - intval($tahun);
                        }
                        
                        $pKend = 0;
                        if (!empty($tahun) && $nilai_pasar > 0) {
                            if ($umur <= 5) $pKend = 0.85;
                            else if ($umur <= 10) $pKend = 0.75;
                            else $pKend = 0.65;
                        }

                        $nilai_taksasi = $nilai_pasar * $pKend;
                        $nilai_likuidasi = $nilai_taksasi * 0.70;

                        // Handle manual taksasi override
                        $tipe_valuasi_kendaraan = $_POST['tipe_valuasi_kendaraan'][$i] ?? 'otomatis';
                        $nilai_taksasi_manual_kendaraan = null;
                        $persen_taksasi_kendaraan = null;
                        if ($tipe_valuasi_kendaraan === 'manual') {
                            $nilai_taksasi_manual_kendaraan = parseRupiahValue($_POST['nilai_taksasi_manual_kendaraan'][$i] ?? 0);
                            if (isset($_POST['persen_taksasi_kendaraan'][$i]) && $_POST['persen_taksasi_kendaraan'][$i] !== '') {
                                $persen_taksasi_kendaraan = parseRupiahValue($_POST['persen_taksasi_kendaraan'][$i]);
                            }
                            if ($nilai_taksasi_manual_kendaraan > 0) {
                                // Use manually computed taksasi value (from persen_taksasi_kendaraan input)
                                $nilai_taksasi = $nilai_taksasi_manual_kendaraan;
                                $nilai_likuidasi = $nilai_taksasi * 0.70;
                            } else {
                                // Percentage field was left blank — treat as auto (already calculated above)
                                $tipe_valuasi_kendaraan = 'otomatis';
                                $nilai_taksasi_manual_kendaraan = null;
                                $persen_taksasi_kendaraan = null;
                            }
                        }

                        // STNK fields (optional)
                        $no_bpkb = trim($_POST['no_bpkb'][$i] ?? '');
                        $masa_berlaku_stnk = trim($_POST['masa_berlaku_stnk'][$i] ?? '');
                        
                        // Validate date format if provided
                        if ($masa_berlaku_stnk) {
                            $dateCheck = strtotime($masa_berlaku_stnk);
                            if (!$dateCheck) {
                                // Skip invalid date, don't crash
                                $masa_berlaku_stnk = '';
                            }
                        }

                        $current_id = array_shift($existing_kend_arr);
                        
                        if ($current_id) {
                            $stmt = $pdo->prepare("UPDATE jaminan_kendaraan SET 
                                merk=?, tipe=?, tahun_pembuatan=?, no_polisi=?, no_rangka=?, no_mesin=?, nama_pemilik=?, 
                                nilai_pasar=?, nilai_taksasi=?, nilai_likuidasi=?, tipe_valuasi=?, nilai_taksasi_manual=?, persentase_taksasi=?, no_bpkb=?, no_stnk=?, masa_berlaku_stnk=?, warna=?
                                WHERE id_jaminan=?");
                            $stmt->execute([
                                $merk, $tipe_kend, $tahun, $nopol, $norangka, $nomesin, $bpkb_nama,
                                $nilai_pasar, $nilai_taksasi, $nilai_likuidasi, $tipe_valuasi_kendaraan, $nilai_taksasi_manual_kendaraan, $persen_taksasi_kendaraan,
                                $no_bpkb ?: null, $no_bpkb ?: null, $masa_berlaku_stnk ?: null, $warna, $current_id
                            ]);
                            $id_jaminan = $current_id;
                        } else {
                            $stmt = $pdo->prepare("INSERT INTO jaminan_kendaraan 
                                (id_pengajuan, merk, tipe, tahun_pembuatan, no_polisi, no_rangka, no_mesin, nama_pemilik, 
                                 nilai_pasar, nilai_taksasi, nilai_likuidasi, tipe_valuasi, nilai_taksasi_manual, persentase_taksasi, no_bpkb, no_stnk, masa_berlaku_stnk, warna) 
                                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                            $stmt->execute([
                                $id_pengajuan, $merk, $tipe_kend, $tahun, $nopol, $norangka, $nomesin, $bpkb_nama,
                                $nilai_pasar, $nilai_taksasi, $nilai_likuidasi, $tipe_valuasi_kendaraan, $nilai_taksasi_manual_kendaraan, $persen_taksasi_kendaraan,
                                $no_bpkb ?: null, $no_bpkb ?: null, $masa_berlaku_stnk ?: null, $warna
                            ]);
                            $id_jaminan = $pdo->lastInsertId();
                        }
                        $count_saved++;
                    }
                    else if ($jenis === 'emas') {
                        // --- EMAS ---
                        $harga_per_gram = parseRupiahValue($_POST['emas_harga_per_gram'][$i] ?? 0);
                        $berat = parseRupiahValue($_POST['emas_berat'][$i] ?? 0);
                        
                        // Skip jika data kunci kosong (defensive)
                        if ($harga_per_gram <= 0 && $berat <= 0) {
                            continue;
                        }

                        // Calculations
                        $nilai_pasar_emas = $harga_per_gram * $berat;
                        $nilai_taksasi_emas = $nilai_pasar_emas * 0.95;
                        $nilai_likuidasi_emas = $nilai_taksasi_emas;

                        $current_id = array_shift($existing_emas_arr);
                        
                        if ($current_id) {
                            $stmt = $pdo->prepare("UPDATE jaminan_emas SET 
                                harga_per_gram=?, berat=?, nilai_pasar=?, nilai_taksasi=?, nilai_likuidasi=? 
                                WHERE id_jaminan=?");
                            $stmt->execute([
                                $harga_per_gram, $berat, $nilai_pasar_emas, $nilai_taksasi_emas, $nilai_likuidasi_emas, $current_id
                            ]);
                            $id_jaminan = $current_id;
                        } else {
                            $stmt = $pdo->prepare("INSERT INTO jaminan_emas 
                                (id_pengajuan, harga_per_gram, berat, nilai_pasar, nilai_taksasi, nilai_likuidasi) 
                                VALUES (?, ?, ?, ?, ?, ?)");
                            $stmt->execute([
                                $id_pengajuan, $harga_per_gram, $berat, $nilai_pasar_emas, $nilai_taksasi_emas, $nilai_likuidasi_emas
                            ]);
                            $id_jaminan = $pdo->lastInsertId();
                        }
                        $count_saved++;
                    }
                // Unknown jenis → skip silently (defensive)
                }

                // Hapus agunan lama yang tidak ada di antrean update user (jika user menghapus agunan di baris form)
                foreach ($existing_tanah_arr as $del_id) {
                    $pdo->prepare("DELETE FROM jaminan_tanah_bangunan WHERE id_jaminan=?")->execute([$del_id]);
                }
                foreach ($existing_kend_arr as $del_id) {
                    $pdo->prepare("DELETE FROM jaminan_kendaraan WHERE id_jaminan=?")->execute([$del_id]);
                }
                foreach ($existing_emas_arr as $del_id) {
                    $pdo->prepare("DELETE FROM jaminan_emas WHERE id_jaminan=?")->execute([$del_id]);
                }

                // Handle per-agunan file uploads safely (selalu simpan ke assets/uploads/ & pertahankan file lama)
                $uploadDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR;
                if (!is_dir($uploadDir)) {
                    mkdir($uploadDir, 0755, true);
                }

                $fieldToColumn = [
                    'file_jaminan' => 'file_jaminan',
                    'foto_rumah' => 'foto_rumah',
                    'file_pendukung' => 'file_pendukung',
                ];
                foreach ($fieldToColumn as $field => $colName) {
                    $savedFiles = [];
                    if (isset($_FILES[$field]) && is_array($_FILES[$field]['name'])) {
                        for ($fi = 0; $fi < count($_FILES[$field]['name']); $fi++) {
                            if (isset($_FILES[$field]['error'][$fi]) && $_FILES[$field]['error'][$fi] == UPLOAD_ERR_OK) {
                                $ext = strtolower(pathinfo($_FILES[$field]['name'][$fi], PATHINFO_EXTENSION));
                                $allowed = ['jpg', 'jpeg', 'png', 'gif', 'pdf', 'webp'];
                                if (in_array($ext, $allowed, true)) {
                                    $mimeErr = bankKreditVerifyUploadMime($_FILES[$field]['tmp_name'][$fi], $_FILES[$field]['name'][$fi]);
                                    if ($mimeErr !== null) {
                                        echo json_encode(['success' => false, 'message' => $mimeErr]);
                                        exit;
                                    }
                                    $newFileName = uniqid($field . '_') . '.' . $ext;
                                    if (move_uploaded_file($_FILES[$field]['tmp_name'][$fi], $uploadDir . $newFileName)) {
                                        $savedFiles[] = $newFileName;
                                    }
                                }
                            }
                        }
                    } elseif (isset($_FILES[$field]) && $_FILES[$field]['error'] == UPLOAD_ERR_OK) {
                        $ext = strtolower(pathinfo($_FILES[$field]['name'], PATHINFO_EXTENSION));
                        $allowed = ['jpg', 'jpeg', 'png', 'gif', 'pdf', 'webp'];
                        if (in_array($ext, $allowed, true)) {
                            $mimeErr = bankKreditVerifyUploadMime($_FILES[$field]['tmp_name'], $_FILES[$field]['name']);
                            if ($mimeErr !== null) {
                                echo json_encode(['success' => false, 'message' => $mimeErr]);
                                exit;
                            }
                            $newFileName = uniqid($field . '_') . '.' . $ext;
                            if (move_uploaded_file($_FILES[$field]['tmp_name'], $uploadDir . $newFileName)) {
                                $savedFiles[] = $newFileName;
                            }
                        }
                    }

                    if (!empty($savedFiles)) {
                        $stmtOldCol = $pdo->prepare("SELECT `{$colName}` FROM pengajuan_kredit WHERE id_pengajuan=?");
                        $stmtOldCol->execute([$id_pengajuan]);
                        $existingVal = trim((string) ($stmtOldCol->fetchColumn() ?? ''));
                        $allFiles = $existingVal !== '' ? array_filter(array_map('trim', explode('|', $existingVal))) : [];
                        $allFiles = array_values(array_unique(array_merge($allFiles, $savedFiles)));
                        $pdo->prepare("UPDATE pengajuan_kredit SET `{$colName}`=? WHERE id_pengajuan=? AND " . ANALIS_DRAFT_LIKE)
                            ->execute([implode('|', $allFiles), $id_pengajuan]);
                    }
                }

                // ===== HANDLE MULTIPLE AGUNAN FOTO UPLOAD (NEW FEATURE) =====
                if (isset($_FILES['agunan_foto']) && is_array($_FILES['agunan_foto']['name'])) {
                    $uploadDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR;
                    if (!is_dir($uploadDir)) {
                        mkdir($uploadDir, 0755, true);
                    }

                    // Get latest jaminan ID for associating photos
                    // (We'll associate all photos with the last inserted jaminan)
                    $lastJaminanQuery = $pdo->prepare("
                        SELECT id_jaminan FROM jaminan_tanah_bangunan 
                        WHERE id_pengajuan = ? 
                        ORDER BY id_jaminan DESC LIMIT 1
                    ");
                    $lastJaminanQuery->execute([$id_pengajuan]);
                    $lastJaminan = $lastJaminanQuery->fetch(PDO::FETCH_ASSOC);
                    $id_jaminan_for_foto = $lastJaminan['id_jaminan'] ?? 0;

                    // If no tanah, try kendaraan
                    if ($id_jaminan_for_foto <= 0) {
                        $lastJaminanQuery = $pdo->prepare("
                            SELECT id_jaminan FROM jaminan_kendaraan 
                            WHERE id_pengajuan = ? 
                            ORDER BY id_jaminan DESC LIMIT 1
                        ");
                        $lastJaminanQuery->execute([$id_pengajuan]);
                        $lastJaminan = $lastJaminanQuery->fetch(PDO::FETCH_ASSOC);
                        $id_jaminan_for_foto = $lastJaminan['id_jaminan'] ?? 0;
                        $tipe_jaminan_for_foto = 'kendaraan';
                    } else {
                        $tipe_jaminan_for_foto = 'tanah_bangunan';
                    }

                    // Process each uploaded file
                    for ($fi = 0; $fi < count($_FILES['agunan_foto']['name']); $fi++) {
                        if ($_FILES['agunan_foto']['error'][$fi] != UPLOAD_ERR_OK) {
                            continue; // Skip files with errors
                        }

                        $fileName = $_FILES['agunan_foto']['name'][$fi];
                        $tmpFile = $_FILES['agunan_foto']['tmp_name'][$fi];
                        $fileSize = $_FILES['agunan_foto']['size'][$fi];

                        // Validate file
                        $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
                        $allowed = ['jpg', 'jpeg', 'png'];
                        if (!in_array($ext, $allowed)) {
                            continue; // Skip unsupported format
                        }

                        // Validate size (5MB max)
                        if ($fileSize > 5 * 1024 * 1024) {
                            continue; // Skip oversized file
                        }

                        // Validate MIME type
                        $finfo = finfo_open(FILEINFO_MIME_TYPE);
                        $mime = finfo_file($finfo, $tmpFile);
                        finfo_close($finfo);
                        
                        if (!in_array($mime, ['image/jpeg', 'image/png'])) {
                            continue; // Skip invalid MIME
                        }

                        // Save file
                        $newFileName = uniqid('agunan_foto_') . '.' . $ext;
                        if (move_uploaded_file($tmpFile, $uploadDir . $newFileName)) {
                            // Insert into agunan_foto
                            $insertFotoStmt = $pdo->prepare("
                                INSERT INTO agunan_foto (id_jaminan, id_pengajuan, tipe_jaminan, nama_file, ukuran, tipe_file, keterangan, created_at)
                                VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
                            ");
                            $insertFotoStmt->execute([
                                $id_jaminan_for_foto,
                                $id_pengajuan,
                                $tipe_jaminan_for_foto,
                                $newFileName,
                                $fileSize,
                                $ext,
                                null // keterangan dapat ditambahkan nanti jika diperlukan
                            ]);
                        }
                    }
                }

                // Update jenis_jaminan on pengajuan_kredit (use first agunan's type for backward compat)
                $pdo->prepare("UPDATE pengajuan_kredit SET jenis_jaminan=? WHERE id_pengajuan=? AND " . ANALIS_DRAFT_LIKE)
                    ->execute([$first_jenis, $id_pengajuan]);

                // 📋 Audit log dengan banking-standard format
                log_activity($pdo, $_SESSION['user_id'] ?? 0, 
                    "Menyimpan " . $count_saved . " Data Agunan (ID Pengajuan: " . $id_pengajuan . " | Jenis: " . $first_jenis . ")");

                $pdo->commit();
                echo json_encode(['success' => true, 'message' => "Data Agunan berhasil disimpan! ({$count_saved} agunan tersimpan)"]);
            }
            catch (Exception $ex) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                echo json_encode(['success' => false, 'message' => 'Gagal menyimpan agunan: ' . $ex->getMessage()]);
            }
            break;

        // ============================================================
        // SECTION 5: NERACA
        // ============================================================
        case 'neraca':
            if ($id_pengajuan <= 0) {
                echo json_encode(['success' => false, 'message' => 'Simpan Data Pemohon terlebih dahulu!']);
                exit;
            }

            // ===== NERACA SEBELUM KREDIT =====
            $n_kas = parseRupiahValue($_POST['neraca_kas'] ?? 0);
            $n_bank = parseRupiahValue($_POST['neraca_bank'] ?? 0);

            // Sum multiple Tanah values + simpan rincian JSON
            $n_tanah = 0;
            $rincian_tanah = [];
            if (isset($_POST['tanah_nilai']) && is_array($_POST['tanah_nilai'])) {
                foreach ($_POST['tanah_nilai'] as $idx => $v) {
                    $val = parseRupiahValue($v);
                    $n_tanah += $val;
                    $nm = trim((string) ($_POST['tanah_lokasi'][$idx] ?? $_POST['tanah_nama'][$idx] ?? 'Tanah & Bangunan'));
                    if ($val > 0 || $nm !== '') {
                        $rincian_tanah[] = ['nama' => $nm, 'nilai' => $val];
                    }
                }
            } else {
                $n_tanah = parseRupiahValue($_POST['neraca_tanah'] ?? 0);
            }

            // Sum multiple Kendaraan values + simpan rincian JSON
            $n_kend = 0;
            $rincian_kendaraan = [];
            if (isset($_POST['kendaraan_nilai']) && is_array($_POST['kendaraan_nilai'])) {
                foreach ($_POST['kendaraan_nilai'] as $idx => $v) {
                    $val = parseRupiahValue($v);
                    $n_kend += $val;
                    $nm = trim((string) ($_POST['kendaraan_jenis'][$idx] ?? $_POST['kendaraan_nama'][$idx] ?? 'Kendaraan'));
                    if ($val > 0 || $nm !== '') {
                        $rincian_kendaraan[] = ['nama' => $nm, 'nilai' => $val];
                    }
                }
            } else {
                $n_kend = parseRupiahValue($_POST['neraca_kendaraan'] ?? 0);
            }

            $n_stok = parseRupiahValue($_POST['neraca_stok'] ?? 0);
            $n_lain = parseRupiahValue($_POST['neraca_lain'] ?? 0);
            $pinj_bri = parseRupiahValue($_POST['neraca_pinjaman_bri'] ?? 0);
            $pinj_bawon = parseRupiahValue($_POST['neraca_pinjaman_bawon'] ?? 0);
            $n_hutang_lain = parseRupiahValue($_POST['neraca_hutang_lain'] ?? 0);
            $modal_input = isset($_POST['modal_sebelum_input']) && $_POST['modal_sebelum_input'] !== ''
                ? parseRupiahValue($_POST['modal_sebelum_input'])
                : parseRupiahValue($_POST['neraca_modal'] ?? 0);

            // Ambil plafon & tujuan dari pengajuan untuk evaluasi neraca sesudah kredit
            $stmtPkN = $pdo->prepare("SELECT jumlah_kredit, tujuan_kredit FROM pengajuan_kredit WHERE id_pengajuan=?");
            $stmtPkN->execute([$id_pengajuan]);
            $pkNeracaRow = $stmtPkN->fetch(PDO::FETCH_ASSOC) ?: [];
            $plafon_kredit_n = (float) ($pkNeracaRow['jumlah_kredit'] ?? 0);
            $tujuan_kredit_n = (string) ($pkNeracaRow['tujuan_kredit'] ?? '');

            // ===== NERACA SESUDAH KREDIT & MEKANISME 7 LANGKAH AKUNTANSI =====
            $has_sesudah_post = isset($_POST['neraca_kas_sesudah']) || isset($_POST['neraca_tanah_sesudah']) || isset($_POST['neraca_pinjaman_bawon_sesudah']);
            $n_kas_sesudah = isset($_POST['neraca_kas_sesudah']) ? parseRupiahValue($_POST['neraca_kas_sesudah']) : null;
            $n_bank_sesudah = isset($_POST['neraca_bank_sesudah']) ? parseRupiahValue($_POST['neraca_bank_sesudah']) : null;
            $n_tanah_sesudah = isset($_POST['neraca_tanah_sesudah']) ? parseRupiahValue($_POST['neraca_tanah_sesudah']) : null;
            $n_kend_sesudah = isset($_POST['neraca_kendaraan_sesudah']) ? parseRupiahValue($_POST['neraca_kendaraan_sesudah']) : null;
            $n_stok_sesudah = isset($_POST['neraca_stok_sesudah']) ? parseRupiahValue($_POST['neraca_stok_sesudah']) : null;
            $n_lainnya_sesudah = isset($_POST['neraca_lainnya_sesudah']) ? parseRupiahValue($_POST['neraca_lainnya_sesudah']) : null;

            $n_hutang_lain_sesudah = isset($_POST['neraca_hutang_lain_sesudah']) ? parseRupiahValue($_POST['neraca_hutang_lain_sesudah']) : null;
            $pinj_bri_sesudah = isset($_POST['neraca_pinjaman_bri_sesudah']) ? parseRupiahValue($_POST['neraca_pinjaman_bri_sesudah']) : null;
            $pinj_bawon_sesudah = isset($_POST['neraca_pinjaman_bawon_sesudah']) ? parseRupiahValue($_POST['neraca_pinjaman_bawon_sesudah']) : null;

            $pencairan_kredit = isset($_POST['pencairan_kredit']) && $_POST['pencairan_kredit'] !== ''
                ? parseRupiahValue($_POST['pencairan_kredit']) : $plafon_kredit_n;
            $penggunaan_dana_kredit = trim((string) ($_POST['penggunaan_dana_kredit'] ?? ''));
            $harga_aset_dibeli = parseRupiahValue($_POST['harga_aset_dibeli'] ?? 0);
            $bukti_transaksi_ada = !empty($_POST['bukti_transaksi_ada']) ? 1 : 0;
            $keterangan_penggunaan_kredit = trim((string) ($_POST['keterangan_penggunaan_kredit'] ?? $tujuan_kredit_n));
            $perubahan_modal_sesudah = parseRupiahValue($_POST['perubahan_modal_sesudah'] ?? 0);

            $neracaEval = hitungNeracaSebelumDanSesudah([
                'aktiva_kas' => $n_kas,
                'aktiva_tabungan' => $n_bank,
                'aktiva_tanah' => $n_tanah,
                'aktiva_kendaraan' => $n_kend,
                'aktiva_stok' => $n_stok,
                'aktiva_lainnya' => $n_lain,
                'pasiva_hutang_bank' => $pinj_bri,
                'pasiva_hutang_bawon' => $pinj_bawon,
                'pasiva_hutang_lain' => $n_hutang_lain,
                'modal_sebelum_input' => $modal_input,
                'aktiva_kas_sesudah' => $has_sesudah_post ? $n_kas_sesudah : null,
                'aktiva_tabungan_sesudah' => $has_sesudah_post ? $n_bank_sesudah : null,
                'aktiva_tanah_sesudah' => $has_sesudah_post ? $n_tanah_sesudah : null,
                'aktiva_kendaraan_sesudah' => $has_sesudah_post ? $n_kend_sesudah : null,
                'aktiva_stok_sesudah' => $has_sesudah_post ? $n_stok_sesudah : null,
                'aktiva_lainnya_sesudah' => $has_sesudah_post ? $n_lainnya_sesudah : null,
                'pasiva_hutang_lain_sesudah' => $has_sesudah_post ? $n_hutang_lain_sesudah : null,
                'pasiva_hutang_bank_sesudah' => $has_sesudah_post ? $pinj_bri_sesudah : null,
                'pasiva_pinjaman_bawon_sesudah' => $has_sesudah_post ? $pinj_bawon_sesudah : null,
                'pencairan_kredit' => $pencairan_kredit,
                'penggunaan_dana_kredit' => $penggunaan_dana_kredit,
                'harga_aset_dibeli' => $harga_aset_dibeli,
                'bukti_transaksi_ada' => $bukti_transaksi_ada,
                'perubahan_modal_sesudah' => $perubahan_modal_sesudah,
            ], $plafon_kredit_n, $tujuan_kredit_n);

            $total_aktiva = $neracaEval['sebelum']['total_aktiva'];
            $total_pasiva = $neracaEval['sebelum']['total_pasiva'];
            $total_aktiva_sesudah = $neracaEval['sesudah']['total_aktiva'];
            $total_pasiva_sesudah = $neracaEval['sesudah']['total_pasiva'];

            // Delete old then insert new (tanpa menimpa modal menjadi penyeimbang otomatis)
            $pdo->prepare("DELETE FROM analisa_neraca WHERE id_pengajuan=?")->execute([$id_pengajuan]);

            $stmt = $pdo->prepare("
                INSERT INTO analisa_neraca 
                (id_pengajuan, 
                 aktiva_kas, aktiva_tabungan, aktiva_tanah, aktiva_kendaraan, aktiva_stok, aktiva_lainnya,
                 rincian_tanah_json, rincian_kendaraan_json,
                 pasiva_hutang_bank, pasiva_hutang_bawon, pasiva_hutang_lain, pasiva_modal,
                 modal_sebelum_input, selisih_sebelum, status_neraca_sebelum, total_aktiva, total_pasiva,
                 aktiva_kas_sesudah, aktiva_tabungan_sesudah, aktiva_tanah_sesudah, aktiva_kendaraan_sesudah, aktiva_stok_sesudah, aktiva_lainnya_sesudah,
                 pasiva_hutang_bank_sesudah, pasiva_hutang_lain_sesudah, pasiva_pinjaman_bawon_sesudah, pasiva_modal_sesudah,
                 total_aktiva_sesudah, total_pasiva_sesudah,
                 pencairan_kredit, penggunaan_dana_kredit, harga_aset_dibeli, bukti_transaksi_ada, keterangan_penggunaan_kredit,
                 perubahan_modal_sesudah, selisih_sesudah, status_neraca_sesudah, catatan_neraca_sesudah)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?,
                        ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");

            $catatanNeracaSesStr = implode(' ', (array) ($neracaEval['sesudah']['catatan'] ?? []));
            $stmt->execute([
                $id_pengajuan,
                $neracaEval['sebelum']['kas'],
                $neracaEval['sebelum']['tabungan'],
                $neracaEval['sebelum']['tanah'],
                $neracaEval['sebelum']['kendaraan'],
                $neracaEval['sebelum']['stok'],
                $neracaEval['sebelum']['lainnya'],
                !empty($rincian_tanah) ? json_encode($rincian_tanah, JSON_UNESCAPED_UNICODE) : null,
                !empty($rincian_kendaraan) ? json_encode($rincian_kendaraan, JSON_UNESCAPED_UNICODE) : null,
                $neracaEval['sebelum']['pinjaman_bank_lain'],
                $neracaEval['sebelum']['pinjaman_bawon'],
                $neracaEval['sebelum']['pajak_pbb'],
                $neracaEval['sebelum']['modal'] ?? 0,
                $neracaEval['sebelum']['modal'] ?? 0,
                $neracaEval['sebelum']['selisih'],
                $neracaEval['sebelum']['status'],
                $total_aktiva,
                $total_pasiva,
                $neracaEval['sesudah']['kas'],
                $neracaEval['sesudah']['tabungan'],
                $neracaEval['sesudah']['tanah'],
                $neracaEval['sesudah']['kendaraan'],
                $neracaEval['sesudah']['stok'],
                $neracaEval['sesudah']['lainnya'],
                $neracaEval['sesudah']['pinjaman_bank_lain'],
                $neracaEval['sesudah']['pajak_pbb'],
                $neracaEval['sesudah']['pinjaman_bawon'],
                $neracaEval['sesudah']['modal'],
                $total_aktiva_sesudah,
                $total_pasiva_sesudah,
                $neracaEval['sesudah']['pencairan_kredit'],
                $neracaEval['sesudah']['penggunaan_dana_kredit'],
                $neracaEval['sesudah']['harga_aset_dibeli'] ?? 0,
                $neracaEval['sesudah']['bukti_transaksi_ada'] ? 1 : 0,
                $keterangan_penggunaan_kredit,
                $neracaEval['sesudah']['perubahan_modal'],
                $neracaEval['sesudah']['selisih'],
                $neracaEval['sesudah']['status'],
                $catatanNeracaSesStr,
            ]);

            // --- Upload File Pendukung Neraca (opsional) ---
            if (isset($_FILES['file_pendukung_neraca']) && $_FILES['file_pendukung_neraca']['error'] === UPLOAD_ERR_OK) {
                $uploadDir = __DIR__ . '/../assets/uploads/';
                if (!is_dir($uploadDir)) { mkdir($uploadDir, 0755, true); }

                $neracaFile = $_FILES['file_pendukung_neraca'];
                if ($neracaFile['size'] <= 2 * 1024 * 1024) {
                    $ext = strtolower(pathinfo($neracaFile['name'], PATHINFO_EXTENSION));
                    if (in_array($ext, ['pdf', 'jpg', 'jpeg', 'png', 'webp'])) {
                        $newName = 'neraca_' . $id_pengajuan . '_' . time() . '.' . $ext;
                        if (move_uploaded_file($neracaFile['tmp_name'], $uploadDir . $newName)) {
                            $pdo->prepare("UPDATE pengajuan_kredit SET file_pendukung_neraca=? WHERE id_pengajuan=?")
                                ->execute([$newName, $id_pengajuan]);
                        }
                    }
                }
            }

            // 📋 Log activity untuk audit trail
            log_activity($pdo, $_SESSION['user_id'] ?? 0, 
                "Menyimpan Data Neraca (ID Pengajuan: $id_pengajuan | " . 
                "Sebelum: Aktiva=" . number_format($total_aktiva, 0, ',', '.') . " [{$neracaEval['sebelum']['status']}] | " .
                "Sesudah: Aktiva=" . number_format($total_aktiva_sesudah, 0, ',', '.') . " [{$neracaEval['sesudah']['status']}])");

            $msgNeraca = 'Neraca (Sebelum & Sesudah) berhasil disimpan.';
            $balWarn = ($neracaEval['sesudah']['status'] !== 'SEIMBANG');
            if ($balWarn && $catatanNeracaSesStr !== '') {
                $msgNeraca .= ' PERHATIAN (' . $neracaEval['sesudah']['status'] . '): ' . $catatanNeracaSesStr;
            }
            echo json_encode([
                'success' => true,
                'message' => $msgNeraca,
                'balance_warning' => $balWarn,
                'status_neraca_sebelum' => $neracaEval['sebelum']['status'],
                'status_neraca_sesudah' => $neracaEval['sesudah']['status'],
                'selisih_sebelum' => $neracaEval['sebelum']['selisih'],
                'selisih_sesudah' => $neracaEval['sesudah']['selisih'],
                'data' => $neracaEval,
            ]);
            break;

        // ============================================================
        // SECTION 6: ANALISA 6C (BANKING STANDARD - SCORE 1-5)
        // ============================================================
        // SCORING RULES (WAJIB):
        // 1 = Sangat Baik (best)
        // 2 = Baik
        // 3 = Cukup
        // 4 = Kurang
        // 5 = Sangat Kurang (worst)
        // ============================================================
        case '6c':
            if ($id_pengajuan <= 0) {
                echo json_encode(['success' => false, 'message' => 'Simpan Data Pemohon terlebih dahulu!']);
                exit;
            }

            try {
                // TAHAP 1: Validasi dan Ekstrak Scoring Data
                $scoring_data = [
                    'character' => $_POST['score_character'] ?? null,
                    'capacity' => $_POST['score_capacity'] ?? null,
                    'capital' => $_POST['score_capital'] ?? null,
                    'collateral' => $_POST['score_collateral'] ?? null,
                    'condition' => $_POST['score_condition'] ?? null,
                    'constraint' => $_POST['score_constraint'] ?? null
                ];

                // TAHAP 2: Gunakan Helper Function untuk Hitung 6C
                $hasil_6c = hitung_6c($scoring_data);
                
                // Jika ada error validasi
                if (isset($hasil_6c['error'])) {
                    echo json_encode(['success' => false, 'message' => '❌ ' . $hasil_6c['error']]);
                    exit;
                }

                // TAHAP 3: Extract hasil perhitungan
                $detail = $hasil_6c['detail'];
                $total_score = $hasil_6c['total'];
                $rata_rata_score = $hasil_6c['rata'];
                $klasifikasi_6c = $hasil_6c['klasifikasi'];

                // Catatan & Rekomendasi
                $catatan = trim($_POST['catatan_5c'] ?? '-');
                if (empty($catatan)) $catatan = '-';
                
                $catatan_character = trim($_POST['catatan_character'] ?? '');
                $catatan_capacity = trim($_POST['catatan_capacity'] ?? '');
                $catatan_capital = trim($_POST['catatan_capital'] ?? '');
                $catatan_collateral = trim($_POST['catatan_collateral'] ?? '');
                $catatan_condition = trim($_POST['catatan_condition'] ?? '');
                $catatan_constraint = trim($_POST['catatan_constraint'] ?? '');
                
                // Rekomendasi otomatis berdasarkan helper function
                $rekomendasi = $_POST['rekomendasi_6c'] ?? '';
                if (empty($rekomendasi)) {
                    // Gunakan helper function untuk konsistensi di seluruh sistem
                    $rekomendasi = get_rekomendasi_kelayakan($rata_rata_score);
                }

                // Hitung juga Scoring Terbobot Resmi Bank Wonosobo (Sheet 6 C & SCORE)
                $stmt5cCtx = $pdo->prepare("SELECT repayment_capacity, angsuran_diajukan, jumlah_kredit FROM pengajuan_kredit WHERE id_pengajuan=?");
                $stmt5cCtx->execute([$id_pengajuan]);
                $pk5c = $stmt5cCtx->fetch(PDO::FETCH_ASSOC) ?: [];

                $stmtNer5c = $pdo->prepare("SELECT total_aktiva, pasiva_hutang_bank, pasiva_hutang_bawon, pasiva_hutang_lain FROM analisa_neraca WHERE id_pengajuan=? ORDER BY id_neraca DESC LIMIT 1");
                $stmtNer5c->execute([$id_pengajuan]);
                $ner5c = $stmtNer5c->fetch(PDO::FETCH_ASSOC) ?: [];

                $totKew5c = (float) ($ner5c['pasiva_hutang_bank'] ?? 0) + (float) ($ner5c['pasiva_hutang_bawon'] ?? 0) + (float) ($ner5c['pasiva_hutang_lain'] ?? 0);

                $totTak5c = 0.0;
                foreach (['jaminan_tanah_bangunan', 'jaminan_kendaraan', 'jaminan_emas', 'jaminan_cashcolateral'] as $tblJ) {
                    $stJ = $pdo->prepare("SELECT COALESCE(SUM(nilai_taksasi),0) FROM {$tblJ} WHERE id_pengajuan=?");
                    $stJ->execute([$id_pengajuan]);
                    $totTak5c += (float) $stJ->fetchColumn();
                }

                $scoring5c = hitungScoring5CBankWonosobo([
                    'character_score' => $detail['character']['skor'],
                    'capacity_score' => $detail['capacity']['skor'],
                    'capital_score' => $detail['capital']['skor'],
                    'condition_score' => $detail['condition']['skor'],
                    'collateral_score' => $detail['collateral']['skor'],
                    'repayment_capacity' => (float) ($pk5c['repayment_capacity'] ?? 0),
                    'angsuran' => (float) ($pk5c['angsuran_diajukan'] ?? 0),
                    'total_aktiva' => (float) ($ner5c['total_aktiva'] ?? 0),
                    'total_hutang' => $totKew5c,
                    'nilai_taksasi_jaminan' => $totTak5c,
                    'plafon' => (float) ($pk5c['jumlah_kredit'] ?? 0),
                ]);

                // TAHAP 4: Simpan ke Database (PDO Prepared Statement)
                $pdo->prepare("DELETE FROM analisa_5c WHERE id_pengajuan=?")->execute([$id_pengajuan]);
                
                $stmt = $pdo->prepare("INSERT INTO analisa_5c
                    (id_pengajuan, character_score, capacity_score, capital_score, condition_score, 
                     collateral_score, constraint_score, total_score, weighted_score, keputusan_score,
                     capacity_ratio, capital_ratio, collateral_ratio,
                     catatan_5c,
                     catatan_character, catatan_capacity, catatan_capital, catatan_collateral, 
                     catatan_condition, catatan_constraint_risk, rekomendasi)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                
                $stmt->execute([
                    $id_pengajuan,
                    $detail['character']['skor'],
                    $detail['capacity']['skor'],
                    $detail['capital']['skor'],
                    $detail['condition']['skor'],
                    $detail['collateral']['skor'],
                    $detail['constraint']['skor'],
                    $scoring5c['weighted_score'],
                    $scoring5c['weighted_score'],
                    $scoring5c['keputusan'],
                    $scoring5c['capacity_ratio'],
                    $scoring5c['capital_ratio'],
                    $scoring5c['collateral_ratio'],
                    htmlspecialchars($catatan, ENT_QUOTES, 'UTF-8'),
                    htmlspecialchars($catatan_character, ENT_QUOTES, 'UTF-8'),
                    htmlspecialchars($catatan_capacity, ENT_QUOTES, 'UTF-8'),
                    htmlspecialchars($catatan_capital, ENT_QUOTES, 'UTF-8'),
                    htmlspecialchars($catatan_collateral, ENT_QUOTES, 'UTF-8'),
                    htmlspecialchars($catatan_condition, ENT_QUOTES, 'UTF-8'),
                    htmlspecialchars($catatan_constraint, ENT_QUOTES, 'UTF-8'),
                    htmlspecialchars($rekomendasi, ENT_QUOTES, 'UTF-8')
                ]);

                // TAHAP 5: Log Activity
                log_activity($pdo, $_SESSION['user_id'] ?? 0, 
                    "Menyimpan Analisa 6C (ID Pengajuan: $id_pengajuan | Skor Terbobot: {$scoring5c['weighted_score']} ({$scoring5c['keputusan']}) | Rata-rata 6C: $rata_rata_score | Rekomendasi: $rekomendasi)");

                // TAHAP 6: Response dengan Detail
                echo json_encode([
                    'success' => true, 
                    'message' => '✅ Analisa 6C & Scoring berhasil disimpan!',
                    'data' => [
                        'rata_rata' => $rata_rata_score,
                        'weighted_score' => $scoring5c['weighted_score'],
                        'keputusan_score' => $scoring5c['keputusan'],
                        'scoring_5c' => $scoring5c,
                        'klasifikasi' => $klasifikasi_6c,
                        'rekomendasi' => $rekomendasi,
                        'detail' => $detail
                    ]
                ]);
            }
            catch (Exception $e) {
                logError('save_section 6c error', [
                    'message' => $e->getMessage(),
                    'line' => $e->getLine(),
                    'user_id' => $_SESSION['user_id'] ?? null
                ]);
                echo json_encode(['success' => false, 'message' => '❌ Gagal menyimpan: ' . $e->getMessage()]);
            }
            break;

        // ============================================================
        // SECTION: AGUNAN CASH COLLATERAL
        // ============================================================
        case 'cc_agunan':
            if ($id_pengajuan <= 0) {
                echo json_encode(['success' => false, 'message' => 'Simpan Data Pemohon terlebih dahulu!']);
                exit;
            }

            $pdo->beginTransaction();

            try {
                // Clear old items
                $stmtDel = $pdo->prepare("DELETE FROM jaminan_cashcolateral WHERE id_pengajuan = ?");
                $stmtDel->execute([$id_pengajuan]);

                $agunanList = json_decode($_POST['cc_agunan_json'] ?? '[]', true);
                if (is_array($agunanList) && count($agunanList) > 0) {
                    $stmtIns = $pdo->prepare("INSERT INTO jaminan_cashcolateral 
                        (id_pengajuan, jenis_agunan, nomor_bilyet, nomor_rekening, atas_nama, nilai_nominal, nilai_taksasi, jatuh_tempo, keterangan) 
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
                    
                    foreach ($agunanList as $item) {
                        $jenis = $item['jenis'] ?? 'bilyet_deposito';
                        $nomor_bilyet = $item['nomor_bilyet'] ?? null;
                        if ($nomor_bilyet === '') $nomor_bilyet = null;
                        
                        $nomor_rekening = $item['nomor_rekening'] ?? null;
                        if ($nomor_rekening === '') $nomor_rekening = null;
                        
                        $atas_nama = $item['atas_nama'] ?? null;
                        if ($atas_nama === '') $atas_nama = null;
                        
                        $nominal = floatval($item['nilai_nominal'] ?? 0);
                        $taksasi = floatval($item['nilai_taksasi'] ?? 0);
                        
                        $jatuh_tempo = $item['jatuh_tempo'] ?? null;
                        if ($jatuh_tempo === '') $jatuh_tempo = null;
                        
                        $keterangan = $item['keterangan'] ?? null;
                        if ($keterangan === '') $keterangan = null;

                        $stmtIns->execute([
                            $id_pengajuan, $jenis, $nomor_bilyet, $nomor_rekening, $atas_nama, 
                            $nominal, $taksasi, $jatuh_tempo, $keterangan
                        ]);
                    }
                }

                $pdo->commit();

                // Calculate status kelayakan based on total taksasi vs jumlah_kredit
                $stmtKredit = $pdo->prepare("SELECT jumlah_kredit FROM pengajuan_kredit WHERE id_pengajuan=?");
                $stmtKredit->execute([$id_pengajuan]);
                $jumlah_kredit = floatval($stmtKredit->fetchColumn());

                $stmtT = $pdo->prepare("SELECT SUM(nilai_taksasi) FROM jaminan_cashcolateral WHERE id_pengajuan=?");
                $stmtT->execute([$id_pengajuan]);
                $taksasi = floatval($stmtT->fetchColumn());
                
                $status_kelayakan = ($taksasi >= $jumlah_kredit) ? 'LAYAK' : 'TIDAK LAYAK';
                $pdo->prepare("UPDATE pengajuan_kredit SET status_kelayakan=? WHERE id_pengajuan=?")
                    ->execute([$status_kelayakan, $id_pengajuan]);
                
                log_activity($pdo, $_SESSION['user_id'] ?? 0, "Menyimpan Data Agunan Cash Collateral (ID Pengajuan: $id_pengajuan)");
                echo json_encode(['success' => true, 'message' => '✅ Data Agunan Cash Collateral berhasil disimpan!']);
            } catch (Exception $e) {
                $pdo->rollBack();
                logError('save_section cc_agunan error', ['message' => $e->getMessage()]);
                echo json_encode(['success' => false, 'message' => '❌ Gagal menyimpan agunan: ' . $e->getMessage()]);
            }
            break;

        // ============================================================
        // SECTION 9: Note Analis (Kesimpulan)
        // ============================================================
        case 'kesimpulan':
            if ($id_pengajuan <= 0) {
                echo json_encode(['success' => false, 'message' => 'Simpan Data Pemohon terlebih dahulu!']);
                exit;
            }
            $note_analis = trim($_POST['note_analis'] ?? '');
            
            try {
                $pdo->prepare("UPDATE pengajuan_kredit SET note_analis = ? WHERE id_pengajuan = ? AND " . getAnalisEditableCondition())
                    ->execute([$note_analis, $id_pengajuan]);
                
                log_activity($pdo, $_SESSION['user_id'] ?? 0, "Menyimpan Note Analis pada Kesimpulan (ID Pengajuan: $id_pengajuan)");
                echo json_encode(['success' => true, 'message' => '✅ Note Analis berhasil disimpan!']);
            } catch (Exception $e) {
                logError('save_section kesimpulan error', ['message' => $e->getMessage()]);
                echo json_encode(['success' => false, 'message' => '❌ Gagal menyimpan Note Analis: ' . $e->getMessage()]);
            }
            break;

        // ============================================================
        // SECTION 7: SUBMIT FINAL (draft → proses)
        // ============================================================
        case 'submit':
            if ($id_pengajuan <= 0) {
                echo json_encode(['success' => false, 'message' => 'Simpan Data Pemohon terlebih dahulu!']);
                exit;
            }

            $stmtPreSubmit = $pdo->prepare("SELECT jumlah_kredit, jangka_waktu, nama_debitur, nik, angsuran_diajukan, repayment_capacity, repayment_override_aktif, repayment_override_alasan FROM pengajuan_kredit WHERE id_pengajuan = ?");
            $stmtPreSubmit->execute([$id_pengajuan]);
            $preSubmit = $stmtPreSubmit->fetch(PDO::FETCH_ASSOC);
            if (!$preSubmit) {
                echo json_encode(['success' => false, 'message' => 'Pengajuan tidak ditemukan.']);
                exit;
            }
            if (floatval($preSubmit['jumlah_kredit'] ?? 0) <= 0) {
                echo json_encode(['success' => false, 'message' => 'Lengkapi struktur kredit: jumlah kredit harus lebih dari 0 sebelum submit.']);
                exit;
            }
            if ((int) ($preSubmit['jangka_waktu'] ?? 0) <= 0) {
                echo json_encode(['success' => false, 'message' => 'Lengkapi struktur kredit: jangka waktu harus lebih dari 0 bulan sebelum submit.']);
                exit;
            }
            if (trim((string) ($preSubmit['nama_debitur'] ?? '')) === '' || trim((string) ($preSubmit['nik'] ?? '')) === '') {
                echo json_encode(['success' => false, 'message' => 'Data pemohon (nama & NIK) harus lengkap sebelum submit.']);
                exit;
            }
            
            // VALIDASI REPAYMENT CAPACITY
            $angsuran_diajukan = (float)($preSubmit['angsuran_diajukan'] ?? 0);
            $repayment_capacity = (float)($preSubmit['repayment_capacity'] ?? 0);
            if ($angsuran_diajukan > $repayment_capacity) {
                $overrideInfo = ((int)($preSubmit['repayment_override_aktif'] ?? 0) === 1) ? 
                    " [Status Override Direksi AKTIF: " . htmlspecialchars($preSubmit['repayment_override_alasan'] ?? '') . "]" : "";
                
                echo json_encode([
                    'success' => false, 
                    'message' => 'Gagal Meneruskan: Angsuran kredit (Rp ' . number_format($angsuran_diajukan,0,',','.') . ') melebihi Repayment Capacity maksimal (Rp ' . number_format($repayment_capacity,0,',','.') . ').' . $overrideInfo
                ]);
                exit;
            }

            $pdo->beginTransaction();

            // Check for unresolved revisions
            $stmtRevCheck = $pdo->prepare("SELECT COUNT(*) FROM analysis_revisions WHERE id_pengajuan = ? AND status = 'PENDING'");
            $stmtRevCheck->execute([$id_pengajuan]);
            $pendingRevisions = (int) $stmtRevCheck->fetchColumn();
            
            if ($pendingRevisions > 0) {
                $pdo->rollBack();
                echo json_encode(['success' => false, 'message' => "Masih ada $pendingRevisions revisi yang belum diperbaiki. Selesaikan (simpan) semua tab yang direvisi terlebih dahulu."]);
                exit;
            }

            $stmtLR = $pdo->prepare("SELECT last_reject_level, jumlah_kredit, status_pengajuan FROM pengajuan_kredit WHERE id_pengajuan = ?");
            $stmtLR->execute([$id_pengajuan]);
            $dataRow = $stmtLR->fetch(PDO::FETCH_ASSOC);
            $lr = is_string($dataRow['last_reject_level'] ?? null) ? trim($dataRow['last_reject_level']) : '';
            $jumlah_kredit = $dataRow['jumlah_kredit'] ?? 0;
            $currentStatus = $dataRow['status_pengajuan'] ?? '';

            if ($lr !== '') {
                $targetRole = $lr;
                $skippedRoles = [];
            } else {
                $nextStep = findNextTarget('analis', $pdo, $jumlah_kredit);
                $targetRole = $nextStep['role'];
                $skippedRoles = $nextStep['skipped'];
            }

            if ($currentStatus === 'revisi' || $currentStatus === 'revisi_diajukan') {
                $newSubmitStatus = 'revisi_diajukan';
            } else {
                $newSubmitStatus = enumAllows($pdo, 'pengajuan_kredit', 'status_pengajuan', 'diajukan') ? 'diajukan' : 'proses';
            }
            
            // Validate & sanitize targetRole to prevent truncation
            $targetRole = trim($targetRole);
            if (strlen($targetRole) > 100) {
                logError('save_section submit: targetRole too long', ['targetRole' => $targetRole, 'length' => strlen($targetRole)]);
                throw new Exception("Role name exceeds maximum length (100 chars)");
            }
            
            // Resolve target role considering cuti/fallback rules
            require_once __DIR__ . '/../includes/approval_routing.php';
            $resolvedTarget = resolve_next_active_role($pdo, $targetRole) ?? $targetRole;

            $stmt = $pdo->prepare("UPDATE pengajuan_kredit SET status_pengajuan=?, posisi_saat_ini=?, last_revision_at=NULL, last_revision_by=NULL, last_reject_level=NULL WHERE id_pengajuan=? AND " . ANALIS_DRAFT_LIKE);
            $stmt->execute([$newSubmitStatus, $resolvedTarget, $id_pengajuan]);

            if ($stmt->rowCount() == 0) {
                $pdo->rollBack();
                // Check if application exists but in wrong state
                $stmtCheck = $pdo->prepare("SELECT status_pengajuan FROM pengajuan_kredit WHERE id_pengajuan=?");
                $stmtCheck->execute([$id_pengajuan]);
                $existingStatus = $stmtCheck->fetchColumn();
                
                if ($existingStatus) {
                    logError('save_section submit: invalid status for edit', [
                        'id_pengajuan' => $id_pengajuan,
                        'current_status' => $existingStatus,
                        'editable_statuses' => "'draft','revisi','ditolak','diajukan_ulang','revisi_diajukan'"
                    ]);
                    echo json_encode(['success' => false, 'message' => "Pengajuan dengan status '{$existingStatus}' tidak bisa disubmit. Status harus: draft, revisi, ditolak, atau diajukan_ulang."]);
                } else {
                    echo json_encode(['success' => false, 'message' => 'Pengajuan tidak ditemukan.']);
                }
                exit;
            }

            // Approval record
            $stmt = $pdo->prepare("INSERT INTO approval_kredit (id_pengajuan, id_user, level_approval, keputusan, catatan) VALUES (?, ?, 'analis', 'setuju', 'Pengajuan lengkap.')");
            $stmt->execute([$id_pengajuan, $_SESSION['user_id']]);

            foreach ($skippedRoles as $skippedRole) {
                $stmt = $pdo->prepare("INSERT INTO approval_kredit (id_pengajuan, level_approval, keputusan, catatan, is_auto_skip) VALUES (?, ?, 'eskalasi_otomatis', 'Auto Skip.', 1)");
                $stmt->execute([$id_pengajuan, $skippedRole]);
            }

            // ===== CREATE NOTIFICATIONS FOR NEXT ROLE =====
            // Get users of resolved target role
            $targetRoleUsers = get_active_users_for_role($pdo, $resolvedTarget);
            
            // Create notification for each user in target role
            if (!empty($targetRoleUsers)) {
                foreach ($targetRoleUsers as $user) {
                    createNotification(
                        $user['id_user'],
                        $id_pengajuan,
                        'submitted',
                        'Pengajuan Kredit Baru dari Analis',
                        "Pengajuan kredit a.n {$preSubmit['nama_debitur']} (Rp " . number_format($preSubmit['jumlah_kredit'], 0, ',', '.') . ") telah dikirimkan dari Analis. Silakan lakukan pengecekan dan assessment.",
                        'analis',
                        $resolvedTarget
                    );
                }
            }

            // Log auto-skip if resolved differs from preferred target
            if ($resolvedTarget !== $targetRole) {
                logActivity($_SESSION['user_id'] ?? 0, "Auto-skip on submit: preferred={$targetRole}, routed_to={$resolvedTarget}, pengajuan_id={$id_pengajuan}");
                try {
                    $stmtAuto = $pdo->prepare("INSERT INTO approval_kredit (id_pengajuan, level_approval, keputusan, catatan, is_auto_skip) VALUES (?, ?, 'eskalasi_otomatis', ?, 1)");
                    $stmtAuto->execute([$id_pengajuan, $targetRole, "Auto-skip on submit: routed to {$resolvedTarget}"]);
                } catch (Exception $e) {
                    error_log('Failed to insert auto-skip approval_kredit in save_section: ' . $e->getMessage());
                }
            }

            $pdo->commit();
            echo json_encode(['success' => true, 'message' => 'Pengajuan berhasil disubmit!']);
            break;

        // ============================================================
        // SECTION 8A: ADD AGUNAN FOTO (Multiple Photo Upload)
        // ============================================================
        case 'add_agunan_foto':
            if ($id_pengajuan <= 0) {
                echo json_encode(['success' => false, 'message' => 'ID Pengajuan tidak valid.']);
                exit;
            }

            // Check edit permission
            $stmtCheck = $pdo->prepare("SELECT status FROM pengajuan_kredit WHERE id_pengajuan = ?");
            $stmtCheck->execute([$id_pengajuan]);
            $pengajuan = $stmtCheck->fetch();
            
            if (!$pengajuan || !in_array($pengajuan['status'], ['draft', 'revisi', 'ditolak', 'diajukan_ulang'])) {
                echo json_encode(['success' => false, 'message' => 'Pengajuan dalam status yang tidak bisa diedit.']);
                exit;
            }

            if (empty($_FILES['foto_baru'])) {
                echo json_encode(['success' => false, 'message' => 'File foto belum dipilih.']);
                exit;
            }

            $file = $_FILES['foto_baru'];
            
            // Validate file
            if ($file['error'] !== UPLOAD_ERR_OK) {
                echo json_encode(['success' => false, 'message' => 'Error upload: ' . $file['error']]);
                exit;
            }

            // Validate extension
            $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
            if (!in_array($ext, ['jpg', 'jpeg', 'png'])) {
                echo json_encode(['success' => false, 'message' => 'Format file harus JPG atau PNG.']);
                exit;
            }

            // Validate size (5MB max)
            if ($file['size'] > 5 * 1024 * 1024) {
                echo json_encode(['success' => false, 'message' => 'Ukuran file melebihi 5 MB.']);
                exit;
            }

            // Validate MIME type
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $mime = finfo_file($finfo, $file['tmp_name']);
            finfo_close($finfo);
            
            if (!in_array($mime, ['image/jpeg', 'image/png'])) {
                echo json_encode(['success' => false, 'message' => 'Tipe file tidak valid. Harus JPG atau PNG.']);
                exit;
            }

            // Check max photos count (5 for backward compat, but should be 10 for new uploads)
            $stmtCount = $pdo->prepare("SELECT COUNT(*) as total FROM agunan_foto WHERE id_pengajuan = ?");
            $stmtCount->execute([$id_pengajuan]);
            $photoCount = $stmtCount->fetch(PDO::FETCH_ASSOC)['total'];
            
            if ($photoCount >= 10) {
                echo json_encode(['success' => false, 'message' => 'Sudah mencapai batas maksimum 10 foto agunan.']);
                exit;
            }

            // Move file to uploads directory
            $uploadDir = __DIR__ . '/../assets/uploads/';
            if (!is_dir($uploadDir)) {
                mkdir($uploadDir, 0755, true);
            }

            $newFilename = uniqid('agunan_foto_') . '.' . $ext;
            $filePath = $uploadDir . $newFilename;

            if (!move_uploaded_file($file['tmp_name'], $filePath)) {
                echo json_encode(['success' => false, 'message' => 'Gagal menyimpan file.']);
                exit;
            }

            // Get the last jaminan record to link with (or use null if no jaminan exists yet)
            $stmtJaminan = $pdo->prepare("
                SELECT id_jaminan FROM jaminan_tanah_bangunan WHERE id_pengajuan = ?
                UNION ALL
                SELECT id_jaminan FROM jaminan_kendaraan WHERE id_pengajuan = ?
                LIMIT 1
            ");
            $stmtJaminan->execute([$id_pengajuan, $id_pengajuan]);
            $jaminanRecord = $stmtJaminan->fetch();
            $id_jaminan_for_foto = $jaminanRecord ? $jaminanRecord['id_jaminan'] : null;

            // Insert into agunan_foto
            $keterangan = trim($_POST['keterangan_baru'] ?? '');
            $stmtInsert = $pdo->prepare("
                INSERT INTO agunan_foto (id_jaminan, id_pengajuan, tipe_jaminan, nama_file, ukuran, tipe_file, keterangan, created_at, updated_at)
                VALUES (?, ?, NULL, ?, ?, ?, ?, NOW(), NOW())
            ");
            $stmtInsert->execute([$id_jaminan_for_foto, $id_pengajuan, $newFilename, $file['size'], $mime, $keterangan]);

            echo json_encode(['success' => true, 'message' => 'Foto agunan berhasil diupload.', 'filename' => $newFilename]);
            break;

        // ============================================================
        // SECTION 8B: DELETE AGUNAN FOTO
        // ============================================================
        case 'delete_agunan_foto':
            if ($id_pengajuan <= 0) {
                echo json_encode(['success' => false, 'message' => 'ID Pengajuan tidak valid.']);
                exit;
            }

            // Check edit permission
            $stmtCheck = $pdo->prepare("SELECT status FROM pengajuan_kredit WHERE id_pengajuan = ?");
            $stmtCheck->execute([$id_pengajuan]);
            $pengajuan = $stmtCheck->fetch();
            
            if (!$pengajuan || !in_array($pengajuan['status'], ['draft', 'revisi', 'ditolak', 'diajukan_ulang'])) {
                echo json_encode(['success' => false, 'message' => 'Pengajuan dalam status yang tidak bisa diedit.']);
                exit;
            }

            $foto_id = intval($_POST['foto_id'] ?? 0);
            if ($foto_id <= 0) {
                echo json_encode(['success' => false, 'message' => 'ID Foto tidak valid.']);
                exit;
            }

            // Fetch the foto record to verify ownership and get filename
            $stmtFoto = $pdo->prepare("SELECT nama_file FROM agunan_foto WHERE id = ? AND id_pengajuan = ?");
            $stmtFoto->execute([$foto_id, $id_pengajuan]);
            $fotoRecord = $stmtFoto->fetch();

            if (!$fotoRecord) {
                echo json_encode(['success' => false, 'message' => 'Foto tidak ditemukan.']);
                exit;
            }

            // Delete file from disk
            $filePath = __DIR__ . '/../assets/uploads/' . $fotoRecord['nama_file'];
            if (file_exists($filePath)) {
                @unlink($filePath);
            }

            // Delete record from database
            $stmtDelete = $pdo->prepare("DELETE FROM agunan_foto WHERE id = ? AND id_pengajuan = ?");
            $stmtDelete->execute([$foto_id, $id_pengajuan]);

            echo json_encode(['success' => true, 'message' => 'Foto agunan berhasil dihapus.']);
            break;

        default:
            echo json_encode(['success' => false, 'message' => 'Section tidak valid.']);
    }
}
catch (Exception $e) {
    if ($pdo->inTransaction())
        $pdo->rollBack();
    
    // Log error for debugging
    logError('save_section catch error', [
        'section' => $_POST['section'] ?? 'unknown',
        'message' => $e->getMessage(),
        'code' => $e->getCode(),
        'line' => $e->getLine(),
        'file' => $e->getFile(),
        'user_id' => $_SESSION['user_id'] ?? null
    ]);
    
    echo json_encode(['success' => false, 'message' => 'Error: ' . $e->getMessage()]);
}
