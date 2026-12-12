<?php
require_once __DIR__ . '/../includes/functions.php';
requireSameRole('analis');

$uid = (int) $_SESSION['user_id'];
$viewMode = (string) ($_GET['view'] ?? 'status');
$search = trim((string) ($_GET['q'] ?? ''));
$filterStatus = trim((string) ($_GET['status'] ?? ''));
$dateFrom = trim((string) ($_GET['date_from'] ?? ''));
$dateTo = trim((string) ($_GET['date_to'] ?? ''));

$where = ["p.input_by = ?"];
$params = [$uid];

if ($search !== '') {
    $where[] = "(p.nama_debitur LIKE ? OR p.nomor_pengajuan LIKE ? OR CONCAT('KRD-', YEAR(p.tanggal_pengajuan), '-', LPAD(p.id_pengajuan, 4, '0')) LIKE ?)";
    $like = '%' . $search . '%';
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
}
if ($dateFrom !== '') {
    $where[] = "DATE(COALESCE(p.submitted_at, p.tanggal_pengajuan)) >= ?";
    $params[] = $dateFrom;
}
if ($dateTo !== '') {
    $where[] = "DATE(COALESCE(p.submitted_at, p.tanggal_pengajuan)) <= ?";
    $params[] = $dateTo;
}

