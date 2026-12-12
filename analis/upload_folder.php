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
        $kelengkapan = checkKelengkapanPengajuanUntukKirim($pdo, (int) $data['id_pengajuan']);
        $statusInfo = getDetailedStatusInfo($pdo, $data);
        $nomorPengajuan = formatNomorPengajuan($data);
        $lastUploadAt = null;
        try {
            $stmtLU = $pdo->prepare("SELECT MAX(created_at) FROM pengajuan_dokumen WHERE id_pengajuan = ? AND is_deleted = 0");
            $stmtLU->execute([(int) $data['id_pengajuan']]);
            $lastUploadAt = $stmtLU->fetchColumn() ?: null;
        } catch (Throwable $e) {}
    }
}

$flashSubmitSuccess = $_SESSION['flash_submit_success'] ?? '';
$flashSubmitError = $_SESSION['flash_submit_error'] ?? '';
unset($_SESSION['flash_submit_success'], $_SESSION['flash_submit_error']);

$page_title = 'Upload Folder & Dokumen Pendukung';
$page_subtitle = 'Unggah satu folder foto, arsip ZIP, atau dokumen per kategori terpisah dari MASTER Excel';
$page_actions = $data
    ? '<a href="../detail.php?id=' . (int) $data['id_pengajuan'] . '" class="btn btn-secondary btn-sm">Lihat Detail Pengajuan #' . (int) $data['id_pengajuan'] . ' &rarr;</a>'
    : '';
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($page_title) ?> - Bank Wonosobo</title>
    <link rel="stylesheet" href="../assets/style.css">
    <script>window.__CSRF_TOKEN__ = <?= json_encode(generateCsrfToken(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
    <style>
        .uf-wrap { max-width: 1220px; margin: 0 auto; }
        .uf-selector-card {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            padding: 1.25rem 1.5rem;
            margin-bottom: 1.25rem;
            box-shadow: 0 2px 8px rgba(15, 23, 42, 0.04);
        }
        .uf-selector-row {
            display: grid;
            grid-template-columns: 1fr auto;
            gap: 1rem;
            align-items: end;
        }
        @media (max-width: 768px) {
            .uf-selector-row { grid-template-columns: 1fr; }
        }
        .uf-select {
            width: 100%;
            padding: 0.62rem 0.85rem;
            border: 1px solid #cbd5e1;
            border-radius: 8px;
            font-size: 0.9rem;
            background: #f8fafc;
            color: #0f172a;
        }
        .uf-guide-strip {
            display: flex;
            flex-wrap: wrap;
            gap: 0.45rem;
            margin-top: 0.9rem;
            padding-top: 0.85rem;
            border-top: 1px solid #f1f5f9;
            align-items: center;
        }
        .uf-chip {
            font-size: 0.74rem;
            font-weight: 600;
            padding: 0.25rem 0.55rem;
            border-radius: 6px;
            background: #f1f5f9;
            color: #334155;
            border: 1px solid #e2e8f0;
        }
    </style>
</head>
<body>
    <?php include __DIR__ . '/../includes/navbar.php'; ?>

    <div class="container">
        <?php include __DIR__ . '/../includes/page_header.inc.php'; ?>

        <div class="uf-wrap">
            <?php if ($flashSubmitSuccess !== ''): ?>
                <div class="alert alert-success" style="margin-bottom:1rem;">✔ <?= htmlspecialchars($flashSubmitSuccess) ?></div>
            <?php endif; ?>
            <?php if ($flashSubmitError !== ''): ?>
                <div class="alert alert-danger" style="margin-bottom:1rem;">⚠️ <?= htmlspecialchars($flashSubmitError) ?></div>
            <?php endif; ?>

            <div class="uf-selector-card">
                <div class="uf-selector-row">
                    <div>
                        <label for="select_pengajuan_folder" style="display:block; font-weight:700; font-size:0.86rem; margin-bottom:0.45rem; color:#1e293b;">
                            Pilih Pengajuan Kredit (ID Unik)
                        </label>
                        <select id="select_pengajuan_folder" class="uf-select"
                                onchange="if(this.value){ window.location.href='upload_folder.php?id=' + encodeURIComponent(this.value); }">
                            <?php if (empty($pengajuanList)): ?>
                                <option value="">-- Belum ada data pengajuan --</option>
                            <?php else: ?>
                                <?php foreach ($pengajuanList as $p): ?>
                                    <option value="<?= (int) $p['id_pengajuan'] ?>" <?= ((int) $p['id_pengajuan'] === $selectedId) ? 'selected' : '' ?>>
                                        #<?= (int) $p['id_pengajuan'] ?> — <?= htmlspecialchars($p['nama_debitur'] ?? '-') ?>
                                        (<?= formatRupiah($p['jumlah_kredit'] ?? 0) ?> | <?= htmlspecialchars(getStatusLabel($p['status_pengajuan'] ?? 'draft')) ?>)
                                    </option>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </select>
                    </div>
                    <?php if ($data): ?>
                    <div style="display:flex; gap:0.5rem; flex-wrap:wrap;">
                        <span class="badge <?= $can_edit ? 'badge-success' : 'badge-warning' ?>" style="padding:0.55rem 0.85rem; font-size:0.8rem;">
                            Status: <?= htmlspecialchars(getStatusLabel($data['status_pengajuan'] ?? 'draft')) ?>
                        </span>
                    </div>
                    <?php endif; ?>
                </div>

                <div class="uf-guide-strip">
                    <span style="font-size:0.76rem; font-weight:700; color:#475569;">Struktur 6 Folder Wajib:</span>
                    <?php foreach (PengajuanDocumentService::FOLDERS as $fKey => $fLabel): ?>
                        <span class="uf-chip" title="<?= htmlspecialchars($fLabel) ?>"><?= htmlspecialchars($fKey) ?></span>
                    <?php endforeach; ?>
                </div>

                <?php if ($data): ?>
                    <div style="margin-top:1rem; padding:1rem; background:#f8fafc; border:1px solid #e2e8f0; border-radius:10px;">
                        <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(180px, 1fr)); gap:0.75rem; font-size:0.84rem;">
                            <div>
                                <span style="color:#64748b; display:block; font-size:0.74rem;">Nomor Pengajuan</span>
                                <strong><?= htmlspecialchars($nomorPengajuan) ?></strong>
                            </div>
                            <div>
                                <span style="color:#64748b; display:block; font-size:0.74rem;">Nama Debitur</span>
                                <strong><?= htmlspecialchars($data['nama_debitur'] ?? '-') ?></strong>
                            </div>
                            <div>
                                <span style="color:#64748b; display:block; font-size:0.74rem;">Tanggal Upload Terakhir</span>
                                <strong><?= $lastUploadAt ? date('d-m-Y H:i', strtotime($lastUploadAt)) : '-' ?></strong>
                            </div>
                            <div>
                                <span style="color:#64748b; display:block; font-size:0.74rem;">File MASTER Excel</span>
                                <strong><?= !empty($kelengkapan['master_doc']) ? htmlspecialchars($kelengkapan['master_doc']['original_filename']) . ' (v' . (int) $kelengkapan['master_doc']['version_number'] . ')' : '<span style="color:#dc2626;">Belum diunggah</span>' ?></strong>
                            </div>
                            <div>
                                <span style="color:#64748b; display:block; font-size:0.74rem;">Total Dokumen &amp; Foto</span>
                                <strong><?= (int) ($kelengkapan['total_docs'] ?? 0) ?> file</strong>
                            </div>
                            <div>
                                <span style="color:#64748b; display:block; font-size:0.74rem;">Status Pengajuan</span>
                                <span class="badge <?= htmlspecialchars($statusInfo['badge']) ?>"><?= htmlspecialchars($statusInfo['label']) ?></span>
                            </div>
                        </div>

                        <?php if (!empty($kelengkapan['missing'])): ?>
                            <div class="alert alert-warning" style="margin-top:0.85rem; margin-bottom:0; font-size:0.82rem;">
                                <strong>Kekurangan Dokumen Wajib Sebelum Dikirim:</strong>
                                <ul style="margin:0.3rem 0 0 1.2rem; padding:0;">
                                    <?php foreach ($kelengkapan['missing'] as $miss): ?>
                                        <li><?= htmlspecialchars($miss) ?></li>
                                    <?php endforeach; ?>
                                </ul>
                            </div>
                        <?php endif; ?>

                        <div style="margin-top:0.95rem; display:flex; flex-wrap:wrap; gap:0.65rem; align-items:center;">
                            <?php if (($data['status_pengajuan'] ?? '') === 'draft'): ?>
                                <form method="POST" action="<?= BASE_URL ?>/api/pengajuan_submit.php" style="margin:0;"
                                      onsubmit="return confirm('Apakah Anda yakin ingin mengirim pengajuan kredit ini kepada atasan untuk diperiksa?');">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCsrfToken(), ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="id_pengajuan" value="<?= (int) $data['id_pengajuan'] ?>">
                                    <input type="hidden" name="action" value="kirim_atasan">
                                    <button type="submit" class="btn btn-primary" <?= $kelengkapan['ready'] ? '' : 'disabled style="opacity:0.55; cursor:not-allowed;"' ?>>
                                        📤 KIRIM KE ATASAN
                                    </button>
                                </form>
                            <?php elseif (in_array($data['status_pengajuan'] ?? '', ['revisi', 'ditolak'], true)): ?>
                                <form method="POST" action="<?= BASE_URL ?>/api/pengajuan_submit.php" style="margin:0;"
                                      onsubmit="var c=prompt('Catatan perbaikan untuk atasan (opsional):','Revisi telah dilengkapi'); if(c===null) return false; this.querySelector('[name=catatan]').value=c; return confirm('Kirim ulang pengajuan kredit yang telah direvisi kepada atasan?');">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCsrfToken(), ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="id_pengajuan" value="<?= (int) $data['id_pengajuan'] ?>">
                                    <input type="hidden" name="action" value="kirim_ulang">
                                    <input type="hidden" name="catatan" value="">
                                    <button type="submit" class="btn btn-success">
                                        📤 KIRIM ULANG KE ATASAN
                                    </button>
                                </form>
                            <?php else: ?>
                                <span style="font-size:0.82rem; color:#475569;">
                                    ✔ Pengajuan sudah dikirim<?= !empty($data['submitted_at']) ? ' pada ' . date('d-m-Y H:i', strtotime($data['submitted_at'])) : '' ?>.
                                    Posisi saat ini: <strong><?= htmlspecialchars(getRoleDisplay($data['posisi_saat_ini'] ?? '')) ?></strong>.
                                </span>
                            <?php endif; ?>
                            <a href="riwayat.php?view=status" class="btn btn-secondary btn-sm">Lihat Status Pengajuan &rarr;</a>
                        </div>
                    </div>
                <?php endif; ?>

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
                <div class="card" style="padding:2.5rem; text-align:center; color:#64748b;">
                    Silakan buat pengajuan kredit terlebih dahulu sebelum mengunggah folder foto &amp; dokumen.
                </div>
            <?php endif; ?>
        </div>
    </div>
</body>
</html>
