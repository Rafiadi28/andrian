<?php
if (isset($_SERVER['SCRIPT_FILENAME']) && @realpath((string) $_SERVER['SCRIPT_FILENAME']) === @realpath(__FILE__)) {
    http_response_code(403);
    exit;
}

require_once __DIR__ . '/../config/database.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// normalize legacy role names stored in session
if (isset($_SESSION['role']) && $_SESSION['role'] === 'admin') {
    $_SESSION['role'] = 'Superadmin';
}

/**
 * Session hardening with inactivity timeout.
 */
function enforceSessionSecurity()
{
    if (session_status() !== PHP_SESSION_ACTIVE || empty($_SESSION['user_id'])) {
        return;
    }

    $timeout = 1800; // 30 menit
    $last = intval($_SESSION['last_activity'] ?? 0);
    if ($last > 0 && (time() - $last) > $timeout) {
        session_unset();
        session_destroy();
        header("Location: " . BASE_URL . "/auth/login.php?expired=1");
        exit;
    }
    $_SESSION['last_activity'] = time();
}

/**
 * ============ FORMATTING UTILITIES ============
 * Standardized formatting for common data types
 */

/**
 * Format date in standardized Indonesian format
 */
function formatTanggal($date, $format = 'd M Y')
{
    if (empty($date) || $date === '0000-00-00') {
        return '-';
    }
    try {
        return date($format, strtotime($date));
    } catch (Exception $e) {
        return '-';
    }
}

/**
 * Format date with time
 */
function formatTanggalJam($datetime, $format = 'd M Y H:i')
{
    if (empty($datetime) || $datetime === '0000-00-00 00:00:00') {
        return '-';
    }
    try {
        return date($format, strtotime($datetime));
    } catch (Exception $e) {
        return '-';
    }
}

/**
 * Format weight/gram value consistently
 */
function formatBerat($gram)
{
    if (empty($gram) || $gram == 0) {
        return '-';
    }
    return number_format((float)$gram, 3, ',', '.') . ' g';
}

/**
 * Format percentage value
 */
function formatPersen($value)
{
    if (empty($value) || $value == 0) {
        return '0%';
    }
    return number_format((float)$value, 2, ',', '.') . '%';
}

/**
 * Get user friendly status label
 */
function getStatusLabel($status)
{
    $labels = [
        'draft' => 'Draft',
        'diajukan' => 'Diajukan',
        'proses' => 'Proses Review',
        'kasubag' => 'Review Kasubag',
        'kabag' => 'Review Kabag',
        'kadiv' => 'Review Kadiv',
        'direksi' => 'Review Direksi',
        'revisi' => 'Perlu Revisi',
        'ditolak' => 'Ditolak',
        'disetujui' => 'Disetujui',
        'selesai' => 'Selesai',
    ];
    return $labels[$status] ?? $status;
}

/**
 * Get role display name
 */
function getRoleDisplay($role)
{
    $displays = [
        'Superadmin' => 'Admin Sistem',
        'analis' => 'Analis Kredit',
        'kasubag_analis' => 'Kasubag Analis',
        'kabag_kredit' => 'Kabag Kredit',
        'kadiv_bisnis' => 'Kadiv Bisnis',
        'direktur_utama' => 'Direktur Utama',
        'kepatuhan' => 'Dept. Kepatuhan',
    ];
    return $displays[$role] ?? ucwords(str_replace('_', ' ', $role));
}

/**
 * CSRF helpers.
 */
function generateCsrfToken()
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function verifyCsrfToken($token)
{
    return isset($_SESSION['csrf_token'])
        && is_string($token)
        && hash_equals($_SESSION['csrf_token'], $token);
}

/**
 * Normalisasi catatan approval: tanpa tag HTML, panjang terbatas.
 */
function sanitizeApprovalCatatan($text)
{
    $t = trim((string) $text);
    $t = strip_tags($t);
    if (function_exists('mb_substr')) {
        return mb_substr($t, 0, 2000);
    }
    return substr($t, 0, 2000);
}

/**
 * Normalize legacy or variant labels for jenis_pekerjaan into canonical internal codes.
 *
 * Supported canonical values:
 * - umum
 * - pppk
 * - perangkat_desa
 * - kpr
 * - kretamas
 * - cashcolateral
 */
function normalizeJenisPekerjaan(string $jenis): string
{
    $value = trim(strtolower($jenis));
    $value = preg_replace('/\s+/', ' ', $value);

    $map = [
        'umum' => 'umum',
        'pppk' => 'pppk',
        'pegawai pemerintah' => 'pppk',
        'pegawai pemerintah dengan perjanjian kerja' => 'pppk',
        'perangkat desa' => 'perangkat_desa',
        'kepala desa' => 'perangkat_desa',
        'sekdes' => 'perangkat_desa',
        'kaur' => 'perangkat_desa',
        'bpd' => 'perangkat_desa',
        'kpr' => 'kpr',
        'kredit pemilikan rumah' => 'kpr',
        'kredit khusus' => 'kpr',
        'kretamas' => 'kretamas',
        'kredit emas' => 'kretamas',
        'cashcolateral' => 'cashcolateral',
        'cash collateral' => 'cashcolateral',
        'kredit dengan jaminan deposito' => 'cashcolateral',
        'kredit dengan jaminan tabungan' => 'cashcolateral',
        'deposito' => 'cashcolateral',
        'tabungan' => 'cashcolateral',
    ];

    if (isset($map[$value])) {
        return $map[$value];
    }

    if (strpos($value, 'pppk') !== false || strpos($value, 'perjanjian kerja') !== false) {
        return 'pppk';
    }
    if (strpos($value, 'perangkat') !== false
        || strpos($value, 'kepala desa') !== false
        || strpos($value, 'sekdes') !== false
        || strpos($value, 'kaur') !== false
        || strpos($value, 'bpd') !== false) {
        return 'perangkat_desa';
    }
    if (strpos($value, 'kretamas') !== false || strpos($value, 'kredit emas') !== false) {
        return 'kretamas';
    }
    if (strpos($value, 'cash') !== false || strpos($value, 'deposito') !== false || strpos($value, 'tabungan') !== false) {
        return 'cashcolateral';
    }
    if (strpos($value, 'kpr') !== false || strpos($value, 'kredit pemilikan') !== false || strpos($value, 'kredit khusus') !== false) {
        return 'kpr';
    }

    return 'umum';
}

/**
 * MIME yang diizinkan per ekstensi (untuk finfo).
 */
function bankKreditMimeTypesForExtension(string $ext): array
{
    $ext = strtolower($ext);
    $map = [
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png' => ['image/png'],
        'gif' => ['image/gif'],
        'webp' => ['image/webp'],
        'pdf' => ['application/pdf'],
    ];
    return $map[$ext] ?? [];
}

/**
 * Validasi isi file vs ekstensi.
 * - Jika finfo tersedia: MIME wajib diverifikasi (selalu ketat).
 * - Produksi (BK_PRODUCTION): tanpa finfo / finfo gagal â†’ unggahan ditolak.
 * - Development: tanpa finfo â†’ hanya whitelist ekstensi (kompatibilitas lokal).
 *
 * @return string|null null = lolos, string = pesan error
 */
function bankKreditVerifyUploadMime(string $tmpPath, string $originalName): ?string
{
    $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    $allowed = bankKreditMimeTypesForExtension($ext);
    if ($allowed === []) {
        return 'Ekstensi file tidak diperbolehkan.';
    }
    if (!is_readable($tmpPath)) {
        return 'File tidak dapat dibaca.';
    }

    $production = defined('BK_PRODUCTION') && BK_PRODUCTION;

    if (!function_exists('finfo_open')) {
        if ($production) {
            return 'Unggahan di lingkungan produksi memerlukan ekstensi PHP fileinfo. Hubungi administrator.';
        }
        return null;
    }

    $f = finfo_open(FILEINFO_MIME_TYPE);
    if (!$f) {
        if ($production) {
            return 'Tidak dapat memulai verifikasi tipe file (fileinfo). Hubungi administrator.';
        }
        return null;
    }

    $mime = finfo_file($f, $tmpPath);
    finfo_close($f);

    if ($mime === false) {
        return 'Tidak dapat memverifikasi tipe file.';
    }

    if ($mime === 'image/jpg') {
        $mime = 'image/jpeg';
    }

    if (!in_array($mime, $allowed, true)) {
        return 'Isi file tidak sesuai format yang diizinkan (validasi MIME).';
    }

    return null;
}

enforceSessionSecurity();

/**
 * ============ INPUT VALIDATION & SANITIZATION ============
 */

/**
 * Sanitize username input
 */
function sanitizeUsername($username)
{
    $username = trim((string)$username);
    $username = preg_replace('/[^a-zA-Z0-9._\-@]/', '', $username);
    return substr($username, 0, 50);
}

/**
 * Sanitize text input (remove tags, limit length)
 */
function sanitizeText($text, $maxLength = 500)
{
    $text = trim((string)$text);
    $text = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    if (function_exists('mb_substr')) {
        return mb_substr($text, 0, $maxLength);
    }
    return substr($text, 0, $maxLength);
}

/**
 * Sanitize numeric input
 */