$whereSql = implode(' AND ', $where);
$stmtAll = $pdo->prepare("
    SELECT p.*
    FROM pengajuan_kredit p
    WHERE {$whereSql}
    ORDER BY COALESCE(p.submitted_at, p.tanggal_pengajuan) DESC, p.id_pengajuan DESC
    LIMIT 300
");
$stmtAll->execute($params);
$rawRows = $stmtAll->fetchAll(PDO::FETCH_ASSOC);

// Terapkan filter 11 status secara akurat
$filteredRows = [];
foreach ($rawRows as $r) {
    $stInfo = getDetailedStatusInfo($pdo, $r);
    $r['_status_label'] = $stInfo['label'];
    $r['_status_badge'] = $stInfo['badge'];
    $r['_nomor'] = formatNomorPengajuan($r);

    if ($filterStatus !== '' && strcasecmp($stInfo['label'], $filterStatus) !== 0) {
        continue;
    }
    $filteredRows[] = $r;
}

$perPage = 20;
$pageRiwayat = max(1, (int) ($_GET['page'] ?? 1));
$totalRiwayat = count($filteredRows);
$totalRiwayatPages = max(1, (int) ceil($totalRiwayat / $perPage));
if ($pageRiwayat > $totalRiwayatPages) {
    $pageRiwayat = $totalRiwayatPages;
}
$my_submissions = array_slice($filteredRows, ($pageRiwayat - 1) * $perPage, $perPage);

$statusOptions = [
    'Draft', 'Siap Dikirim', 'Diajukan', 'Dalam Pemeriksaan',
    'Perlu Revisi', 'Revisi Dikerjakan', 'Diajukan Ulang',
    'Menunggu Approval', 'Disetujui', 'Ditolak', 'Disahkan',
];

$page_title = ($viewMode === 'status') ? 'Status Pengajuan Kredit' : 'Revisi & Riwayat Pengajuan';
$page_subtitle = 'Pantau perkembangan status, pemeriksa saat ini, dan riwayat setiap pengajuan Anda';
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($page_title) ?> - Bank Wonosobo</title>
    <link rel="stylesheet" href="../assets/style.css">
</head>
<body>
    <?php include __DIR__ . '/../includes/navbar.php'; ?>

    <div class="container">
        <?php include __DIR__ . '/../includes/page_header.inc.php'; ?>

        <div class="card" style="margin-bottom:1rem; padding:1rem 1.25rem;">
            <form method="GET" style="display:grid; grid-template-columns:repeat(auto-fit, minmax(170px, 1fr)); gap:0.75rem; align-items:end;">
                <input type="hidden" name="view" value="<?= htmlspecialchars($viewMode) ?>">
                <div>
                    <label style="font-size:0.78rem; font-weight:600; display:block; margin-bottom:0.25rem;">Cari Nomor / Nama Debitur</label>
                    <input type="text" name="q" value="<?= htmlspecialchars($search) ?>" placeholder="KRD-2026-0001 / Nama" class="form-control" style="width:100%; padding:0.45rem 0.65rem; border:1px solid #cbd5e1; border-radius:7px;">
                </div>
                <div>
                    <label style="font-size:0.78rem; font-weight:600; display:block; margin-bottom:0.25rem;">Filter Status</label>
                    <select name="status" class="form-control" style="width:100%; padding:0.45rem 0.65rem; border:1px solid #cbd5e1; border-radius:7px;">
                        <option value="">Semua Status</option>
                        <?php foreach ($statusOptions as $opt): ?>
                            <option value="<?= htmlspecialchars($opt) ?>" <?= strcasecmp($filterStatus, $opt) === 0 ? 'selected' : '' ?>><?= htmlspecialchars($opt) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label style="font-size:0.78rem; font-weight:600; display:block; margin-bottom:0.25rem;">Dari Tanggal</label>
                    <input type="date" name="date_from" value="<?= htmlspecialchars($dateFrom) ?>" style="width:100%; padding:0.43rem 0.6rem; border:1px solid #cbd5e1; border-radius:7px;">
                </div>
                <div>
                    <label style="font-size:0.78rem; font-weight:600; display:block; margin-bottom:0.25rem;">Sampai Tanggal</label>
                    <input type="date" name="date_to" value="<?= htmlspecialchars($dateTo) ?>" style="width:100%; padding:0.43rem 0.6rem; border:1px solid #cbd5e1; border-radius:7px;">
                </div>
                <div style="display:flex; gap:0.4rem;">
                    <button type="submit" class="btn btn-primary btn-sm">Filter</button>
                    <a href="riwayat.php?view=<?= urlencode($viewMode) ?>" class="btn btn-secondary btn-sm">Reset</a>
                </div>
            </form>
        </div>

        <div class="card">
            <div class="table-responsive">
                <table class="table-stack">
                    <thead>
                        <tr>
                            <th>No</th>
                            <th>Nomor Pengajuan</th>
                            <th>Nama Debitur</th>
                            <th>Plafond</th>
                            <th>Tanggal Kirim</th>
                            <th>Pemeriksa Saat Ini</th>
                            <th>Status</th>
                            <th>Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($my_submissions)): ?>
                        <tr><td colspan="8" class="text-center">Belum ada pengajuan sesuai filter.</td></tr>
                        <?php else: ?>
                            <?php $no = ($pageRiwayat - 1) * $perPage + 1; ?>
                            <?php foreach ($my_submissions as $s):
                                $tglKirim = !empty($s['submitted_at']) ? date('d-m-Y H:i', strtotime($s['submitted_at'])) : date('d-m-Y', strtotime($s['tanggal_pengajuan']));
                                $posNow = (string) ($s['posisi_saat_ini'] ?? 'analis');
                                $posLabel = in_array($posNow, ['selesai', 'disetujui'], true) ? 'Selesai' : getRoleDisplay($posNow);
                                $isRevisi = in_array($s['_status_label'], ['Perlu Revisi', 'Revisi Dikerjakan'], true);
                            ?>
                            <tr>
                                <td data-label="No"><?= $no++ ?></td>
                                <td data-label="Nomor"><code><?= htmlspecialchars($s['_nomor']) ?></code></td>
                                <td data-label="Debitur" class="font-medium"><?= htmlspecialchars($s['nama_debitur']) ?></td>
                                <td data-label="Plafond"><?= formatRupiah($s['jumlah_kredit']) ?></td>
                                <td data-label="Tgl Kirim"><?= htmlspecialchars($tglKirim) ?></td>
                                <td data-label="Pemeriksa"><span class="badge badge-process"><?= htmlspecialchars($posLabel) ?></span></td>
                                <td data-label="Status"><span class="badge <?= htmlspecialchars($s['_status_badge']) ?>"><?= htmlspecialchars($s['_status_label']) ?></span></td>
                                <td data-label="Aksi" style="display:flex; gap:0.3rem; flex-wrap:wrap;">
                                    <?php if ($isRevisi): ?>
                                        <a href="upload_folder.php?id=<?= (int) $s['id_pengajuan'] ?>" class="btn btn-warning btn-sm">Revisi</a>
                                    <?php elseif (in_array($s['_status_label'], ['Draft', 'Siap Dikirim'], true)): ?>
                                        <a href="upload_folder.php?id=<?= (int) $s['id_pengajuan'] ?>" class="btn btn-primary btn-sm">Upload &amp; Kirim</a>
                                    <?php endif; ?>
                                    <a href="../detail.php?id=<?= (int) $s['id_pengajuan'] ?>" class="btn btn-secondary btn-sm">Detail</a>
                                    <button type="button" class="btn btn-light btn-sm" onclick="openStatusHistory(<?= (int) $s['id_pengajuan'] ?>)">Riwayat</button>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <?php if ($totalRiwayatPages > 1): ?>
            <div class="pagination">
                <?php if ($pageRiwayat > 1): ?>
                    <a href="?view=<?= urlencode($viewMode) ?>&q=<?= urlencode($search) ?>&status=<?= urlencode($filterStatus) ?>&date_from=<?= urlencode($dateFrom) ?>&date_to=<?= urlencode($dateTo) ?>&page=<?= (int) ($pageRiwayat - 1) ?>">Prev</a>
                <?php endif; ?>
                <span class="active"><?= (int) $pageRiwayat ?> / <?= (int) $totalRiwayatPages ?></span>
                <?php if ($pageRiwayat < $totalRiwayatPages): ?>
                    <a href="?view=<?= urlencode($viewMode) ?>&q=<?= urlencode($search) ?>&status=<?= urlencode($filterStatus) ?>&date_from=<?= urlencode($dateFrom) ?>&date_to=<?= urlencode($dateTo) ?>&page=<?= (int) ($pageRiwayat + 1) ?>">Next</a>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Modal Riwayat Status -->
    <div id="statusHistoryModal" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,.75); z-index:9999; align-items:center; justify-content:center; padding:1rem;">
        <div style="background:#fff; border-radius:12px; max-width:740px; width:100%; max-height:88vh; overflow:auto; padding:1.25rem;">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:0.85rem; border-bottom:1px solid #e2e8f0; padding-bottom:0.6rem;">
                <h4 id="shTitle" style="margin:0;">Riwayat Status Pengajuan</h4>
                <button type="button" class="btn btn-danger btn-sm" onclick="document.getElementById('statusHistoryModal').style.display='none'">✕</button>
            </div>
            <div id="shBody">Memuat riwayat...</div>
        </div>
    </div>

    <script>
        function openStatusHistory(idPengajuan) {
            const modal = document.getElementById('statusHistoryModal');
            const body = document.getElementById('shBody');
            modal.style.display = 'flex';
            body.innerHTML = 'Memuat riwayat status...';
            fetch('<?= BASE_URL ?>/api/pengajuan_history.php?id_pengajuan=' + idPengajuan)
                .then(r => r.json())
                .then(d => {
                    if (!d.success) { body.innerHTML = '<p>' + (d.message || 'Gagal memuat.') + '</p>'; return; }
                    document.getElementById('shTitle').textContent = 'Riwayat Status: ' + d.nomor_pengajuan + ' — ' + d.nama_debitur;
                    let html = '<table style="width:100%; border-collapse:collapse; font-size:0.82rem;">' +
                        '<thead><tr style="background:#f8fafc;"><th style="padding:0.45rem; border-bottom:1px solid #cbd5e1; text-align:left;">Tanggal</th><th style="padding:0.45rem; border-bottom:1px solid #cbd5e1; text-align:left;">Pengguna</th><th style="padding:0.45rem; border-bottom:1px solid #cbd5e1; text-align:left;">Aktivitas</th><th style="padding:0.45rem; border-bottom:1px solid #cbd5e1; text-align:left;">Status</th></tr></thead><tbody>';
                    (d.history || []).forEach(h => {
                        html += `<tr>
                            <td style="padding:0.4rem; border-bottom:1px solid #f1f5f9; white-space:nowrap;">${h.tanggal || '-'}</td>
                            <td style="padding:0.4rem; border-bottom:1px solid #f1f5f9;">${h.pengguna || '-'} <small style="color:#64748b;">(${h.user_role || ''})</small></td>
                            <td style="padding:0.4rem; border-bottom:1px solid #f1f5f9;">${h.aktivitas || ''}${h.catatan ? '<br><small style="color:#475569;">Catatan: ' + h.catatan + '</small>' : ''}</td>
                            <td style="padding:0.4rem; border-bottom:1px solid #f1f5f9;"><strong>${h.status_label || ''}</strong></td>
                        </tr>`;
                    });
                    html += '</tbody></table>';
                    body.innerHTML = html;
                });
        }
    </script>
</body>
</html>
