<?php
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../helpers/PengajuanDocumentService.php';

if (!isLoggedIn()) {
    http_response_code(401);
    exit('401 Unauthorized');
}

$idDokumen = intval($_GET['id'] ?? 0);
$isDownload = isset($_GET['download']) && $_GET['download'] === '1';

if ($idDokumen <= 0) {
    http_response_code(400);
    exit('Invalid document ID');
}

$stmt = $pdo->prepare("SELECT * FROM pengajuan_dokumen WHERE id_dokumen = ? AND is_deleted = 0 LIMIT 1");
$stmt->execute([$idDokumen]);
$doc = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$doc) {
    http_response_code(404);
    exit('Dokumen tidak ditemukan.');
}

$stmtP = $pdo->prepare("SELECT * FROM pengajuan_kredit WHERE id_pengajuan = ?");
$stmtP->execute([$doc['id_pengajuan']]);
$pengajuan = $stmtP->fetch(PDO::FETCH_ASSOC);

if (!$pengajuan || !canAccessPengajuanDetail($pengajuan)) {
    http_response_code(403);
    exit('403 Forbidden - Anda tidak memiliki izin mengakses dokumen ini.');
}

$absPath = PengajuanDocumentService::projectRoot() . '/' . ltrim((string) $doc['storage_rel_path'], '/');
if (!is_file($absPath)) {
    http_response_code(404);
    exit('File fisik tidak ditemukan di penyimpanan.');
}

// Verifikasi integritas checksum SHA-256
$actualHash = hash_file('sha256', $absPath);
if (!empty($doc['checksum_sha256']) && !hash_equals((string) $doc['checksum_sha256'], (string) $actualHash)) {
    http_response_code(500);
    exit('Peringatan Integritas: Checksum file tidak cocok.');
}

if ($isDownload) {
    PengajuanDocumentService::logAudit(
        $pdo,
        (int) $doc['id_pengajuan'],
        $idDokumen,
        $doc['document_group_id'],
        'DOWNLOAD',
        sprintf('Download "%s" (v%d)', $doc['original_filename'], (int) $doc['version_number']),
        (int) ($_SESSION['user_id'] ?? 0),
        (string) ($_SESSION['role'] ?? '')
    );
}

$safeName = preg_replace('/[^A-Za-z0-9._ -]/', '_', (string) $doc['original_filename']);
$mime = (string) ($doc['mime_type'] ?: 'application/octet-stream');

header('X-Content-Type-Options: nosniff');
header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($absPath));
header('Cache-Control: private, max-age=300');

$isInlineSupported = PengajuanDocumentService::isImageExt((string) $doc['file_ext']) || strtolower((string) $doc['file_ext']) === 'pdf';
$disposition = (!$isDownload && $isInlineSupported) ? 'inline' : 'attachment';
header('Content-Disposition: ' . $disposition . '; filename="' . $safeName . '"');

readfile($absPath);
exit;