function sanitizeNumber($value)
{
    $s = trim((string)$value);
    if ($s === '' || $s === '-' ) {
        return 0.0;
    }

    // Remove all characters except digits, dot, comma, minus
    $s = preg_replace('/[^0-9,\.\-]/u', '', $s);

    // If both dot and comma exist, assume dot=thousands, comma=decimal
    if (strpos($s, '.') !== false && strpos($s, ',') !== false) {
        $s = str_replace('.', '', $s);
        $s = str_replace(',', '.', $s);
    } else {
        // If only dot present, treat dot as thousands separator and remove
        if (strpos($s, '.') !== false && strpos($s, ',') === false) {
            $s = str_replace('.', '', $s);
        }
        // If only comma present, treat comma as decimal separator and convert to dot
        if (strpos($s, ',') !== false && strpos($s, '.') === false) {
            $s = str_replace(',', '.', $s);
        }
    }

    return (float)$s;
}

/**
 * Validate email format
 */
function validateEmail($email)
{
    $email = trim((string)$email);
    return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
}

/**
 * ============ RATE LIMITING ============
 */

/**
 * Check if IP should be rate limited for login attempts
 */
function checkLoginRateLimit()
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    $logDir = __DIR__ . '/../logs';
    if (!is_dir($logDir)) {
        @mkdir($logDir, 0755, true);
    }
    
    $rateFile = $logDir . '/.login_attempts_' . md5($ip);
    $maxAttempts = 5;
    $windowSeconds = 60; // 1 minute
    
    $attempts = [];
    if (file_exists($rateFile)) {
        $contents = @file_get_contents($rateFile);
        if ($contents) {
            $attempts = json_decode($contents, true) ?? [];
            // Clean old attempts
            $attempts = array_filter($attempts, function($t) use ($windowSeconds) {
                return ($t > (time() - $windowSeconds));
            });
        }
    }
    
    if (count($attempts) >= $maxAttempts) {
        return false; // Rate limited
    }
    
    // Record this attempt
    $attempts[] = time();
    @file_put_contents($rateFile, json_encode($attempts));
    return true; // Not rate limited
}

/**
 * Log errors to file for debugging
 */
function logError($message, $context = [])
{
    $logDir = __DIR__ . '/../logs';
    if (!is_dir($logDir)) {
        @mkdir($logDir, 0755, true);
    }
    
    $logFile = $logDir . '/error_' . date('Y-m-d') . '.log';
    $timestamp = date('Y-m-d H:i:s');
    $logMessage = "[$timestamp] $message";
    
    if (!empty($context)) {
        $logMessage .= " | Context: " . json_encode($context);
    }
    
    $logMessage .= "\n";
    @file_put_contents($logFile, $logMessage, FILE_APPEND);
}

function isLoggedIn()
{
    if (!isset($_SESSION['user_id'])) {
        return false;
    }

    static $activeByUser = [];
    $userId = (int) $_SESSION['user_id'];
    if (!array_key_exists($userId, $activeByUser)) {
        global $pdo;
        $stmt = $pdo->prepare("SELECT is_active FROM users WHERE id_user = ?");
        $stmt->execute([$userId]);
        $activeByUser[$userId] = (int) $stmt->fetchColumn() === 1;
    }

    if (!$activeByUser[$userId]) {
        $_SESSION = [];
        return false;
    }

    return true;
}

function requireSameRole($allowed_role)
{
    if (!isLoggedIn()) {
        header("Location: " . BASE_URL . "/auth/login.php");
        exit;
    }
    // Allow Superadmin to access ANY role page
    if ($_SESSION['role'] === 'Superadmin') {
        return;
    }
    if ($_SESSION['role'] !== $allowed_role) {
        header("Location: " . BASE_URL . "/auth/login.php");
        exit;
    }
}

function requireAnyRole($allowed_roles)
{
    if (!isLoggedIn()) {
        header("Location: " . BASE_URL . "/auth/login.php");
        exit;
    }
    // Allow Superadmin to access ANY role page
    if ($_SESSION['role'] === 'Superadmin') {
        return;
    }
    if (!in_array($_SESSION['role'], $allowed_roles)) {
        header("Location: " . BASE_URL . "/auth/login.php");
        exit;
    }
}

function getHierarchy()
{
    // Approval hierarchy chain - must align with posisi_saat_ini column values
    // NOTE: 'selesai' is added by the system when chain ends
    return ['analis', 'kasubag_analis', 'kepatuhan', 'kabag_kredit', 'kadiv_bisnis', 'direktur_utama'];
}

/**
 * Siapa boleh MEMBUKA/VIEW detail pengajuan (semua user login bisa view, read-only)
 */
function canAccessPengajuanDetail(array $pengajuanRow)
{
    if (!isLoggedIn()) {
        return false;
    }
    // Semua user yang login bisa view detail
    return true;
}

/**
 * Siapa boleh MENGEDIT pengajuan (restricted edit access)
 * - Superadmin: semua
 * - analis: hanya pengajuan yang diinput sendiri
 * - Pejabat rantai approval + kepatuhan + support roles: semua (untuk keperluan review)
 */
function canEditPengajuan(array $pengajuanRow)
{
    if (!isLoggedIn()) {
        return false;
    }
    $role = $_SESSION['role'] ?? '';
    if ($role === 'Superadmin') {
        return true;
    }
    if ($role === 'analis') {
        return isset($pengajuanRow['input_by'])
            && (int)$pengajuanRow['input_by'] === (int)($_SESSION['user_id'] ?? 0);
    }
    $chainSansAnalis = array_values(array_filter(getHierarchy(), static function ($r) {
        return $r !== 'analis';
    }));
    $allowed = array_merge($chainSansAnalis, ['kadiv_bisnis', 'kasubag_analis']);
    return in_array($role, $allowed, true);
}

/**
 * Get maximum approval level based on loan amount
 * Ketentuan:
 * - Pengajuan < 500 juta: maksimal approval hanya sampai kadiv_bisnis
 * - Pengajuan >= 500 juta: approval sampai direktur_utama
 */
function getMaxApprovalLevel($jumlah_kredit)
{
    $THRESHOLD_AMOUNT = 500000000; // 500 juta
    
    if ($jumlah_kredit < $THRESHOLD_AMOUNT) {
        return 'kadiv_bisnis'; // Stop at Kadiv Bisnis for amounts < 500M
    }
    return 'direktur_utama'; // Continue to Direktur Utama for amounts >= 500M
}

function isKasubagActive(PDO $pdo): bool
{
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE role = 'kasubag_analis' AND status_jabatan = 'aktif' AND is_active = 1");
    $stmt->execute();
    return ((int)$stmt->fetchColumn() > 0);
}

function hasInactiveApprovalSubordinate(PDO $pdo): bool
{
    $subordinate_roles = ['kasubag_analis', 'kabag_kredit', 'kadiv_bisnis'];
    foreach ($subordinate_roles as $role) {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE role = ? AND status_jabatan = 'aktif' AND is_active = 1");
        $stmt->execute([$role]);
        if ((int)$stmt->fetchColumn() === 0) {
            return true;
        }
    }
    return false;
}

/**
 * Determine the effective final approval level based on loan amount.
 * ATURAN BISNIS: Direktur Utama HANYA masuk jika plafon >= 500 juta.
 * Status cuti pejabat TIDAK mempengaruhi level approval maksimum.
 */
function getEffectiveMaxApprovalLevel(PDO $pdo, $jumlah_kredit)
{
    // Approval threshold is based solely on loan amount.
    // Cuti pejabat TIDAK mengubah level approval maksimum.
    return getMaxApprovalLevel($jumlah_kredit);
}

function isRoleActive(PDO $pdo, string $role): bool
{
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE role = ? AND status_jabatan = 'aktif' AND is_active = 1");
    $stmt->execute([$role]);
    return ((int)$stmt->fetchColumn() > 0);
}

function getApprovalChainRoles(PDO $pdo, $jumlah_kredit)
{
    $chain = ['analis'];
    $currentRole = 'analis';

    while (true) {
        $nextStep = findNextTarget($currentRole, $pdo, $jumlah_kredit);
        if (!is_array($nextStep) || !isset($nextStep['role']) || $nextStep['role'] === 'selesai') {
            break;
        }
        if (in_array($nextStep['role'], $chain, true)) {
            break;
        }
        $chain[] = $nextStep['role'];
        $currentRole = $nextStep['role'];
    }

    return $chain;
}

