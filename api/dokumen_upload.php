<?php
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/schema_realtime_migrate.php';
require_once __DIR__ . '/../helpers/PengajuanDocumentService.php';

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
    echo json_encode(['success' => false, 'message' => 'Token keamanan (CSRF) tidak valid.']);
    exit;
}

$idPengajuan = intval($_POST['id_pengajuan'] ?? 0);
if ($idPengajuan <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'ID pengajuan tidak valid.']);
    exit;
}

$stmt = $pdo->prepare("SELECT * FROM pengajuan_kredit WHERE id_pengajuan = ?");
$stmt->execute([$idPengajuan]);
$pengajuan = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$pengajuan) {
    http_response_code(404);
    echo json_encode(['success' => false, 'message' => 'Pengajuan tidak ditemukan.']);
    exit;
}

if (!canAccessPengajuanDetail($pengajuan)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Anda tidak memiliki akses ke pengajuan ini.']);
    exit;
}

$mode = trim((string) ($_POST['mode'] ?? 'category')); // category | folder | zip
$folderType = trim((string) ($_POST['folder_type'] ?? 'DOKUMEN_PENDUKUNG'));
$categoryName = trim((string) ($_POST['category_name'] ?? 'Dokumen lainnya'));
$keterangan = trim((string) ($_POST['keterangan'] ?? ''));
$linkedSection = trim((string) ($_POST['linked_section'] ?? ''));
$userId = (int) ($_SESSION['user_id'] ?? 0);
$userRole = (string) ($_SESSION['role'] ?? '');

// Permission: Analis/Superadmin saat dapat edit, atau Approver/Kepatuhan khusus folder HASIL_PENGESAHAN
$canEdit = canEditPengajuan($pengajuan);
$isApproverUploadingPengesahan = ($folderType === 'HASIL_PENGESAHAN' && $mode === 'category' && $userRole !== 'analis');
if (!$canEdit && !$isApproverUploadingPengesahan) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Pengajuan tidak dalam status yang mengizinkan upload dokumen.']);
    exit;
}

if (!isset(PengajuanDocumentService::FOLDERS[$folderType])) {
    $folderType = 'DOKUMEN_PENDUKUNG';
}

try {
    if ($mode === 'zip') {
        if (!isset($_FILES['zip_file']) || $_FILES['zip_file']['error'] !== UPLOAD_ERR_OK) {
            echo json_encode(['success' => false, 'message' => 'File ZIP gagal diunggah atau belum dipilih.']);
            exit;
        }
        $zipFile = $_FILES['zip_file'];
        $zipExt = strtolower(pathinfo((string) $zipFile['name'], PATHINFO_EXTENSION));
        if ($zipExt !== 'zip') {
            echo json_encode(['success' => false, 'message' => 'File arsip wajib berformat .zip.']);
            exit;
        }
        if ((int) $zipFile['size'] > PengajuanDocumentService::MAX_ZIP_UNCOMPRESSED_BYTES) {
            echo json_encode(['success' => false, 'message' => 'Ukuran ZIP melebihi batas maksimal 100 MB.']);
            exit;
        }
        $res = PengajuanDocumentService::extractAndImportZip(
            $pdo,
            $idPengajuan,
            $zipFile['tmp_name'],
            $userId,
            $userRole,
            $folderType,
            $categoryName
        );
        echo json_encode([
            'success' => $res['ok'],
            'message' => sprintf('Ekstrak ZIP selesai: %d file berhasil, %d dilewati.', $res['imported_count'], $res['skipped_count']),
            'imported_count' => $res['imported_count'],
            'skipped_count' => $res['skipped_count'],
            'skipped' => $res['skipped'],
        ]);
        exit;
    }

    // Mode 'category' atau 'folder' (multi-file)
    if (empty($_FILES['files']) || !is_array($_FILES['files']['name'])) {
        echo json_encode(['success' => false, 'message' => 'Tidak ada file yang dipilih untuk diunggah.']);
        exit;
    }

    $names = $_FILES['files']['name'];
    $tmps = $_FILES['files']['tmp_name'];
    $errors = $_FILES['files']['error'];
    $sizes = $_FILES['files']['size'];
    $relPaths = $_POST['relative_paths'] ?? [];

    $totalFiles = count($names);
    if ($totalFiles > PengajuanDocumentService::MAX_BATCH_FILES) {
        echo json_encode(['success' => false, 'message' => 'Maksimal ' . PengajuanDocumentService::MAX_BATCH_FILES . ' file dalam satu kali upload.']);
        exit;
    }

    $uploaded = [];
    $failed = [];

    for ($i = 0; $i < $totalFiles; $i++) {
        $origName = (string) ($names[$i] ?? '');
        $tmpPath = (string) ($tmps[$i] ?? '');
        $errCode = (int) ($errors[$i] ?? UPLOAD_ERR_NO_FILE);
        $fileSize = (int) ($sizes[$i] ?? 0);
        $relPath = is_array($relPaths) && isset($relPaths[$i]) ? (string) $relPaths[$i] : $origName;

        // Abaikan file metadata OS
        $base = basename(str_replace('\\', '/', $origName));
        if ($base === '.DS_Store' || $base === 'Thumbs.db' || strpos($relPath, '__MACOSX/') !== false) {
            continue;
        }

        if ($errCode !== UPLOAD_ERR_OK) {
            $failed[] = $origName . ' (Error upload kode ' . $errCode . ')';
            continue;
        }

        if ($mode === 'folder') {
            [$mappedFolder, $mappedCat] = PengajuanDocumentService::mapPathToFolderAndCategory($pdo, $relPath, $folderType, $categoryName);
        } else {
            $mappedFolder = $folderType;
            $mappedCat = $categoryName;
        }

        $storeRes = PengajuanDocumentService::storeOrVersionFile(
            $pdo,
            $idPengajuan,
            $tmpPath,
            $origName,
            $fileSize,
            $mappedFolder,
            $mappedCat,
            $userId,
            $userRole,
            [
                'is_uploaded_tmp' => true,
                'relative_path' => $relPath,
                'keterangan' => $keterangan,
                'linked_section' => $linkedSection,
                'audit_action' => $mode === 'folder' ? 'UPLOAD_FOLDER' : 'UPLOAD',
            ]
        );

        if ($storeRes['ok']) {
            $uploaded[] = $storeRes;
        } else {
            $failed[] = $origName . ' (' . $storeRes['message'] . ')';
        }
    }

    echo json_encode([
        'success' => count($uploaded) > 0,
        'message' => sprintf('%d file berhasil diunggah%s.', count($uploaded), count($failed) > 0 ? ', ' . count($failed) . ' gagal' : ''),
        'uploaded_count' => count($uploaded),
        'failed_count' => count($failed),
        'failed' => $failed,
        'uploaded' => $uploaded,
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Terjadi kesalahan server: ' . $e->getMessage()]);
}
