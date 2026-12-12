<?php
require_once __DIR__ . '/../includes/functions.php';

header('Content-Type: application/json; charset=utf-8');

if (!isLoggedIn()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

$idPengajuan = intval($_GET['id_pengajuan'] ?? 0);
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
    echo json_encode(['success' => false, 'message' => 'Akses ditolak.']);
    exit;
}

$history = [];
try {
    $stmtH = $pdo->prepare("
        SELECT h.created_at AS tanggal, COALESCE(u.nama, '-') AS pengguna, h.user_role, h.aktivitas, h.status_label, h.catatan
        FROM pengajuan_status_history h
        LEFT JOIN users u ON h.id_user = u.id_user
        WHERE h.id_pengajuan = ?
        ORDER BY h.created_at ASC, h.id_history ASC
    ");
    $stmtH->execute([$idPengajuan]);
    $history = $stmtH->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
}

// Fallback untuk pengajuan lama yang belum memiliki record di pengajuan_status_history
if (empty($history)) {
    $history[] = [
        'tanggal' => $pengajuan['tanggal_pengajuan'],
        'pengguna' => '-',
        'user_role' => 'analis',
        'aktivitas' => 'Membuat pengajuan',
        'status_label' => 'Draft',
        'catatan' => null,
    ];
    $stmtA = $pdo->prepare("
        SELECT ak.tanggal_approval AS tanggal, COALESCE(u.nama, 'Sistem') AS pengguna, ak.level_approval AS user_role,
               CONCAT('Keputusan: ', UPPER(ak.keputusan)) AS aktivitas,
               UPPER(ak.keputusan) AS status_label, ak.catatan
        FROM approval_kredit ak
        LEFT JOIN users u ON ak.id_user = u.id_user
        WHERE ak.id_pengajuan = ?
        ORDER BY ak.tanggal_approval ASC, ak.id_approval ASC
    ");
    $stmtA->execute([$idPengajuan]);
    foreach ($stmtA->fetchAll(PDO::FETCH_ASSOC) as $rowA) {
        $history[] = $rowA;
    }
}

echo json_encode([
    'success' => true,
    'nomor_pengajuan' => formatNomorPengajuan($pengajuan),
    'nama_debitur' => $pengajuan['nama_debitur'] ?? '-',
    'history' => $history,
]);