function buildPrintSignatureSequence(array $approvalMap, array $pejabatByRole = [], array $roleDisplayTitles = []): array
{
    // ATURAN BISNIS: TTD sequence dibangun dari approval records yang ada.
    // Direktur Utama HANYA muncul jika ada approval record (karena plafon >= 500 juta).
    // TIDAK ADA logic "Pengganti" — Direktur Utama BUKAN pengganti pejabat cuti.
    $stageOrder = ['analis', 'kasubag_analis', 'kabag_kredit', 'kadiv_bisnis', 'direktur_utama'];
    $sequence = [];
    $seenRoles = [];
    $directorFinalEntry = null;

    $legacyAliases = [
        'kabag' => 'kabag_kredit',
        'kasubag' => 'kasubag_analis',
        'kabag_analis' => 'kabag_kredit',
        'kadiv' => 'kadiv_bisnis',
        'kadiv_kredit' => 'kadiv_bisnis',
        'direksi' => 'direktur_utama',
    ];

    foreach ($stageOrder as $stageRole) {
        if (!isset($approvalMap[$stageRole])) {
            continue;
        }

        $entry = $approvalMap[$stageRole];
        $approverRole = strtolower(trim((string)($entry['role_approver'] ?? $entry['level_approval'] ?? '')));
        $approverRole = $legacyAliases[$approverRole] ?? $approverRole;

        // Direktur Utama selalu di posisi terakhir
        if ($stageRole === 'direktur_utama') {
            $directorFinalEntry = $entry;
            continue;
        }

        // Jika approval di level ini dilakukan oleh Direktur (legacy data),
        // simpan sebagai director entry, jangan tampilkan di posisi subordinate
        if (in_array($approverRole, ['direktur_utama', 'direksi'], true)) {
            if ($directorFinalEntry === null) {
                $directorFinalEntry = $entry;
            }
            continue;
        }

        if (isset($seenRoles[$stageRole])) {
            continue;
        }

        $roleInfo = $pejabatByRole[$stageRole] ?? null;
        $jabatanTampil = $roleInfo['jabatan'] ?? ($roleDisplayTitles[$stageRole] ?? ucwords(str_replace('_', ' ', $stageRole)));
        $namaTampil = $roleInfo['nama'] ?? ($entry['nama_approver'] ?? '');

        $sequence[] = [
            'id_pejabat' => $roleInfo['id_pejabat'] ?? null,
            'role' => $stageRole,
            'stage_role' => $stageRole,
            'nama' => $namaTampil,
            'jabatan' => $jabatanTampil,
            'tanda_tangan' => $roleInfo['tanda_tangan'] ?? null,
            'stempel' => $roleInfo['stempel'] ?? null,
            'approval_entry' => $entry,
            'acting_for' => '',
            'original_role' => $stageRole,
            'display_title' => $roleDisplayTitles[$stageRole] ?? $jabatanTampil,
        ];
        $seenRoles[$stageRole] = true;
    }

    // Direktur Utama selalu di urutan TERAKHIR, tanpa keterangan "Pengganti"
    if ($directorFinalEntry !== null && !isset($seenRoles['direktur_utama'])) {
        $directorInfo = $pejabatByRole['direktur_utama'] ?? null;
        $directorNama = $directorInfo['nama'] ?? ($directorFinalEntry['nama_approver'] ?? 'Direktur Utama');

        $sequence[] = [
            'id_pejabat' => $directorInfo['id_pejabat'] ?? null,
            'role' => 'direktur_utama',
            'stage_role' => 'direktur_utama',
            'nama' => $directorNama,
            'jabatan' => 'Direktur Utama',
            'tanda_tangan' => $directorInfo['tanda_tangan'] ?? null,
            'stempel' => $directorInfo['stempel'] ?? null,
            'approval_entry' => $directorFinalEntry,
            'acting_for' => '',
            'original_role' => 'direktur_utama',
            'display_title' => 'Direktur Utama',
        ];
        $seenRoles['direktur_utama'] = true;
    }

    return $sequence;
}

function findNextTarget($currentRole, $pdo, $jumlah_kredit = null)
{
    $hierarchy = getHierarchy();
    $currentIndex = array_search($currentRole, $hierarchy);
    
    if ($currentIndex === false || $currentIndex >= count($hierarchy) - 1) {
        return ['role' => 'selesai', 'skipped' => []];
    }

    // Check if current role is the maximum approval level allowed for this amount
    if ($jumlah_kredit !== null) {
        $maxLevel = getEffectiveMaxApprovalLevel($pdo, $jumlah_kredit);
        $maxIndex = array_search($maxLevel, $hierarchy);
        
        if ($maxIndex !== false && $currentIndex >= $maxIndex) {
            return ['role' => 'selesai', 'skipped' => []];
        }
    }

    $skipped = [];
    for ($i = $currentIndex + 1; $i < count($hierarchy); $i++) {
        $role = $hierarchy[$i];

        if (isRoleActive($pdo, $role)) {
            return ['role' => $role, 'skipped' => $skipped];
        }

        $skipped[] = $role;
    }

    return ['role' => 'selesai', 'skipped' => $skipped];
}

/**
 * Audit log related functions
 */

function auditLog($pdo, $userId, $activity)
{
    try {
        $stmt = $pdo->prepare("INSERT INTO audit_log (id_user, aktivitas) VALUES (?, ?)");
        $stmt->execute([$userId, $activity]);
    } catch (Exception $e) {
        error_log('auditLog failed: ' . $e->getMessage());
    }
}

/**
 * Enhanced audit logging with details
 */
function auditLogDetail($pdo, $userId, $activity, $details = [])
{
    $activityText = $activity;
    if (!empty($details)) {
        $activityText .= ' | ' . json_encode($details, JSON_UNESCAPED_UNICODE);
    }
    return auditLog($pdo, $userId, $activityText);
}

/**
 * Check whether an ENUM column allows a given value.
 * Returns true if the column exists and the enum contains the value.
 */
function enumAllows($pdo, $table, $column, $value)
{
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM {$table} LIKE '{$column}'");
        $col = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$col || empty($col['Type'])) return false;
        if (preg_match("/enum\((.*)\)/i", $col['Type'], $m)) {
            $inside = $m[1];
            $parts = str_getcsv($inside, ',', "'");
            foreach ($parts as $p) {
                if (trim($p, "'\"") === $value) return true;
            }
        }
    } catch (Exception $e) {
        return false;
    }
    return false;
}

function formatRupiah($angka)
{
    if ($angka === null || $angka === '') {
        return 'Rp 0';
    }

    $s = trim((string) $angka);
    if ($s === '' || $s === '-' || $s === '+') {
        return 'Rp 0';
    }

    // Remove currency symbols and spacing, keep only digits and separators
    $s = preg_replace('/[^0-9,\.\-]/u', '', $s);
    if ($s === '' || $s === '-' || $s === ',' || $s === '.' || $s === '-,' || $s === '-.') {
        return 'Rp 0';
    }

    $negative = false;
    if (strpos($s, '-') === 0) {
        $negative = true;
        $s = substr($s, 1);
    }

    $hasDot = strpos($s, '.') !== false;
    $hasComma = strpos($s, ',') !== false;

    if ($hasDot && $hasComma) {
        $lastDot = strrpos($s, '.');
        $lastComma = strrpos($s, ',');

        if ($lastDot > $lastComma) {
            // Format seperti 1.234,56 atau 1,234.56 -> decimal point adalah yang terakhir
            $s = str_replace(',', '', $s);
        } else {
            // Format seperti 1.234,56 -> decimal comma
            $s = str_replace('.', '', $s);
            $s = str_replace(',', '.', $s);
        }
    } elseif ($hasDot) {
        $parts = explode('.', $s);
        if (count($parts) > 2) {
            $s = implode('', $parts);
        } else {
            $last = end($parts);
            if (count($parts) > 1 && strlen($last) === 3) {
                $s = implode('', $parts);
            }
        }
    } elseif ($hasComma) {
        $parts = explode(',', $s);
        if (count($parts) > 2) {
            $s = implode('', $parts);
        } else {
            $last = end($parts);
            if (count($parts) > 1 && strlen($last) === 3) {
                $s = implode('', $parts);
            } else {
                $s = str_replace(',', '.', $s);
            }
        }
    }

    if ($s === '' || $s === '-' || $s === '.' || $s === ',') {
        return 'Rp 0';
    }

    $num = (float) $s;
    if (!is_finite($num)) {
        return 'Rp 0';
    }

    if ($negative) {
        $num = -$num;
    }

    return 'Rp ' . number_format($num, 0, ',', '.');
}

function parseRupiahValue($value)
{
    if ($value === null || $value === '') {
        return 0.0;
    }

    if (is_int($value) || is_float($value)) {
        return (float) $value;
    }

    $str = trim((string) $value);
    if ($str === '') {
        return 0.0;
    }

    if (is_numeric($str)) {
        return (float) $str;
    }

    $clean = strtoupper($str);
    $clean = preg_replace('/\s+/', '', $clean);
    $clean = str_replace(['RP', 'IDR', 'USD', 'EUR'], '', $clean);

    if (strpos($clean, ',') !== false && strpos($clean, '.') !== false) {
        $clean = str_replace('.', '', $clean);
        $clean = str_replace(',', '.', $clean);
    } 
    elseif (strpos($clean, ',') !== false) {
        $clean = str_replace(',', '.', $clean);
    }
    elseif (strpos($clean, '.') !== false) {
        $parts = explode('.', $clean);
        $lastPart = end($parts);
        if (count($parts) > 2 || strlen($lastPart) === 3) {
            $clean = str_replace('.', '', $clean);
        }
    }

    $clean = preg_replace('/(?!^-)[^0-9.]/', '', $clean);
    return ((float) $clean) ?: 0.0;
}

/**
 * Label status_pengajuan yang selaras dengan posisi approval (tahap workflow).
 * UPDATED: Kepatuhan role maps to 'kepatuhan' status
 */
function statusPengajuanForPipelinePosition($role_posisi)
{
    $map = [
        'kasubag_analis' => 'kasubag',
        'kepatuhan' => 'kepatuhan',
        'kabag_kredit' => 'kabag',
        'kadiv_bisnis' => 'kadiv',
        'direktur_utama' => 'direksi',
    ];
    return $map[$role_posisi] ?? 'proses';
}

/**
 * Status yang dianggap "sedang dalam alur persetujuan" untuk inbox approver.
 * UPDATED: Include 'kepatuhan' status
 */
