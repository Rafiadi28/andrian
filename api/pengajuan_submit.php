<?php
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/schema_realtime_migrate.php';

bankKreditEnsurePengajuanDocumentSchema($pdo);

if (!isLoggedIn()) {
    header('Location: ' . BASE_URL . '/auth/login.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    die('Method not allowed.');
}

if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
    die('Token keamanan (CSRF) tidak valid. Muat ulang halaman lalu coba lagi.');
}

$idPengajuan = intval($_POST['id_pengajuan'] ?? 0);
$action = trim((string) ($_POST['action'] ?? 'kirim_atasan'));
$catatan = trim((string) ($_POST['catatan'] ?? ''));
$userId = (int) ($_SESSION['user_id'] ?? 0);
$userRole = (string) ($_SESSION['role'] ?? '');

if ($idPengajuan <= 0) {
    die('ID pengajuan tidak valid.');
}

if (!in_array($userRole, ['analis', 'Superadmin'], true)) {
    http_response_code(403);
    die('Hanya analis atau administrator yang dapat mengirim pengajuan ke atasan.');
}

if ($action === 'kirim_ulang') {
    $stmt = $pdo->prepare("SELECT input_by, status_pengajuan FROM pengajuan_kredit WHERE id_pengajuan = ?");
    $stmt->execute([$idPengajuan]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        die('Pengajuan tidak ditemukan.');
    }
    if ($userRole !== 'Superadmin' && (int) $row['input_by'] !== $userId) {
        http_response_code(403);
        die('Anda tidak memiliki izin mengirim ulang pengajuan ini.');
    }
    if (!in_array($row['status_pengajuan'], ['revisi', 'ditolak'], true)) {
        $_SESSION['flash_submit_error'] = 'Pengajuan tidak dalam status Perlu Revisi / Ditolak.';
        header('Location: ' . BASE_URL . '/analis/upload_folder.php?id=' . $idPengajuan);
        exit;
    }

    $kelengkapan = checkKelengkapanPengajuanUntukKirim($pdo, $idPengajuan);
    if (!$kelengkapan['ready']) {
        $_SESSION['flash_submit_error'] = 'Dokumen wajib belum lengkap sebelum kirim ulang: ' . implode(' ', $kelengkapan['missing']);
        header('Location: ' . BASE_URL . '/analis/upload_folder.php?id=' . $idPengajuan);
        exit;
    }

    $res = processApproval($pdo, $idPengajuan, 'analis', $userId, 'kirim_ulang', $catatan !== '' ? $catatan : 'Revisi telah dikerjakan dan dikirim ulang.');
    if ($res['success']) {
        $masterVer = !empty($kelengkapan['master_doc']) ? (int) $kelengkapan['master_doc']['version_number'] : null;
        try {
            $pdo->prepare("UPDATE pengajuan_kredit SET submitted_at = NOW(), submitted_by = ?, master_version_checked = COALESCE(?, master_version_checked) WHERE id_pengajuan = ?")
                ->execute([$userId, $masterVer, $idPengajuan]);
        } catch (Throwable $e) {}
        $_SESSION['flash_submit_success'] = $res['message'];
    } else {
        $_SESSION['flash_submit_error'] = $res['message'];
    }
    $redirect = ($_POST['redirect_to'] ?? '') === 'detail'
        ? BASE_URL . '/detail.php?id=' . $idPengajuan
        : BASE_URL . '/analis/upload_folder.php?id=' . $idPengajuan;
    header('Location: ' . $redirect);
    exit;
}

// Default: kirim_atasan (dari draft -> diajukan)
$res = submitPengajuanKeAtasan($pdo, $idPengajuan, $userId, $userRole, $catatan);
if ($res['success']) {
    $_SESSION['flash_submit_success'] = $res['message'];
} else {
    $_SESSION['flash_submit_error'] = $res['message'];
}

$redirect = ($_POST['redirect_to'] ?? '') === 'detail'
    ? BASE_URL . '/detail.php?id=' . $idPengajuan
    : BASE_URL . '/analis/upload_folder.php?id=' . $idPengajuan;
header('Location: ' . $redirect);
exit;
