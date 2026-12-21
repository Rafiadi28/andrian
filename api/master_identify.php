<?php
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/schema_realtime_migrate.php';
require_once __DIR__ . '/../helpers/MasterExcelIdentifier.php';

bankKreditEnsurePengajuanDocumentSchema($pdo);
header('Content-Type: application/json; charset=utf-8');

if (!isLoggedIn()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Sesi berakhir. Silakan login kembali.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}

if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Token keamanan (CSRF) tidak valid. Muat ulang halaman lalu coba lagi.']);
    exit;
}

$userId = (int) ($_SESSION['user_id'] ?? 0);
$userRole = (string) ($_SESSION['role'] ?? '');
if (!in_array($userRole, ['analis', 'Superadmin'], true)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Menu ini khusus untuk Analis atau Superadmin.']);
    exit;
}

if (!isset($_FILES['master_excel']) || ($_FILES['master_excel']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
    $errCode = (int) ($_FILES['master_excel']['error'] ?? UPLOAD_ERR_NO_FILE);
    $msg = $errCode === UPLOAD_ERR_NO_FILE
        ? 'Silakan pilih file MASTER Excel (.xlsx / .xls) terlebih dahulu.'
        : 'Gagal mengunggah file MASTER Excel (kode error: ' . $errCode . ').';
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => $msg]);
    exit;
}

$file = $_FILES['master_excel'];
$origName = (string) ($file['name'] ?? '');
$ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
if (!in_array($ext, ['xlsx', 'xls'], true)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Format MASTER wajib .xlsx atau .xls (Microsoft Excel).']);
    exit;
}

if ((int) ($file['size'] ?? 0) <= 0 || (int) $file['size'] > PengajuanDocumentService::MAX_FILE_SIZE_BYTES) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Ukuran file MASTER Excel harus antara 1 byte hingga 15 MB.']);
    exit;
}

// Stage file ke direktori temp yang writable
$tempCandidates = [
    __DIR__ . '/../assets/uploads/temp',
    rtrim((string) sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'bankwonosobo_master_stage',
];
$stageDir = null;
foreach ($tempCandidates as $cand) {
    if (!is_dir($cand)) {
        @mkdir($cand, 0775, true);
    }
    if (is_dir($cand) && is_writable($cand)) {
        $stageDir = $cand;
        break;
    }
}
if ($stageDir === null) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Direktori staging sementara di server tidak dapat ditulisi.']);
    exit;
}

// Bersihkan file staged sebelumnya milik sesi ini jika ada
if (!empty($_SESSION['uf_master_preview']['staged_path']) && is_file($_SESSION['uf_master_preview']['staged_path'])) {
    @unlink($_SESSION['uf_master_preview']['staged_path']);
}

$stagedPath = rtrim($stageDir, '/\\') . DIRECTORY_SEPARATOR . 'uf_master_' . $userId . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
if (!@move_uploaded_file($file['tmp_name'], $stagedPath)) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Gagal menyimpan file MASTER Excel ke staging sementara.']);
    exit;
}

$jenisTemplate = strtoupper(trim((string) ($_POST['jenis_template'] ?? 'UMUM'))) === 'PERANGKAT_DESA'
    ? 'PERANGKAT_DESA'
    : 'UMUM';

$extracted = $jenisTemplate === 'PERANGKAT_DESA'
    ? MasterExcelIdentifier::extractFromPerangkatDesaFile($stagedPath, $origName)
    : MasterExcelIdentifier::extractFromFile($stagedPath, $origName);
if (!$extracted['ok']) {
    @unlink($stagedPath);
    unset($_SESSION['uf_master_preview']);
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => $extracted['message']]);
    exit;
}

$dbMatch = MasterExcelIdentifier::checkDatabaseMatch($pdo, $extracted['master_id'], $userId, $userRole);
if (!$dbMatch['allowed']) {
    @unlink($stagedPath);
    unset($_SESSION['uf_master_preview']);
    http_response_code(409);
    echo json_encode([
        'success' => false,
        'conflict' => true,
        'mode' => $dbMatch['mode'],
        'message' => $dbMatch['message'],
        'identification' => [
            'master_id' => $extracted['master_id'],
            'nama_debitur' => $extracted['nama_debitur'],
            'plafond' => $extracted['plafond'],
            'jenis_kredit' => $extracted['jenis_kredit'],
            'nama_analis' => $extracted['nama_analis'],
            'nama_file_master' => $extracted['nama_file_master'],
        ],
    ]);
    exit;
}

$previewToken = bin2hex(random_bytes(16));
$_SESSION['uf_master_preview'] = [
    'token' => $previewToken,
    'staged_path' => $stagedPath,
    'original_name' => $origName,
    'file_size' => (int) $file['size'],
    'jenis_template' => $jenisTemplate,
    'extracted' => $extracted,
    'created_at' => time(),
];

$existingRow = $dbMatch['pengajuan'];
echo json_encode([
    'success' => true,
    'preview_token' => $previewToken,
    'mode' => $dbMatch['mode'],
    'mode_message' => $dbMatch['message'],
    'existing_id_pengajuan' => $existingRow ? (int) $existingRow['id_pengajuan'] : null,
    'existing_status' => $existingRow ? getStatusLabel($existingRow['status_pengajuan'] ?? 'draft') : 'Baru (Akan dibuat otomatis)',
    'existing_docs_count' => (int) ($dbMatch['existing_docs']['total_docs'] ?? 0),
    'existing_master_version' => !empty($dbMatch['existing_docs']['master_doc'])
        ? (int) $dbMatch['existing_docs']['master_doc']['version_number']
        : 0,
    'identification' => [
        'master_id' => $extracted['master_id'],
        'nama_debitur' => $extracted['nama_debitur'],
        'nik' => $extracted['nik'],
        'plafond' => $extracted['plafond'],
        'plafond_formatted' => formatRupiah($extracted['plafond']),
        'jenis_kredit' => $extracted['jenis_kredit'],
        'nama_analis' => $extracted['nama_analis'],
        'nama_file_master' => $extracted['nama_file_master'],
        'jenis_template' => $jenisTemplate,
        'sisa_gaji' => $extracted['sisa_gaji'] ?? null,
        'sisa_gaji_formatted' => isset($extracted['sisa_gaji']) ? formatRupiah($extracted['sisa_gaji']) : null,
        'angsuran_perbulan' => $extracted['angsuran_perbulan'] ?? null,
        'angsuran_perbulan_formatted' => isset($extracted['angsuran_perbulan']) ? formatRupiah($extracted['angsuran_perbulan']) : null,
    ],
]);