function pengajuanStatusesActivePipeline()
{
    return ['proses', 'diajukan', 'diajukan_ulang', 'revisi_diajukan', 'kasubag', 'kepatuhan', 'kabag', 'kadiv', 'direksi'];
}

/** Untuk disisipkan aman ke SQL IN (...) â€” nilai berasal dari kode, bukan input pengguna. */
function pengajuanStatusesActivePipelineSqlIn()
{
    return "'" . implode("','", pengajuanStatusesActivePipeline()) . "'";
}

/**
 * Check if compliance assessment (assessment_kepatuhan) has been completed for an application
 * Returns: ['exists' => bool, 'is_complete' => bool, 'message' => string]
 */
function checkComplianceAssessmentStatus($pdo, $id_pengajuan)
{
    try {
        $stmt = $pdo->prepare("SELECT id_assessment, checklist_data, kesimpulan FROM assessment_kepatuhan WHERE id_pengajuan = ?");
        $stmt->execute([$id_pengajuan]);
        $assessment = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$assessment) {
            return [
                'exists' => false,
                'is_complete' => false,
                'message' => 'Kepatuhan belum melakukan assessment untuk pengajuan ini.'
            ];
        }
        
        // Check if assessment has substantive data (not just empty/incomplete)
        $checklist = json_decode($assessment['checklist_data'], true);
        $has_checklist = !empty($checklist) && is_array($checklist) && count($checklist) > 0;
        $has_conclusion = !empty($assessment['kesimpulan']) && strlen(trim($assessment['kesimpulan'])) > 0;
        
        if (!$has_checklist && !$has_conclusion) {
            return [
                'exists' => true,
                'is_complete' => false,
                'message' => 'Assessment kepatuhan masih kosong atau belum lengkap. Silakan tunggu kepatuhan menyelesaikan assessment.'
            ];
        }
        
        return [
            'exists' => true,
            'is_complete' => true,
            'message' => 'Assessment kepatuhan sudah lengkap.'
        ];
    } catch (Exception $e) {
        return [
            'exists' => false,
            'is_complete' => false,
            'message' => 'Error checking assessment: ' . $e->getMessage()
        ];
    }
}

/**
 * Process an approval decision in a safe transactional way.
 * Actions: 'setuju' | 'revisi' | 'tolak' | 'kirim_ulang'
 * Returns array: ['success'=>bool, 'message'=>string]
 */
