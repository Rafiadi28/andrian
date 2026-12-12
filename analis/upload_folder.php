<?php
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../helpers/PengajuanDocumentService.php';

if (!isLoggedIn()) {
    header("Location: " . BASE_URL . "/auth/login.php");
    exit;
}

$role = (string) ($_SESSION['role'] ?? '');
if (!in_array($role, ['analis', 'Superadmin'], true)) {
    http_response_code(403);
    die('Akses ditolak. Menu ini khusus untuk Analis atau Superadmin.');
}

$userId = (int) ($_SESSION['user_id'] ?? 0);

// Ambil daftar pengajuan yang dapat diakses user
if ($role === 'Superadmin') {
    $stmtList = $pdo->query("
        SELECT id_pengajuan, nama_debitur, nik, jumlah_kredit, status_pengajuan, tanggal_pengajuan
        FROM pengajuan_kredit
        ORDER BY id_pengajuan DESC
        LIMIT 100
    ");
} else {
    $stmtList = $pdo->prepare("
        SELECT id_pengajuan, nama_debitur, nik, jumlah_kredit, status_pengajuan, tanggal_pengajuan
        FROM pengajuan_kredit
        WHERE input_by = ?
        ORDER BY id_pengajuan DESC
        LIMIT 100
    ");
    $stmtList->execute([$userId]);
}
$pengajuanList = $stmtList->fetchAll(PDO::FETCH_ASSOC);

$selectedId = intval($_GET['id'] ?? 0);
if ($selectedId <= 0 && !empty($pengajuanList)) {
    $selectedId = (int) $pengajuanList[0]['id_pengajuan'];
}

$data = null;
$can_edit = false;
if ($selectedId > 0) {
    $stmtD = $pdo->prepare("SELECT * FROM pengajuan_kredit WHERE id_pengajuan = ?");
    $stmtD->execute([$selectedId]);
    $data = $stmtD->fetch(PDO::FETCH_ASSOC);
    if ($data && !canAccessPengajuanDetail($data)) {
        $data = null;
    }
    if ($data) {
        $can_edit = canEditPengajuan($data);
    }
}

$page_title = 'Upload Folder & Dokumen';
$page_subtitle = 'Unggah satu folder foto, arsip ZIP, atau dokumen per kategori terpisah dari MASTER Excel';
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Upload Folder &amp; Dokumen - Bank Wonosobo</title>
    <link rel="stylesheet" href="../assets/style.css">
    <script>window.__CSRF_TOKEN__ = <?= json_encode(generateCsrfToken(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
</head>
<body>
    <?php include __DIR__ . '/../includes/navbar.php'; ?>

    <div class="main-content">
        <div class="card" style="padding:1.25rem; margin-bottom:1rem;">
            <div style="display:flex; flex-wrap:wrap; justify-content:space-between; align-items:flex-end; gap:1rem;">
                <div style="flex:1; min-width:260px;">
                    <label for="select_pengajuan_folder" style="display:block; font-weight:700; font-size:0.88rem; margin-bottom:0.4rem; color:#0f172a;">
                        Pilih Pengajuan Kredit (ID Unik)
                    </label>
                    <select id="select_pengajuan_folder" class="form-control" style="width:100%; padding:0.55rem; border:1px solid #cbd5e1; border-radius:8px;"
                            onchange="if(this.value){ window.location.href='upload_folder.php?id=' + encodeURIComponent(this.value); }">
                        <?php if (empty($pengajuanList)): ?>
                            <option value="">-- Belum ada data pengajuan --</option>
                        <?php else: ?>
                            <?php foreach ($pengajuanList as $p): ?>
                                <option value="<?= (int) $p['id_pengajuan'] ?>" <?= ((int) $p['id_pengajuan'] === $selectedId) ? 'selected' : '' ?>>
                                    #<?= (int) $p['id_pengajuan'] ?> — <?= htmlspecialchars($p['nama_debitur'] ?? '-') ?>
                                    (<?= formatRupiah($p['jumlah_kredit'] ?? 0) ?> | <?= strtoupper((string) ($p['status_pengajuan'] ?? 'draft')) ?>)
                                </option>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </select>
                </div>
                <?php if ($data): ?>
                    <div>
                        <a href="../detail.php?id=<?= (int) $data['id_pengajuan'] ?>" class="btn btn-secondary btn-sm">
                            Lihat Detail Lengkap Pengajuan #<?= (int) $data['id_pengajuan'] ?> &rarr;
                        </a>
                    </div>
                <?php endif; ?>
            </div>

            <?php if ($data && !$can_edit): ?>
                <div class="alert alert-warning" style="margin-top:0.85rem; margin-bottom:0;">
                    Pengajuan <strong>#<?= (int) $data['id_pengajuan'] ?></strong> berstatus <strong><?= htmlspecialchars(getStatusLabel($data['status_pengajuan'] ?? '')) ?></strong> sehingga mode upload/edit terkunci (hanya lihat/unduh). Pilih pengajuan berstatus <em>Draft</em> atau <em>Perlu Revisi</em> untuk mengunggah folder.
                </div>
            <?php endif; ?>
        </div>

        <?php if ($data): ?>
            <?php include __DIR__ . '/../includes/dokumen_pengajuan_panel.php'; ?>
            <?php if ($can_edit): ?>
            <script>
                document.addEventListener('DOMContentLoaded', function() {
                    if (typeof dmToggleUploadPanel === 'function') {
                        dmToggleUploadPanel('folder');
                    }
                });
            </script>
            <?php endif; ?>
        <?php else: ?>
            <div class="card" style="padding:2rem; text-align:center; color:#64748b;">
                Silakan buat pengajuan kredit terlebih dahulu sebelum mengunggah folder foto &amp; dokumen.
            </div>
        <?php endif; ?>
    </div>
</body>
</html>
