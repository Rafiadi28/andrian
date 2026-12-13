<?php
require_once __DIR__ . '/../includes/functions.php';

if (!isLoggedIn()) {
    http_response_code(401);
    exit('401 Unauthorized');
}

$idDokumen = intval($_GET['id'] ?? 0);
if ($idDokumen <= 0) {
    http_response_code(400);
    exit('Invalid document ID');
}

$stmt = $pdo->prepare("SELECT nama_file, nama_asli, tipe_file FROM dokumen_kepatuhan WHERE id_dokumen = ? LIMIT 1");
$stmt->execute([$idDokumen]);
$doc = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$doc) {
    http_response_code(404);
    exit('Dokumen tidak ditemukan.');
}

$namaFile = basename((string) $doc['nama_file']);
$absPath = dirname(__DIR__) . '/assets/uploads/kepatuhan/' . $namaFile;

if (!is_file($absPath) || !is_readable($absPath)) {
    http_response_code(404);
    exit('File fisik tidak ditemukan.');
}

$ext = strtolower((string) $doc['tipe_file']);
$mimeTypes = [
    'pdf' => 'application/pdf',
    'jpg' => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'png' => 'image/png',
];
$mime = $mimeTypes[$ext] ?? 'application/octet-stream';
$safeName = preg_replace('/[^A-Za-z0-9._ -]/', '_', (string) $doc['nama_asli']);

header('X-Content-Type-Options: nosniff');
header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($absPath));
header('Cache-Control: private, max-age=300');

if (isset($mimeTypes[$ext])) {
    header('Content-Disposition: inline; filename="' . $safeName . '"');
} else {
    header('Content-Disposition: attachment; filename="' . $safeName . '"');
}

readfile($absPath);
exit;