function processApproval($pdo, $id_pengajuan, $role, $user_id, $keputusan, $catatan, $revisi_tabs = [], $revisi_bagian = [])
{
    $catatan = sanitizeApprovalCatatan($catatan);
    try {
        $pdo->beginTransaction();

        // Lock row
        $stmt = $pdo->prepare("SELECT * FROM pengajuan_kredit WHERE id_pengajuan = ? FOR UPDATE");
        $stmt->execute([$id_pengajuan]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'Pengajuan tidak ditemukan.'];
        }

        // Anti-bypass: role pemroses harus sesuai posisi saat ini.
        if ($role !== 'Superadmin' && ($row['posisi_saat_ini'] ?? '') !== $role) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'Pengajuan tidak berada pada antrian role Anda.'];
        }

        $masterDoc = getLatestMasterDocument($pdo, (int) $id_pengajuan);
        $masterDocId = $masterDoc ? (int) $masterDoc['id_dokumen'] : null;
        $masterVer = $masterDoc ? (int) $masterDoc['version_number'] : null;

        // ============================================================
        // COMPLIANCE ASSESSMENT VALIDATION â€” DISABLED
        // Kepatuhan removed from approval chain per workflow update.
        // Existing assessment_kepatuhan data preserved for audit.
        // ============================================================

        // Normalize keputusan
        $k = strtolower(trim($keputusan));

        if ($k === 'setuju') {
            // Pass jumlah_kredit to determine max approval level based on amount
            $nextStep = findNextTarget($role, $pdo, $row['jumlah_kredit']);
            $targetRole = is_array($nextStep) && isset($nextStep['role']) ? $nextStep['role'] : $nextStep;
            $skippedRoles = is_array($nextStep) && isset($nextStep['skipped']) ? $nextStep['skipped'] : [];

            if ($targetRole === 'selesai') {
                $newStatus = 'disetujui';
                $newPos = 'selesai';
            } else {
                $candidate = statusPengajuanForPipelinePosition($targetRole);
                $newStatus = enumAllows($pdo, 'pengajuan_kredit', 'status_pengajuan', $candidate) ? $candidate : 'proses';
                $newPos = $targetRole;
            }

            // Resolve final position considering cuti/fallback rules
            require_once __DIR__ . '/approval_routing.php';
            $finalPos = $newPos === 'selesai' ? 'selesai' : (resolve_next_active_role($pdo, $newPos) ?? $newPos);

            $u = $pdo->prepare("UPDATE pengajuan_kredit SET status_pengajuan = ?, posisi_saat_ini = ?, master_version_checked = COALESCE(?, master_version_checked) WHERE id_pengajuan = ?");
            $u->execute([$newStatus, $finalPos, $masterVer, $id_pengajuan]);

            $log = $pdo->prepare("INSERT INTO approval_kredit (id_pengajuan, id_user, level_approval, keputusan, catatan, master_doc_id, master_version) VALUES (?, ?, ?, 'setuju', ?, ?, ?)");
            $log->execute([$id_pengajuan, $user_id, $role, $catatan, $masterDocId, $masterVer]);

            $histStatus = ($finalPos === 'selesai') ? 'Disetujui' : 'Dalam Pemeriksaan';
            $histAct = ($finalPos === 'selesai') ? 'Menyetujui pengajuan (Final)' : ('Menyetujui & meneruskan ke ' . getRoleDisplay($finalPos));
            recordPengajuanStatusHistory($pdo, (int) $id_pengajuan, (int) $user_id, (string) $role, $histAct, $histStatus, $catatan);

            // log skipped roles if any
            foreach ($skippedRoles as $sr) {
                $s = $pdo->prepare("INSERT INTO approval_kredit (id_pengajuan, level_approval, keputusan, catatan, is_auto_skip) VALUES (?, ?, 'eskalasi_otomatis', 'Pejabat berhalangan. Diteruskan.', 1)");
                $s->execute([$id_pengajuan, $sr]);
            }

            // ===== CREATE NOTIFICATIONS FOR NEXT ROLE(S) =====
            if ($finalPos !== 'selesai') {
                // Get users of next role (resolved with fallback)
                $nextRoleUsers = get_active_users_for_role($pdo, $finalPos);

                // Get pengajuan info for notification message
                $stmtPK = $pdo->prepare("SELECT nama_debitur, jumlah_kredit FROM pengajuan_kredit WHERE id_pengajuan = ?");
                $stmtPK->execute([$id_pengajuan]);
                $pkInfo = $stmtPK->fetch(PDO::FETCH_ASSOC);

                // Create notification for each user in next role
                if (!empty($nextRoleUsers) && $pkInfo) {
                    $role_display = getRoleDisplay($role);
                    $next_role_display = getRoleDisplay($finalPos);

                    foreach ($nextRoleUsers as $user) {
                        createNotification(
                            $user['id_user'],
                            $id_pengajuan,
                            'auto_routed',
                            "Pengajuan Dikirim ke " . $next_role_display,
                            "Pengajuan kredit a.n {$pkInfo['nama_debitur']} (Rp " . number_format($pkInfo['jumlah_kredit'], 0, ',', '.') . ") telah disetujui oleh {$role_display} dan siap untuk proses {$next_role_display}.",
                            $role,
                            $finalPos
                        );
                    }
                }
                // Log auto-skip if final differs from preferred
                if ($finalPos !== $newPos) {
                    $msg = "Auto-skip routing in approval: preferred={$newPos}, routed_to={$finalPos}, pengajuan_id={$id_pengajuan}";
                    logActivity($_SESSION['user_id'] ?? $user_id, $msg);
                    try {
                        $stmtAuto = $pdo->prepare("INSERT INTO approval_kredit (id_pengajuan, level_approval, keputusan, catatan, is_auto_skip) VALUES (?, ?, 'eskalasi_otomatis', ?, 1)");
                        $stmtAuto->execute([$id_pengajuan, $newPos, "Auto-skip: routed to {$finalPos}"]);
                    } catch (Exception $e) {
                        // don't break flow for logging failures
                        error_log('Failed to insert auto-skip approval_kredit: ' . $e->getMessage());
                    }
                }
            } else {
                // Notify original analis that application is completed
                $stmtAnalis = $pdo->prepare("
                    SELECT DISTINCT u.id_user 
                    FROM users u
                    LEFT JOIN approval_kredit ak ON u.id_user = ak.id_user AND ak.id_pengajuan = ?
                    WHERE u.role = 'analis' AND u.is_active = 1 AND ak.level_approval = 'analis' LIMIT 1
                ");
                $stmtAnalis->execute([$id_pengajuan]);
                $analisId = $stmtAnalis->fetchColumn();
                
                if ($analisId) {
                    $stmtPK = $pdo->prepare("SELECT nama_debitur, jumlah_kredit FROM pengajuan_kredit WHERE id_pengajuan = ?");
                    $stmtPK->execute([$id_pengajuan]);
                    $pkInfo = $stmtPK->fetch(PDO::FETCH_ASSOC);
                    
                    if ($pkInfo) {
                        createNotification(
                            $analisId,
                            $id_pengajuan,
                            'completed',
                            "Pengajuan Kredit Disetujui",
                            "Pengajuan kredit a.n {$pkInfo['nama_debitur']} (Rp " . number_format($pkInfo['jumlah_kredit'], 0, ',', '.') . ") telah disetujui seluruhnya dan berhasil diproses.",
                            $role,
                            'analis'
                        );
                    }
                }
            }

            $pdo->commit();
            return ['success' => true, 'message' => 'Pengajuan disetujui dan diteruskan ke ' . strtoupper($newPos)];
        }

        if ($k === 'revisi') {
            // Logika baru: Revisi dari Kabag/Kadiv akan turun ke kasubag_analis.
            // Namun, jika kasubag_analis sedang cuti/tidak aktif, langsung lompat ke analis.
            $targetPosisi = 'analis';
            $targetStatus = 'revisi';
            
            if ($role === 'kabag_kredit' || $role === 'kadiv_bisnis' || $role === 'direktur_utama') {
                // Cek apakah kasubag_analis aktif
                $stmtKasubag = $pdo->prepare("SELECT COUNT(*) FROM users WHERE role = 'kasubag_analis' AND status_jabatan = 'aktif' AND is_active = 1");
                $stmtKasubag->execute();
                $isKasubagAktif = (int)$stmtKasubag->fetchColumn() > 0;
                
                if ($isKasubagAktif) {
                    $targetPosisi = 'kasubag_analis';
                    $targetStatus = 'kasubag';
                }
            }

            // Mark for revision. Preserve old data.
            if (enumAllows($pdo, 'pengajuan_kredit', 'status_pengajuan', 'revisi')) {
                $upd = $pdo->prepare("UPDATE pengajuan_kredit SET status_pengajuan = ?, posisi_saat_ini = ?, revision_count = COALESCE(revision_count,0) + 1, last_revision_at = NOW(), last_revision_by = ? , last_reject_level = ? WHERE id_pengajuan = ?");
                $upd->execute([$targetStatus, $targetPosisi, $user_id, $role, $id_pengajuan]);
            } else {
                $pdo->rollBack();
                return ['success' => false, 'message' => 'Kolom status_pengajuan tidak mendukung nilai revisi'];
            }

            $bagianStr = !empty($revisi_bagian) ? implode(', ', array_map('strip_tags', (array) $revisi_bagian)) : null;
            $log = $pdo->prepare("INSERT INTO approval_kredit (id_pengajuan, id_user, level_approval, keputusan, catatan, master_doc_id, master_version, revisi_bagian) VALUES (?, ?, ?, 'revisi', ?, ?, ?, ?)");
            $log->execute([$id_pengajuan, $user_id, $role, $catatan, $masterDocId, $masterVer, $bagianStr]);

            $revAct = 'Meminta revisi' . ($bagianStr ? (' (' . $bagianStr . ')') : '');
            recordPengajuanStatusHistory($pdo, (int) $id_pengajuan, (int) $user_id, (string) $role, $revAct, 'Perlu Revisi', $catatan);

            // Store revision note into pengajuan_kredit.catatan_revisi if exists
            try {
                $pdo->prepare("UPDATE pengajuan_kredit SET catatan_revisi = ? WHERE id_pengajuan = ?")->execute([$catatan, $id_pengajuan]);
            } catch (Exception $e) {
                // ignore if column not exists
            }

            // ===== CREATE NOTIFICATION FOR TARGET REVISION =====
            if ($targetPosisi === 'analis') {
                $stmtTarget = $pdo->prepare("
                    SELECT DISTINCT u.id_user 
                    FROM users u
                    LEFT JOIN approval_kredit ak ON u.id_user = ak.id_user AND ak.id_pengajuan = ?
                    WHERE u.role = 'analis' AND u.is_active = 1 AND ak.level_approval = 'analis' LIMIT 1
                ");
                $stmtTarget->execute([$id_pengajuan]);
                $targetUsers = [$stmtTarget->fetchColumn()];
            } else {
                $stmtTarget = $pdo->prepare("SELECT id_user FROM users WHERE role = ? AND status_jabatan = 'aktif' AND is_active = 1");
                $stmtTarget->execute([$targetPosisi]);
                $targetUsers = $stmtTarget->fetchAll(PDO::FETCH_COLUMN);
            }
            
            foreach ($targetUsers as $targetUserId) {
                if ($targetUserId) {
                    $stmtPK = $pdo->prepare("SELECT nama_debitur FROM pengajuan_kredit WHERE id_pengajuan = ?");
                    $stmtPK->execute([$id_pengajuan]);
                    $pkInfo = $stmtPK->fetch(PDO::FETCH_ASSOC);
                    
                    if ($pkInfo) {
                        $role_display = getRoleDisplay($role);
                        createNotification(
                            $targetUserId,
                            $id_pengajuan,
                            'revised',
                            "Pengajuan Perlu Revisi dari " . $role_display,
                            "Pengajuan kredit a.n {$pkInfo['nama_debitur']} perlu dilakukan revisi oleh {$role_display}. Catatan revisi: " . substr($catatan, 0, 100) . "...",
                            $role,
                            $targetPosisi
                        );
                    }
                }
            }

            // ===== UPDATE CHECKPOINTS & REVISIONS =====
            $all_tabs = ['pemohon', 'usaha', 'penghasilan', 'struktur', 'neraca', 'agunan', '6c', 'scoring'];
            
            if (!empty($revisi_tabs)) {
                foreach ($all_tabs as $t) {
                    if (in_array($t, $revisi_tabs)) {
                        // Mark as REVISION and create PENDING revision note
                        $pdo->prepare("INSERT INTO analysis_checkpoints (id_pengajuan, tab_name, status) VALUES (?, ?, 'REVISION') ON DUPLICATE KEY UPDATE status = 'REVISION'")->execute([$id_pengajuan, $t]);
                        $pdo->prepare("INSERT INTO analysis_revisions (id_pengajuan, tab_name, revision_note, status, requested_by) VALUES (?, ?, ?, 'PENDING', ?)")->execute([$id_pengajuan, $t, $catatan, $user_id]);
                    } else {
                        // Mark unselected tabs as APPROVED so they are locked for the Analis
                        $pdo->prepare("INSERT INTO analysis_checkpoints (id_pengajuan, tab_name, status) VALUES (?, ?, 'APPROVED') ON DUPLICATE KEY UPDATE status = 'APPROVED'")->execute([$id_pengajuan, $t]);
                    }
                }
            } else {
                // Fallback if no tabs selected (legacy or missing UI): unlock all tabs
                foreach ($all_tabs as $t) {
                    $pdo->prepare("INSERT INTO analysis_checkpoints (id_pengajuan, tab_name, status) VALUES (?, ?, 'REVISION') ON DUPLICATE KEY UPDATE status = 'REVISION'")->execute([$id_pengajuan, $t]);
                }
                $pdo->prepare("INSERT INTO analysis_revisions (id_pengajuan, tab_name, revision_note, status, requested_by) VALUES (?, 'pemohon', ?, 'PENDING', ?)")->execute([$id_pengajuan, $catatan, $user_id]);
            }

            auditLog($pdo, $user_id, "Mengirim revisi (ID: $id_pengajuan) oleh $role");
            $pdo->commit();
            return ['success' => true, 'message' => 'Pengajuan dikembalikan untuk revisi ke analis.'];
        }

        if ($k === 'tolak') {
            // Mark as rejected and return to analis for edit (but status ditolak)
            $upd = $pdo->prepare("UPDATE pengajuan_kredit SET status_pengajuan = 'ditolak', posisi_saat_ini = 'analis', last_reject_level = ? WHERE id_pengajuan = ?");
            $upd->execute([$role, $id_pengajuan]);

            $log = $pdo->prepare("INSERT INTO approval_kredit (id_pengajuan, id_user, level_approval, keputusan, catatan, master_doc_id, master_version) VALUES (?, ?, ?, 'tolak', ?, ?, ?)");
            $log->execute([$id_pengajuan, $user_id, $role, $catatan, $masterDocId, $masterVer]);
            recordPengajuanStatusHistory($pdo, (int) $id_pengajuan, (int) $user_id, (string) $role, 'Menolak pengajuan', 'Ditolak', $catatan);

            // Store rejection note if column exists
            try {
                $pdo->prepare("UPDATE pengajuan_kredit SET alasan_penolakan = ? WHERE id_pengajuan = ?")->execute([$catatan, $id_pengajuan]);
            } catch (Exception $e) {
            }

            // ===== CREATE NOTIFICATION FOR ANALIS (REJECTION) =====
            $stmtAnalis = $pdo->prepare("
                SELECT DISTINCT u.id_user 
                FROM users u
                LEFT JOIN approval_kredit ak ON u.id_user = ak.id_user AND ak.id_pengajuan = ?
                WHERE u.role = 'analis' AND u.is_active = 1 AND ak.level_approval = 'analis' LIMIT 1
            ");
            $stmtAnalis->execute([$id_pengajuan]);
            $analisId = $stmtAnalis->fetchColumn();
            
            if ($analisId) {
                $stmtPK = $pdo->prepare("SELECT nama_debitur FROM pengajuan_kredit WHERE id_pengajuan = ?");
                $stmtPK->execute([$id_pengajuan]);
                $pkInfo = $stmtPK->fetch(PDO::FETCH_ASSOC);
                
                if ($pkInfo) {
                    $role_display = getRoleDisplay($role);
                    createNotification(
                        $analisId,
                        $id_pengajuan,
                        'rejected',
                        "Pengajuan Ditolak oleh " . $role_display,
                        "Pengajuan kredit a.n {$pkInfo['nama_debitur']} telah ditolak oleh {$role_display}. Alasan: " . substr($catatan, 0, 100) . "...",
                        $role,
                        'analis'
                    );
                }
            }

            auditLog($pdo, $user_id, "Menolak pengajuan (ID: $id_pengajuan) oleh $role");
            $pdo->commit();
            return ['success' => true, 'message' => 'Pengajuan ditolak dan dikembalikan ke analis.'];
        }

        if ($k === 'kirim_ulang' || $k === 'kirimulang' || $k === 'kirim-ulang') {
            // Only allow analis to send ulang
            if ($_SESSION['role'] !== 'analis' && $_SESSION['role'] !== 'Superadmin') {
                $pdo->rollBack();
                return ['success' => false, 'message' => 'Hanya analis yang dapat mengirim ulang pengajuan.'];
            }

            // Find last_reject_level
            $stmt2 = $pdo->prepare("SELECT last_reject_level FROM pengajuan_kredit WHERE id_pengajuan = ?");
            $stmt2->execute([$id_pengajuan]);
            $last = $stmt2->fetchColumn();
            $resumeTo = $last ?: 'kasubag_analis';

            // Resolve resume target with fallback
            require_once __DIR__ . '/approval_routing.php';
            $resolvedResume = resolve_next_active_role($pdo, $resumeTo) ?? $resumeTo;

            $resumeStatus = enumAllows($pdo, 'pengajuan_kredit', 'status_pengajuan', 'diajukan_ulang')
                ? 'diajukan_ulang'
                : (enumAllows($pdo, 'pengajuan_kredit', 'status_pengajuan', 'diajukan') ? 'diajukan' : 'proses');
            $upd = $pdo->prepare("UPDATE pengajuan_kredit SET status_pengajuan = ?, posisi_saat_ini = ?, last_revision_at = NULL, last_revision_by = NULL, last_reject_level = NULL WHERE id_pengajuan = ?");
            $upd->execute([$resumeStatus, $resolvedResume, $id_pengajuan]);

            $log = $pdo->prepare("INSERT INTO approval_kredit (id_pengajuan, id_user, level_approval, keputusan, catatan, master_doc_id, master_version) VALUES (?, ?, ?, 'kirim_ulang', ?, ?, ?)");
            $log->execute([$id_pengajuan, $user_id, 'analis', $catatan, $masterDocId, $masterVer]);
            recordPengajuanStatusHistory($pdo, (int) $id_pengajuan, (int) $user_id, 'analis', 'Mengirim revisi ke ' . getRoleDisplay($resolvedResume), 'Diajukan Ulang', $catatan);

            // ===== CREATE NOTIFICATIONS FOR NEXT ROLE (KIRIM ULANG) =====
            $nextRoleUsers = get_active_users_for_role($pdo, $resolvedResume);
            
            if (!empty($nextRoleUsers)) {
                $stmtPK = $pdo->prepare("SELECT nama_debitur, jumlah_kredit FROM pengajuan_kredit WHERE id_pengajuan = ?");
                $stmtPK->execute([$id_pengajuan]);
                $pkInfo = $stmtPK->fetch(PDO::FETCH_ASSOC);
                
                if ($pkInfo) {
                    $next_role_display = getRoleDisplay($resolvedResume);
                    foreach ($nextRoleUsers as $u) {
                        createNotification(
                            $u['id_user'],
                            $id_pengajuan,
                            'submitted', // Bisa pakai 'submitted' atau 'auto_routed'
                            "Pengajuan Dikirim Ulang ke " . $next_role_display,
                            "Pengajuan kredit a.n {$pkInfo['nama_debitur']} (Rp " . number_format($pkInfo['jumlah_kredit'], 0, ',', '.') . ") telah direvisi dan dikirim ulang oleh Analis.",
                            'analis',
                            $resolvedResume
                        );
                    }
                }
            }

            auditLog($pdo, $user_id, "Mengirim ulang pengajuan (ID: $id_pengajuan) ke $resumeTo");
            $pdo->commit();
            return ['success' => true, 'message' => 'Pengajuan dikirim ulang dan dilanjutkan ke ' . strtoupper($resumeTo)];
        }

        $pdo->rollBack();
        return ['success' => false, 'message' => 'Aksi tidak dikenali.'];
    } catch (Exception $e) {
        try { $pdo->rollBack(); } catch (Exception $x) {}
        logError('processApproval error', [
            'id_pengajuan' => $id_pengajuan,
            'role' => $role,
            'user_id' => $user_id,
            'keputusan' => $keputusan,
            'message' => $e->getMessage(),
            'line' => $e->getLine(),
        ]);
        return ['success' => false, 'message' => 'Terjadi kesalahan internal saat memproses pengajuan.'];
    }
}


function requestCompletedApplicationRevision($pdo, $id_pengajuan, $requestor_role, $requestor_id, $revisi_notes)
{
    try {
        $pdo->beginTransaction();

        // Lock row
        $stmt = $pdo->prepare("SELECT id_pengajuan, status_pengajuan, posisi_saat_ini FROM pengajuan_kredit WHERE id_pengajuan = ? FOR UPDATE");
        $stmt->execute([$id_pengajuan]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$row) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'Pengajuan tidak ditemukan.'];
        }

        // Only allow revision if status is 'disetujui' or 'ditolak' or similar completed statuses
        $completedStatuses = ['disetujui', 'ditolak', 'selesai'];
        if (!in_array($row['status_pengajuan'], $completedStatuses, true)) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'Hanya pengajuan yang sudah diselesaikan (disetujui/ditolak) yang bisa diminta revisi.'];
        }

        // Update to revision-pending state
        if (!enumAllows($pdo, 'pengajuan_kredit', 'status_pengajuan', 'revisi_diajukan')) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'Status revisi_diajukan tidak didukung di database.'];
        }

        $upd = $pdo->prepare("UPDATE pengajuan_kredit SET 
            status_pengajuan = 'revisi_diajukan', 
            posisi_saat_ini = 'analis', 
            last_revision_at = NOW(), 
            last_revision_by = ?,
            revision_count = COALESCE(revision_count, 0) + 1,
            catatan_revisi = ?
            WHERE id_pengajuan = ?");
        $upd->execute([$requestor_id, $revisi_notes, $id_pengajuan]);

        // Log approval record for audit trail
        $log = $pdo->prepare("INSERT INTO approval_kredit (id_pengajuan, id_user, level_approval, keputusan, catatan) VALUES (?, ?, ?, 'revisi_diajukan', ?)");
        $log->execute([$id_pengajuan, $requestor_id, $requestor_role, $revisi_notes]);

        // Audit log
        auditLog($pdo, $requestor_id, "Meminta revisi pengajuan yang sudah completed (ID: $id_pengajuan) oleh $requestor_role");
        
        $pdo->commit();
        return ['success' => true, 'message' => 'Permintaan revisi berhasil. Pengajuan dikembalikan ke analis.'];
        
    } catch (Exception $e) {
        try { $pdo->rollBack(); } catch (Exception $x) {}
        logError('requestCompletedApplicationRevision error', [
            'id_pengajuan' => $id_pengajuan,
            'error' => $e->getMessage(),
            'line' => $e->getLine()
        ]);
        return ['success' => false, 'message' => 'Terjadi kesalahan: ' . $e->getMessage()];
    }
}

