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

$method = $_SERVER['REQUEST_METHOD'];
$action = trim((string) ($_REQUEST['action'] ?? ''));
$idPengajuan = intval($_REQUEST['id_pengajuan'] ?? 0);

if ($idPengajuan <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'ID pengajuan tidak valid.']);
    exit;
}

$stmtP = $pdo->prepare("SELECT * FROM pengajuan_kredit WHERE id_pengajuan = ?");
$stmtP->execute([$idPengajuan]);
$pengajuan = $stmtP->fetch(PDO::FETCH_ASSOC);
if (!$pengajuan || !canAccessPengajuanDetail($pengajuan)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Anda tidak memiliki akses ke pengajuan ini.']);
    exit;
}

$userId = (int) ($_SESSION['user_id'] ?? 0);
$userRole = (string) ($_SESSION['role'] ?? '');
$canEdit = canEditPengajuan($pengajuan);
$isAtasan = in_array($userRole, ['kasubag_analis', 'kabag_kredit', 'kadiv_bisnis', 'direktur_utama', 'kepatuhan', 'Superadmin'], true);

// Read-only GET endpoints
if ($method === 'GET') {
    if ($action === 'get_versions') {
        $groupId = trim((string) ($_GET['document_group_id'] ?? ''));
        $stmt = $pdo->prepare("
            SELECT d.*, u.nama AS uploaded_by_name, ur.nama AS revision_by_name
            FROM pengajuan_dokumen d
            LEFT JOIN users u ON d.uploaded_by = u.id_user
            LEFT JOIN users ur ON d.revision_requested_by = ur.id_user
            WHERE d.id_pengajuan = ? AND d.document_group_id = ? AND d.is_deleted = 0
            ORDER BY d.version_number DESC
        ");
        $stmt->execute([$idPengajuan, $groupId]);
        echo json_encode(['success' => true, 'versions' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
        exit;
    }

    if ($action === 'preview_master_excel') {
        $idDok = intval($_GET['id_dokumen'] ?? 0);
        $stmt = $pdo->prepare("SELECT * FROM pengajuan_dokumen WHERE id_dokumen = ? AND id_pengajuan = ? AND folder_type = 'MASTER' AND is_deleted = 0 LIMIT 1");
        $stmt->execute([$idDok, $idPengajuan]);
        $doc = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$doc) {
            echo json_encode(['success' => false, 'message' => 'File MASTER Excel tidak ditemukan.']);
            exit;
        }
        $absPath = PengajuanDocumentService::projectRoot() . '/' . ltrim((string) $doc['storage_rel_path'], '/');
        $res = PengajuanDocumentService::readMasterExcelPreview($absPath);
        echo json_encode([
            'success' => $res['ok'],
            'message' => $res['message'] ?? '',
            'filename' => $doc['original_filename'],
            'sheets' => $res['sheets'] ?? [],
        ]);
        exit;
    }

    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Aksi GET tidak dikenali.']);
    exit;
}

if ($method !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}

if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Token keamanan (CSRF) tidak valid.']);
    exit;
}

try {
    switch ($action) {
        case 'replace_version':
            if (!$canEdit) {
                http_response_code(403);
                echo json_encode(['success' => false, 'message' => 'Pengajuan tidak dalam status yang mengizinkan penggantian dokumen.']);
                exit;
            }
            $groupId = trim((string) ($_POST['document_group_id'] ?? ''));
            $keterangan = isset($_POST['keterangan']) ? trim((string) $_POST['keterangan']) : null;
            if ($groupId === '' || !isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
                echo json_encode(['success' => false, 'message' => 'File pengganti wajib dipilih.']);
                exit;
            }
            $f = $_FILES['file'];
            $res = PengajuanDocumentService::replaceVersion(
                $pdo,
                $idPengajuan,
                $groupId,
                $f['tmp_name'],
                (string) $f['name'],
                (int) $f['size'],
                $userId,
                $userRole,
                $keterangan !== '' ? $keterangan : null
            );
            echo json_encode([
                'success' => $res['ok'],
                'message' => $res['ok'] ? 'Versi baru (v' . $res['version_number'] . ') berhasil diunggah. Versi lama tetap tersimpan sebagai arsip.' : $res['message'],
                'data' => $res,
            ]);
            break;

        case 'update_caption':
            if (!$canEdit && !$isAtasan) {
                http_response_code(403);
                echo json_encode(['success' => false, 'message' => 'Tidak memiliki izin mengubah keterangan.']);
                exit;
            }
            $idDok = intval($_POST['id_dokumen'] ?? 0);
            $ket = trim(strip_tags((string) ($_POST['keterangan'] ?? '')));
            $stmt = $pdo->prepare("SELECT document_group_id, original_filename FROM pengajuan_dokumen WHERE id_dokumen = ? AND id_pengajuan = ? AND is_deleted = 0");
            $stmt->execute([$idDok, $idPengajuan]);
            $doc = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$doc) {
                echo json_encode(['success' => false, 'message' => 'Dokumen tidak ditemukan.']);
                exit;
            }
            $pdo->prepare("UPDATE pengajuan_dokumen SET keterangan = ? WHERE id_dokumen = ?")->execute([$ket !== '' ? mb_substr($ket, 0, 500) : null, $idDok]);
            PengajuanDocumentService::logAudit($pdo, $idPengajuan, $idDok, $doc['document_group_id'], 'UPDATE_CAPTION', 'Ubah keterangan "' . $doc['original_filename'] . '": ' . $ket, $userId, $userRole);
            echo json_encode(['success' => true, 'message' => 'Keterangan dokumen disimpan.']);
            break;

        case 'link_section':
            if (!$canEdit && !$isAtasan) {
                http_response_code(403);
                echo json_encode(['success' => false, 'message' => 'Tidak memiliki izin menghubungkan bagian analisis.']);
                exit;
            }
            $idDok = intval($_POST['id_dokumen'] ?? 0);
            $section = trim((string) ($_POST['linked_section'] ?? ''));
            if ($section !== '' && !isset(PengajuanDocumentService::CREDIT_SECTIONS[$section])) {
                echo json_encode(['success' => false, 'message' => 'Bagian analisis kredit tidak valid.']);
                exit;
            }
            $stmt = $pdo->prepare("SELECT document_group_id, original_filename FROM pengajuan_dokumen WHERE id_dokumen = ? AND id_pengajuan = ? AND is_deleted = 0");
            $stmt->execute([$idDok, $idPengajuan]);
            $doc = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$doc) {
                echo json_encode(['success' => false, 'message' => 'Dokumen tidak ditemukan.']);
                exit;
            }
            $pdo->prepare("UPDATE pengajuan_dokumen SET linked_section = ? WHERE id_dokumen = ?")->execute([$section !== '' ? $section : null, $idDok]);
            $secLabel = $section !== '' ? PengajuanDocumentService::CREDIT_SECTIONS[$section] : 'Tidak terhubung';
            PengajuanDocumentService::logAudit($pdo, $idPengajuan, $idDok, $doc['document_group_id'], 'LINK_SECTION', 'Hubungkan "' . $doc['original_filename'] . '" ke bagian: ' . $secLabel, $userId, $userRole);
            echo json_encode(['success' => true, 'message' => 'Dokumen berhasil dihubungkan ke bagian analisis: ' . $secLabel]);
            break;

        case 'save_ocr':
            $idDok = intval($_POST['id_dokumen'] ?? 0);
            $ocrText = trim((string) ($_POST['ocr_text'] ?? ''));
            $stmt = $pdo->prepare("SELECT document_group_id, original_filename FROM pengajuan_dokumen WHERE id_dokumen = ? AND id_pengajuan = ? AND is_deleted = 0");
            $stmt->execute([$idDok, $idPengajuan]);
            $doc = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$doc) {
                echo json_encode(['success' => false, 'message' => 'Dokumen tidak ditemukan.']);
                exit;
            }
            $pdo->prepare("UPDATE pengajuan_dokumen SET ocr_text = ?, ocr_updated_at = NOW() WHERE id_dokumen = ?")->execute([$ocrText, $idDok]);
            PengajuanDocumentService::logAudit($pdo, $idPengajuan, $idDok, $doc['document_group_id'], 'OCR_EXTRACT', 'Simpan hasil OCR "' . $doc['original_filename'] . '" (' . mb_strlen($ocrText) . ' karakter)', $userId, $userRole);
            echo json_encode(['success' => true, 'message' => 'Hasil OCR berhasil disimpan.']);
            break;

        case 'mark_revision':
            if (!$isAtasan) {
                http_response_code(403);
                echo json_encode(['success' => false, 'message' => 'Hanya atasan / pemeriksa yang dapat menandai revisi dokumen.']);
                exit;
            }
            $scope = trim((string) ($_POST['scope'] ?? 'document')); // document | category
            $note = trim(strip_tags((string) ($_POST['revision_note'] ?? '')));
            if ($note === '') {
                echo json_encode(['success' => false, 'message' => 'Catatan revisi wajib diisi.']);
                exit;
            }

            if ($scope === 'category') {
                $folderType = trim((string) ($_POST['folder_type'] ?? ''));
                $categoryName = trim((string) ($_POST['category_name'] ?? ''));
                $upd = $pdo->prepare("
                    UPDATE pengajuan_dokumen
                    SET revision_status = 'NEED_REVISION', revision_note = ?, revision_requested_by = ?, revision_requested_at = NOW()
                    WHERE id_pengajuan = ? AND folder_type = ? AND category_name = ? AND is_latest = 1 AND is_deleted = 0
                ");
                $upd->execute([mb_substr($note, 0, 500), $userId, $idPengajuan, $folderType, $categoryName]);
                $affected = $upd->rowCount();
                PengajuanDocumentService::logAudit($pdo, $idPengajuan, null, null, 'MARK_REVISION', "Tandai revisi kategori [{$folderType} / {$categoryName}] ({$affected} file): {$note}", $userId, $userRole);
                echo json_encode(['success' => true, 'message' => "Kategori {$categoryName} ditandai perlu revisi ({$affected} file)."]);
            } else {
                $idDok = intval($_POST['id_dokumen'] ?? 0);
                $stmt = $pdo->prepare("SELECT document_group_id, original_filename FROM pengajuan_dokumen WHERE id_dokumen = ? AND id_pengajuan = ? AND is_deleted = 0");
                $stmt->execute([$idDok, $idPengajuan]);
                $doc = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$doc) {
                    echo json_encode(['success' => false, 'message' => 'Dokumen tidak ditemukan.']);
                    exit;
                }
                $pdo->prepare("
                    UPDATE pengajuan_dokumen
                    SET revision_status = 'NEED_REVISION', revision_note = ?, revision_requested_by = ?, revision_requested_at = NOW()
                    WHERE id_dokumen = ?
                ")->execute([mb_substr($note, 0, 500), $userId, $idDok]);
                PengajuanDocumentService::logAudit($pdo, $idPengajuan, $idDok, $doc['document_group_id'], 'MARK_REVISION', 'Tandai revisi "' . $doc['original_filename'] . '": ' . $note, $userId, $userRole);
                echo json_encode(['success' => true, 'message' => 'Dokumen ditandai perlu revisi.']);
            }
            break;

        case 'delete_document':
            if (!$canEdit) {
                http_response_code(403);
                echo json_encode(['success' => false, 'message' => 'Tidak memiliki izin menghapus dokumen pada status ini.']);
                exit;
            }
            $idDok = intval($_POST['id_dokumen'] ?? 0);
            $reason = trim(strip_tags((string) ($_POST['reason'] ?? 'Dihapus oleh pengguna')));
            $stmt = $pdo->prepare("SELECT document_group_id, original_filename, folder_type, category_name FROM pengajuan_dokumen WHERE id_dokumen = ? AND id_pengajuan = ? AND is_deleted = 0");
            $stmt->execute([$idDok, $idPengajuan]);
            $doc = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$doc) {
                echo json_encode(['success' => false, 'message' => 'Dokumen tidak ditemukan.']);
                exit;
            }
            // Soft delete — file fisik arsip tidak dihapus otomatis
            $pdo->prepare("UPDATE pengajuan_dokumen SET is_deleted = 1, deleted_by = ?, deleted_at = NOW() WHERE id_dokumen = ?")->execute([$userId, $idDok]);
            PengajuanDocumentService::logAudit($pdo, $idPengajuan, $idDok, $doc['document_group_id'], 'DELETE', sprintf('Hapus [%s / %s] "%s" (Alasan: %s)', $doc['folder_type'], $doc['category_name'], $doc['original_filename'], $reason), $userId, $userRole);
            echo json_encode(['success' => true, 'message' => 'Dokumen dihapus (arsip tercatat di audit log).']);
            break;

        case 'add_category':
            if (!$canEdit && !$isAtasan) {
                http_response_code(403);
                echo json_encode(['success' => false, 'message' => 'Tidak memiliki izin menambah kategori.']);
                exit;
            }
            $folderType = trim((string) ($_POST['folder_type'] ?? ''));
            $catName = trim((string) ($_POST['category_name'] ?? ''));
            $res = PengajuanDocumentService::addCategory($pdo, $folderType, $catName, $userId, $userRole);
            if ($res['ok']) {
                PengajuanDocumentService::logAudit($pdo, $idPengajuan, null, null, 'ADD_CATEGORY', "Tambah kategori baru [{$folderType}]: {$res['category_name']}", $userId, $userRole);
            }
            echo json_encode(['success' => $res['ok'], 'message' => $res['message'], 'category_name' => $res['category_name'] ?? null]);
            break;

        default:
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Aksi tidak dikenali.']);
            break;
    }
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Kesalahan server: ' . $e->getMessage()]);
}