/**
 * Fetch all role labels from `roles` table (if present).
 * Returns associative array [role_key => label].
 */
function getRoleLabels()
{
    // Tabel 'roles' tidak digunakan di sistem ini â€” kembalikan hardcoded map
    // agar isValidRole() dan getRoleLabel() tidak melempar query ke tabel yang tidak ada.
    return [
        'Superadmin'   => 'Admin Sistem',
        'analis'       => 'Analis Kredit',
        'kasubag_analis' => 'Kasubag Analis',
        'kabag_kredit' => 'Kabag Kredit',
        'kadiv_bisnis' => 'Kadiv Bisnis',
        'direktur_utama' => 'Direktur Utama',
        'kepatuhan'    => 'Dept. Kepatuhan',
    ];
}


function isValidRole($role)
{
    // normalize the user input
    $role = trim((string) $role);
    if ($role === '') {
        return false;
    }

    $labels = getRoleLabels();
    if (!empty($labels)) {
        // if the table is present, check against it
        return array_key_exists($role, $labels);
    }

    // fallback to builtâ€‘in list
    $allowed = getHierarchy();
    array_unshift($allowed, 'Superadmin', 'kepatuhan');
    return in_array($role, $allowed, true);
}

/**
 * Log activity to audit_log table
 * @param int $id_user User ID performing the action
 * @param string $aktivitas Description of the activity
 * @return bool True if logged successfully, false otherwise
 */
function logActivity($id_user, $aktivitas)
{
    global $pdo;
    
    if (!$pdo) {
        return false;
    }
    
    try {
        $stmt = $pdo->prepare("INSERT INTO audit_log (id_user, aktivitas) VALUES (?, ?)");
        return $stmt->execute([$id_user, $aktivitas]);
    } catch (Exception $e) {
        error_log("Error logging activity: " . $e->getMessage());
        return false;
    }
}

/**
 * Create notification for a user
 * @param int $id_user Target user ID
 * @param int $id_pengajuan Application ID
 * @param string $tipe_notifikasi Notification type (submitted, approved, rejected, revised, auto_routed)
 * @param string $judul_notifikasi Notification title
 * @param string $pesan_notifikasi Notification message (optional)
 * @param string $role_source Source role that triggered notification
 * @param string $role_target Target role receiving notification
 * @return bool|int Returns notification ID if successful, false otherwise
 */
function createNotification($id_user, $id_pengajuan, $tipe_notifikasi, $judul_notifikasi, $pesan_notifikasi = '', $role_source = '', $role_target = '')
{
    global $pdo;
    
    if (!$pdo || !$id_user || !$id_pengajuan) {
        return false;
    }
    
    try {
        $stmt = $pdo->prepare("
            INSERT INTO notifications 
            (id_user, id_pengajuan, tipe_notifikasi, judul_notifikasi, pesan_notifikasi, role_source, role_target)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        
        $result = $stmt->execute([
            $id_user,
            $id_pengajuan,
            $tipe_notifikasi,
            $judul_notifikasi,
            $pesan_notifikasi,
            $role_source,
            $role_target
        ]);
        
        return $result ? $pdo->lastInsertId() : false;
    } catch (Exception $e) {
        error_log("Error creating notification: " . $e->getMessage());
        return false;
    }
}

/**
 * Get unread notifications for a user
 * @param int $id_user User ID
 * @param int $limit Number of notifications to retrieve
 * @return array Array of notifications
 */
function getUnreadNotifications($id_user, $limit = 50)
{
    global $pdo;
    
    if (!$pdo || !$id_user) {
        return [];
    }
    
    try {
        $stmt = $pdo->prepare("
            SELECT 
                n.*,
                pk.nama_debitur,
                pk.jumlah_kredit,
                pk.status_pengajuan
            FROM notifications n
            LEFT JOIN pengajuan_kredit pk ON n.id_pengajuan = pk.id_pengajuan
            WHERE n.id_user = ? AND n.is_read = 0
            ORDER BY n.created_at DESC
            LIMIT ?
        ");
        
        $stmt->execute([$id_user, $limit]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        error_log("Error fetching notifications: " . $e->getMessage());
        return [];
    }
}

/**
 * Get count of unread notifications for a user
 * @param int $id_user User ID
 * @return int Count of unread notifications
 */
function getUnreadNotificationCount($id_user)
{
    global $pdo;
    
    if (!$pdo || !$id_user) {
        return 0;
    }
    
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE id_user = ? AND is_read = 0");
        $stmt->execute([$id_user]);
        return (int)$stmt->fetchColumn();
    } catch (Exception $e) {
        error_log("Error counting notifications: " . $e->getMessage());
        return 0;
    }
}

/**
 * Mark notification as read
 * @param int $id_notification Notification ID
 * @return bool True if successful
 */
function markNotificationAsRead($id_notification)
{
    global $pdo;
    
    if (!$pdo || !$id_notification) {
        return false;
    }
    
    try {
        $stmt = $pdo->prepare("UPDATE notifications SET is_read = 1, read_at = NOW() WHERE id_notification = ?");
        return $stmt->execute([$id_notification]);
    } catch (Exception $e) {
        error_log("Error marking notification as read: " . $e->getMessage());
        return false;
    }
}

/**
 * Mark all notifications as read for a user
 * @param int $id_user User ID
 * @return bool True if successful
 */
function markAllNotificationsAsRead($id_user)
{
    global $pdo;
    
    if (!$pdo || !$id_user) {
        return false;
    }
    
    try {
        $stmt = $pdo->prepare("UPDATE notifications SET is_read = 1, read_at = NOW() WHERE id_user = ? AND is_read = 0");
        return $stmt->execute([$id_user]);
    } catch (Exception $e) {
        error_log("Error marking all notifications as read: " . $e->getMessage());
        return false;
    }
}


function notifyNextRole($id_pengajuan, $current_role, $action_type = 'approved', $message = '')
{
    global $pdo;
    
    if (!$pdo || !$id_pengajuan) {
        return false;
    }
    
    try {
        // Get pengajuan data
        $stmt = $pdo->prepare("SELECT id_pengajuan, nama_debitur, jumlah_kredit, posisi_saat_ini FROM pengajuan_kredit WHERE id_pengajuan = ?");
        $stmt->execute([$id_pengajuan]);
        $pengajuan = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$pengajuan) {
            return false;
        }
        
        $next_role = $pengajuan['posisi_saat_ini'];
        
        // Get users of next role
        $stmt = $pdo->prepare("SELECT id_user, nama FROM users WHERE role = ? AND status_jabatan = 'aktif' AND is_active = 1");
        $stmt->execute([$next_role]);
        $next_role_users = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        // Create notifications for all users in next role
        $role_display = getRoleDisplay($current_role);
        $next_role_display = getRoleDisplay($next_role);
        
        if ($action_type === 'approved') {
            $title = "Pengajuan Disetujui " . $role_display;
            $detail = "Pengajuan kredit a.n {$pengajuan['nama_debitur']} (Rp " . number_format($pengajuan['jumlah_kredit'], 0, ',', '.') . ") telah disetujui oleh {$role_display} dan siap untuk proses {$next_role_display}.";
        } elseif ($action_type === 'rejected') {
            $title = "Pengajuan Ditolak " . $role_display;
            $detail = "Pengajuan kredit a.n {$pengajuan['nama_debitur']} telah ditolak oleh {$role_display}.";
        } elseif ($action_type === 'revised') {
            $title = "Pengajuan Perlu Revisi";
            $detail = "Pengajuan kredit a.n {$pengajuan['nama_debitur']} perlu dilakukan revisi oleh {$role_display}.";
        } else {
            $title = "Pengajuan Dikirim ke " . $next_role_display;
            $detail = $message ? $message : "Pengajuan kredit a.n {$pengajuan['nama_debitur']} telah dikirim ke {$next_role_display}.";
        }
        
        foreach ($next_role_users as $user) {
            createNotification(
                $user['id_user'],
                $id_pengajuan,
                $action_type,
                $title,
                $detail,
                $current_role,
                $next_role
            );
        }
        
        return true;
    } catch (Exception $e) {
        error_log("Error notifying next role: " . $e->getMessage());
        return false;
    }
}


function getRoleLabel($key)
{
    return getRoleDisplay($key);
}

/**
 * Format nomor pengajuan standar (contoh: KRD-2026-0001).
 */
function formatNomorPengajuan(array $row): string
{
    if (!empty($row['nomor_pengajuan'])) {
        return (string) $row['nomor_pengajuan'];
    }
    $id = (int) ($row['id_pengajuan'] ?? 0);
    $ts = !empty($row['tanggal_pengajuan']) ? strtotime((string) $row['tanggal_pengajuan']) : time();
    $year = date('Y', $ts ?: time());
    return sprintf('KRD-%s-%04d', $year, $id);
}

/**
 * Pastikan kolom nomor_pengajuan terisi untuk pengajuan tertentu.
 */
function ensureNomorPengajuan(PDO $pdo, int $idPengajuan): string
{
    $stmt = $pdo->prepare("SELECT id_pengajuan, nomor_pengajuan, tanggal_pengajuan FROM pengajuan_kredit WHERE id_pengajuan = ?");
    $stmt->execute([$idPengajuan]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return sprintf('KRD-%s-%04d', date('Y'), $idPengajuan);
    }
    $nomor = formatNomorPengajuan($row);
    if (empty($row['nomor_pengajuan'])) {
        try {
            $pdo->prepare("UPDATE pengajuan_kredit SET nomor_pengajuan = ? WHERE id_pengajuan = ? AND nomor_pengajuan IS NULL")->execute([$nomor, $idPengajuan]);
        } catch (Throwable $e) {
            // Abaikan jika kolom belum ada atau bentrok
        }
    }
    return $nomor;
}

/**
 * Catat riwayat status pengajuan (append-only).
 */
function recordPengajuanStatusHistory(
    PDO $pdo,
    int $idPengajuan,
    int $userId,
    string $role,
    string $aktivitas,
    string $statusLabel,
    ?string $catatan = null
): void {
    try {
        $stmt = $pdo->prepare("
            INSERT INTO pengajuan_status_history (id_pengajuan, id_user, user_role, aktivitas, status_label, catatan)
            VALUES (?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([$idPengajuan, $userId, $role, $aktivitas, $statusLabel, $catatan]);
    } catch (Throwable $e) {
        error_log('recordPengajuanStatusHistory: ' . $e->getMessage());
    }
}

/**
 * Ambil dokumen MASTER Excel versi terbaru pada pengajuan.
 */
function getLatestMasterDocument(PDO $pdo, int $idPengajuan): ?array
{
    try {
        $stmt = $pdo->prepare("
            SELECT id_dokumen, original_filename, version_number, file_size, created_at
            FROM pengajuan_dokumen
            WHERE id_pengajuan = ? AND folder_type = 'MASTER' AND is_latest = 1 AND is_deleted = 0
            ORDER BY version_number DESC, id_dokumen DESC
            LIMIT 1
        ");
        $stmt->execute([$idPengajuan]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Periksa kelengkapan MASTER Excel sebelum dikirim ke atasan.
 *
 * Foto dan dokumen pendukung bersifat OPSIONAL; pengguna tetap dapat mengirim
 * pengajuan meskipun belum ada file pendukung.
 *
 * @return array{ready:bool,has_master:bool,master_doc:?array,total_docs:int,total_supporting:int,missing:array<int,string>}
 */
function checkKelengkapanPengajuanUntukKirim(PDO $pdo, int $idPengajuan): array
{
    $masterDoc = getLatestMasterDocument($pdo, $idPengajuan);
    $hasMaster = ($masterDoc !== null);

    $totalDocs = 0;
    $totalSupporting = 0;

    try {
        $stmt = $pdo->prepare("
            SELECT folder_type, COUNT(*) AS cnt
            FROM pengajuan_dokumen
            WHERE id_pengajuan = ? AND is_latest = 1 AND is_deleted = 0
            GROUP BY folder_type
        ");
        $stmt->execute([$idPengajuan]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $cnt = (int) $r['cnt'];
            $totalDocs += $cnt;
            $ft = (string) $r['folder_type'];
            if ($ft !== 'MASTER') {
                $totalSupporting += $cnt;
            }
        }
    } catch (Throwable $e) {
    }

    // Fallback legacy untuk menghitung jumlah foto/dokumen pendukung.
    // Tidak menjadikan foto atau dokumen pendukung sebagai syarat pengiriman.
    if ($totalSupporting === 0) {
        try {
            $stmtP = $pdo->prepare("SELECT file_pendukung, file_jaminan, foto_rumah, foto_usaha FROM pengajuan_kredit WHERE id_pengajuan = ?");
            $stmtP->execute([$idPengajuan]);
            $pRow = $stmtP->fetch(PDO::FETCH_ASSOC) ?: [];
            foreach (['file_pendukung', 'file_jaminan', 'foto_rumah', 'foto_usaha'] as $legacyField) {
                if (!empty($pRow[$legacyField])) {
                    $totalSupporting++;
                    $totalDocs++;
                }
            }
        } catch (Throwable $e) {
        }
    }

    $missing = [];
    if (!$hasMaster) {
        $missing[] = 'File MASTER Excel (.xlsx / .xls) pada folder MASTER wajib diunggah.';
    }

    return [
        'ready' => $hasMaster,
        'has_master' => $hasMaster,
        'master_doc' => $masterDoc,
        'total_docs' => $totalDocs,
        'total_supporting' => $totalSupporting,
        'missing' => $missing,
    ];
}

/**
 * Resolusi label 11 tahap status pengajuan secara akurat tanpa merusak data lama.
 *
 * @return array{label:string,badge:string}
 */
function getDetailedStatusInfo(PDO $pdo, array $row): array
{
    $st = strtolower((string) ($row['status_pengajuan'] ?? 'draft'));
    $pos = strtolower((string) ($row['posisi_saat_ini'] ?? 'analis'));
    $idPengajuan = (int) ($row['id_pengajuan'] ?? 0);

    switch ($st) {
        case 'draft':
            $check = $idPengajuan > 0 ? checkKelengkapanPengajuanUntukKirim($pdo, $idPengajuan) : ['ready' => false];
            if (!empty($check['ready'])) {
                return ['label' => 'Siap Dikirim', 'badge' => 'badge-info'];
            }
            return ['label' => 'Draft', 'badge' => 'badge-secondary'];
        case 'diajukan':
            return ['label' => ($pos === 'kasubag_analis' ? 'Diajukan' : 'Dalam Pemeriksaan'), 'badge' => 'badge-process'];
        case 'kasubag':
        case 'kepatuhan':
        case 'proses':
            return ['label' => 'Dalam Pemeriksaan', 'badge' => 'badge-process'];
        case 'kabag':
        case 'kadiv':
        case 'direksi':
            return ['label' => 'Menunggu Approval', 'badge' => 'badge-warning'];
        case 'revisi':
            // Cek apakah ada dokumen/MASTER baru setelah last_revision_at
            $revisiDikerjakan = false;
            if (!empty($row['last_revision_at']) && $idPengajuan > 0) {
                try {
                    $stmtNew = $pdo->prepare("SELECT COUNT(*) FROM pengajuan_dokumen WHERE id_pengajuan = ? AND created_at > ? AND is_deleted = 0");
                    $stmtNew->execute([$idPengajuan, $row['last_revision_at']]);
                    $revisiDikerjakan = ((int) $stmtNew->fetchColumn()) > 0;
                } catch (Throwable $e) {
                }
            }
            return $revisiDikerjakan
                ? ['label' => 'Revisi Dikerjakan', 'badge' => 'badge-info']
                : ['label' => 'Perlu Revisi', 'badge' => 'badge-danger'];
        case 'diajukan_ulang':
        case 'revisi_diajukan':
            return ['label' => 'Diajukan Ulang', 'badge' => 'badge-process'];
        case 'disetujui':
            return ['label' => 'Disetujui', 'badge' => 'badge-active'];
        case 'selesai':
            return ['label' => 'Disahkan', 'badge' => 'badge-success'];
        case 'ditolak':
            return ['label' => 'Ditolak', 'badge' => 'badge-sick'];
        default:
            return ['label' => ucfirst($st), 'badge' => 'badge-secondary'];
    }
}

/**
 * Kirim pengajuan berstatus draft dari analis ke atasan pertama secara transaksional.
 *
 * @return array{success:bool,message:string,target_role?:string}
 */
function submitPengajuanKeAtasan(PDO $pdo, int $idPengajuan, int $userId, string $userRole, string $catatan = ''): array
{
    $catatan = sanitizeApprovalCatatan($catatan !== '' ? $catatan : 'Pengajuan dikirim ke atasan untuk diperiksa.');
    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare("SELECT * FROM pengajuan_kredit WHERE id_pengajuan = ? FOR UPDATE");
        $stmt->execute([$idPengajuan]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'Pengajuan tidak ditemukan.'];
        }

        if ($userRole !== 'Superadmin' && (int) ($row['input_by'] ?? 0) !== $userId) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'Anda tidak memiliki izin mengirim pengajuan ini.'];
        }

        $curStatus = strtolower((string) ($row['status_pengajuan'] ?? ''));
        if ($curStatus !== 'draft') {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'Pengajuan sudah pernah dikirim (status saat ini: ' . strtoupper($curStatus) . ').'];
        }

        $kelengkapan = checkKelengkapanPengajuanUntukKirim($pdo, $idPengajuan);
        if (!$kelengkapan['ready']) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'Dokumen wajib belum lengkap: ' . implode(' ', $kelengkapan['missing'])];
        }

        require_once __DIR__ . '/approval_routing.php';
        $targetRole = resolve_next_active_role($pdo, 'kasubag_analis') ?? 'kasubag_analis';
        $nomor = formatNomorPengajuan($row);
        $masterDoc = $kelengkapan['master_doc'];
        $masterDocId = $masterDoc ? (int) $masterDoc['id_dokumen'] : null;
        $masterVer = $masterDoc ? (int) $masterDoc['version_number'] : null;

        $upd = $pdo->prepare("
            UPDATE pengajuan_kredit
            SET status_pengajuan = 'diajukan',
                posisi_saat_ini = ?,
                nomor_pengajuan = COALESCE(nomor_pengajuan, ?),
                submitted_at = NOW(),
                submitted_by = ?,
                master_version_checked = ?
            WHERE id_pengajuan = ? AND status_pengajuan = 'draft'
        ");
        $upd->execute([$targetRole, $nomor, $userId, $masterVer, $idPengajuan]);
        if ($upd->rowCount() === 0) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'Pengajuan sudah dikirim sebelumnya (dicegah pengiriman ganda).'];
        }

        $log = $pdo->prepare("
            INSERT INTO approval_kredit (id_pengajuan, id_user, level_approval, keputusan, catatan, master_doc_id, master_version)
            VALUES (?, ?, 'analis', 'setuju', ?, ?, ?)
        ");
        $log->execute([$id_pengajuan, $userId, $catatan, $masterDocId, $masterVer]);

        recordPengajuanStatusHistory($pdo, $idPengajuan, $userId, $userRole, 'Mengirim ke atasan (' . getRoleDisplay($targetRole) . ')', 'Diajukan', $catatan);
        auditLog($pdo, $userId, "Mengirim pengajuan {$nomor} (ID: {$id_pengajuan}) ke {$targetRole}");

        $nextUsers = get_active_users_for_role($pdo, $targetRole);
        foreach ($nextUsers as $nu) {
            createNotification(
                $nu['id_user'],
                $id_pengajuan,
                'submitted',
                'Pengajuan Baru Masuk (' . $nomor . ')',
                "Pengajuan kredit {$nomor} a.n {$row['nama_debitur']} (Rp " . number_format((float) $row['jumlah_kredit'], 0, ',', '.') . ") telah dikirim oleh Analis untuk diperiksa.",
                'analis',
                $targetRole
            );
        }

        $pdo->commit();
        return ['success' => true, 'message' => "Pengajuan {$nomor} berhasil dikirim ke " . getRoleDisplay($targetRole) . '.', 'target_role' => $targetRole];
    } catch (Throwable $e) {
        try { $pdo->rollBack(); } catch (Throwable $x) {}
        error_log('submitPengajuanKeAtasan: ' . $e->getMessage());
        return ['success' => false, 'message' => 'Gagal mengirim pengajuan: ' . $e->getMessage()];
    }
}
?>
