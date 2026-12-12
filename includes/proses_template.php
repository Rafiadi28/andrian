<?php
/**
 * Shared Template for Approval Process Pages (Kasubag, Kabag, Kadiv, Direksi)
 * Variables expected: $my_role (e.g. 'kadiv_kredit')
 */

require_once __DIR__ . '/functions.php';

if (!isset($my_role)) {
    die('Role not defined for this process.');
}
requireSameRole($my_role);

// Handle Decision (delegated to central processApproval)
if (isset($_POST['submit_decision'])) {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $error = 'Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.';
    } else {
        $id_pengajuan = intval($_POST['id_pengajuan'] ?? 0);
        $keputusan = trim((string)($_POST['keputusan'] ?? ''));
        $catatan = trim((string)($_POST['catatan'] ?? ''));
        $revisi_tabs = $_POST['revisi_tabs'] ?? [];

        $res = processApproval($pdo, $id_pengajuan, $my_role, $_SESSION['user_id'], $keputusan, $catatan, $revisi_tabs);
        if ($res['success']) $success = $res['message']; else $error = $res['message'];
    }
}

// Get filters from GET
$search = trim($_GET['search'] ?? '');
$sort = $_GET['sort'] ?? 'tanggal_pengajuan';
$order = $_GET['order'] ?? 'ASC';
$page = intval($_GET['page'] ?? 1);
$per_page = intval($_GET['per_page'] ?? 10);
if ($per_page < 5 || $per_page > 100) $per_page = 10;

// Validate sort column (prevent SQL injection)
$valid_sorts = ['tanggal_pengajuan', 'nama_debitur', 'jumlah_kredit', 'status_pengajuan'];
if (!in_array($sort, $valid_sorts)) $sort = 'tanggal_pengajuan';
if (!in_array(strtoupper($order), ['ASC', 'DESC'])) $order = 'ASC';

// Toggle order for column header click
$toggle_order = ($order === 'ASC') ? 'DESC' : 'ASC';

$activeStat = pengajuanStatusesActivePipeline();
$phStat = implode(',', array_fill(0, count($activeStat), '?'));

// Build WHERE clause
$where_parts = ["posisi_saat_ini = ?", "status_pengajuan IN ($phStat)"];
$params = array_merge([$my_role], $activeStat);

if (!empty($search)) {
    $where_parts[] = "(nama_debitur LIKE ? OR pekerjaan LIKE ? OR nik LIKE ?)";
    $search_param = "%$search%";
    $params = array_merge($params, [$search_param, $search_param, $search_param]);
}

$where_clause = implode(' AND ', $where_parts);

// Get total count
$stmt = $pdo->prepare("SELECT COUNT(*) FROM pengajuan_kredit WHERE $where_clause");
$stmt->execute($params);
$total_records = $stmt->fetchColumn();
$total_pages = ceil($total_records / $per_page);
if ($page < 1) $page = 1;
if ($page > $total_pages && $total_pages > 0) $page = $total_pages;

$offset = ($page - 1) * $per_page;

// Get paginated data (Optimized SELECT)
$select_cols = "p.id_pengajuan, p.nomor_pengajuan, p.tanggal_pengajuan, p.submitted_at, p.nama_debitur, p.pekerjaan, p.jumlah_kredit, p.jenis_kredit, p.status_pengajuan, p.posisi_saat_ini, p.last_revision_at, u.nama AS nama_analis";
$where_aliased = str_replace(
    ['posisi_saat_ini', 'status_pengajuan', 'nama_debitur', 'pekerjaan', 'nik'],
    ['p.posisi_saat_ini', 'p.status_pengajuan', 'p.nama_debitur', 'p.pekerjaan', 'p.nik'],
    $where_clause
);
$sort_aliased = 'p.' . $sort;
$stmt = $pdo->prepare("SELECT $select_cols FROM pengajuan_kredit p LEFT JOIN users u ON p.input_by = u.id_user WHERE $where_aliased ORDER BY $sort_aliased $order LIMIT " . intval($per_page) . " OFFSET " . intval($offset));
$stmt->execute($params);
$pending_items = $stmt->fetchAll();

// Load compliance assessment status for each item (informational only — no longer blocks approval)
$compliance_status_cache = [];
if (!empty($pending_items)) {
    $ids_list = implode(',', array_map(function($item) { return intval($item['id_pengajuan']); }, $pending_items));
    try {
        $stmt_compliance = $pdo->prepare("SELECT id_pengajuan, 
            CASE 
                WHEN id_assessment IS NOT NULL AND checklist_data IS NOT NULL AND kesimpulan IS NOT NULL 
                THEN 'lengkap'
                WHEN id_assessment IS NOT NULL 
                THEN 'partial'
                ELSE 'tidak_ada'
            END as status
            FROM assessment_kepatuhan 
            WHERE id_pengajuan IN ($ids_list)");
        $stmt_compliance->execute();
        foreach ($stmt_compliance->fetchAll(PDO::FETCH_ASSOC) as $comp) {
            $compliance_status_cache[$comp['id_pengajuan']] = $comp['status'];
        }
    } catch (Exception $e) {
        // assessment_kepatuhan may not exist — ignore gracefully
    }
}

// Helper function to check if compliance assessment is complete for an item
function getComplianceStatusBadge($id_pengajuan) {
    global $compliance_status_cache;
    $status = $compliance_status_cache[$id_pengajuan] ?? 'tidak_ada';

    if ($status === 'lengkap') {
        return '<span class="badge badge-success" title="Assessment kepatuhan sudah lengkap">Compliance OK</span>';
    } elseif ($status === 'partial') {
        return '<span class="badge badge-warning" title="Assessment kepatuhan masih belum lengkap">Partial</span>';
    }
    return '<span class="badge badge-danger" title="Menunggu assessment kepatuhan">Belum Ada</span>';
}

// URL helper function
function build_url_proses($params_override = []) {
    $base_params = [
        'search' => $_GET['search'] ?? '',
        'sort' => $_GET['sort'] ?? 'tanggal_pengajuan',
        'order' => $_GET['order'] ?? 'ASC',
        'page' => $_GET['page'] ?? 1,
        'per_page' => $_GET['per_page'] ?? 10,
    ];
    $final_params = array_merge($base_params, $params_override);
    return '?' . http_build_query(array_filter($final_params));
}

// Sort link helper
function sort_link_proses($column, $label) {
    global $sort, $order, $toggle_order;
    $new_order = ($sort === $column) ? $toggle_order : 'ASC';
    $arrow = ($sort === $column) ? (($order === 'ASC') ? ' ↑' : ' ↓') : '';
    $url = build_url_proses(['sort' => $column, 'order' => $new_order, 'page' => 1]);
    return "<a href=\"$url\" class=\"sort-link\">$label$arrow</a>";
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Proses Approval - <?= strtoupper(str_replace('_', ' ', $my_role)) ?></title>
    <link rel="stylesheet" href="../assets/style.css">
</head>
<body>
    <?php include __DIR__ . '/navbar.php'; ?>

    <div class="container">
        <?php
        $page_title = 'Antrian Proses';
        $page_subtitle = 'Pengajuan yang menunggu keputusan ' . ucwords(str_replace('_', ' ', $my_role));
        include __DIR__ . '/page_header.inc.php';
        ?>

        <?php if(isset($success)): ?><div class="alert alert-success"><?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
        <?php if(isset($error)): ?><div class="alert alert-error"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>

        <!-- Filter Section -->
        <div class="filter-section">
            <form method="GET" class="mb-0">
                <div class="filter-row">
                    <div>
                        <label class="filter-label">Cari Debitur/NIK</label>
                        <input type="text" name="search" placeholder="Nama atau NIK..." value="<?= htmlspecialchars($search) ?>" class="w-full">
                    </div>
                    <div>
                        <label class="filter-label">Per Halaman</label>
                        <select name="per_page" class="w-full">
                            <option value="10" <?= $per_page == 10 ? 'selected' : '' ?>>10 records</option>
                            <option value="25" <?= $per_page == 25 ? 'selected' : '' ?>>25 records</option>
                            <option value="50" <?= $per_page == 50 ? 'selected' : '' ?>>50 records</option>
                            <option value="100" <?= $per_page == 100 ? 'selected' : '' ?>>100 records</option>
                        </select>
                    </div>
                    <div></div>
                    <div></div>
                    <button type="submit" class="btn btn-primary">Cari</button>
                    <a href="?" class="btn btn-secondary">Reset</a>
                </div>
            </form>
        </div>

        <div class="record-info">
            Menampilkan <strong><?= count($pending_items) ?></strong> dari <strong><?= $total_records ?></strong> pengajuan
            <?php if (!empty($search)): ?><span class="search-highlight"> — "<?= htmlspecialchars($search) ?>"</span><?php endif; ?>
        </div>

        <div class="card">
            <?php if(empty($pending_items)): ?>
                <div class="empty-state">
                    <?php if (!empty($search)): ?>
                        <p>Tidak ada hasil untuk pencarian tersebut. <a href="?">Lihat semua</a></p>
                    <?php else: ?>
                        <p>Tidak ada pengajuan yang perlu diproses.</p>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table-stack">
                        <thead>
                            <tr>
                                <th>Nomor Pengajuan</th>
                                <th><?= sort_link_proses('nama_debitur', 'Debitur') ?></th>
                                <th>Analis</th>
                                <th><?= sort_link_proses('jumlah_kredit', 'Plafond') ?></th>
                                <th><?= sort_link_proses('tanggal_pengajuan', 'Tgl Kirim') ?></th>
                                <th>Status Pemeriksaan</th>
                                <th>Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach($pending_items as $item):
                                $stInfoItem = getDetailedStatusInfo($pdo, $item);
                                $tglKirimItem = !empty($item['submitted_at']) ? date('d/m/Y H:i', strtotime($item['submitted_at'])) : date('d/m/Y', strtotime($item['tanggal_pengajuan']));
                            ?>
                            <tr>
                                <td data-label="Nomor"><code><?= htmlspecialchars(formatNomorPengajuan($item)) ?></code></td>
                                <td data-label="Debitur">
                                    <strong><?= htmlspecialchars($item['nama_debitur']) ?></strong><br>
                                    <small class="text-muted"><?= htmlspecialchars($item['pekerjaan']) ?></small>
                                </td>
                                <td data-label="Analis"><?= htmlspecialchars($item['nama_analis'] ?? '-') ?></td>
                                <td data-label="Plafond"><?= formatRupiah($item['jumlah_kredit']) ?></td>
                                <td data-label="Tgl Kirim"><?= htmlspecialchars($tglKirimItem) ?></td>
                                <td data-label="Status"><span class="badge <?= htmlspecialchars($stInfoItem['badge']) ?>"><?= htmlspecialchars($stInfoItem['label']) ?></span></td>
                                <td data-label="Aksi">
                                    <div class="table-actions">
                                        <a href="../detail.php?id=<?= $item['id_pengajuan'] ?>" class="btn btn-primary btn-sm">Detail</a>
                                        <button onclick="openModal('<?= $item['id_pengajuan'] ?>', '<?= htmlspecialchars($item['nama_debitur'], ENT_QUOTES) ?>', '<?= formatRupiah($item['jumlah_kredit']) ?>')" class="btn btn-secondary btn-sm">Proses</button>
                                    </div>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <!-- Pagination -->
                <?php if ($total_pages > 1): ?>
                <div class="pagination">
                    <?php if ($page > 1): ?>
                        <a href="<?= build_url_proses(['page' => 1]) ?>" title="Halaman pertama">« Awal</a>
                        <a href="<?= build_url_proses(['page' => $page - 1]) ?>" title="Halaman sebelumnya">‹ Prev</a>
                    <?php endif; ?>

                    <?php
                    $start = max(1, $page - 2);
                    $end = min($total_pages, $page + 2);
                    if ($start > 1): ?>
                        <span>...</span>
                    <?php endif; ?>

                    <?php for ($i = $start; $i <= $end; $i++): ?>
                        <?php if ($i === $page): ?>
                            <span class="active"><?= $i ?></span>
                        <?php else: ?>
                            <a href="<?= build_url_proses(['page' => $i]) ?>"><?= $i ?></a>
                        <?php endif; ?>
                    <?php endfor; ?>

                    <?php if ($end < $total_pages): ?>
                        <span>...</span>
                    <?php endif; ?>

                    <?php if ($page < $total_pages): ?>
                        <a href="<?= build_url_proses(['page' => $page + 1]) ?>" title="Halaman berikutnya">Next ›</a>
                        <a href="<?= build_url_proses(['page' => $total_pages]) ?>" title="Halaman terakhir">Akhir »</a>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>

    <!-- Modal Decision -->
    <div id="modal-approve" class="modal-overlay" style="display:none; padding:15px; overflow-y:auto; align-items:center; justify-content:center;">
        <div class="modal-content px-4 py-4" style="max-width:720px; width:100%; max-height: 95vh; overflow-y: auto;">
            <h3 class="modal-header">Proses Pengajuan</h3>
            
            <div class="modal-info" style="display:grid; grid-template-columns: 1fr 1fr; gap:12px; align-items:start;">
                <div>
                    <p style="margin:0 0 4px 0; color:#334155; font-size:0.85rem;">Debitur</p>
                    <strong id="p_nama" style="display:block; font-size:1rem; color:#0f172a;"></strong>
                </div>
                <div>
                    <p style="margin:0 0 4px 0; color:#334155; font-size:0.85rem;">Nominal Pengajuan</p>
                    <strong id="p_nominal" style="display:block; font-size:1rem; color:#0f172a;"></strong>
                </div>
            </div>

            <form method="POST">
                <input type="hidden" name="id_pengajuan" id="p_id">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCsrfToken(), ENT_QUOTES, 'UTF-8') ?>">
                <div class="form-group">
                    <label>Catatan Keputusan (Wajib)</label>
                    <textarea name="catatan" rows="3" required placeholder="Berikan alasan persetujuan atau penolakan..." class="w-full"></textarea>
                </div>
                <div class="form-group" style="margin-bottom:10px;">
                    <label>Keputusan</label>
                    <select name="keputusan" id="select_keputusan" required class="w-full">
                        <?php if ($my_role === 'kepatuhan'): ?>
                            <option value="revisi">LENGKAPI (Kembalikan untuk Revisi)</option>
                            <option value="setuju">TERUSKAN ke Atasan</option>
                        <?php else: ?>
                            <option value="setuju">SETUJUI & TERUSKAN</option>
                            <option value="revisi">KEMBALIKAN / REVISI</option>
                            <option value="tolak">TOLAK</option>
                        <?php endif; ?>
                    </select>
                </div>
                
                <!-- NEW: Checkbox Container for Revisi -->
                <div id="revisi_tabs_container" style="display:none; margin-bottom:15px; border:1px solid #cbd5e1; border-radius:8px; padding:10px; background:#f8fafc;">
                    <label style="font-weight:600; font-size:0.85rem; color:#0f172a; margin-bottom:6px; display:block;">Pilih Tab yang Harus Diperbaiki (Wajib)</label>
                    <div style="display:flex; flex-wrap:wrap; gap:8px; font-size:0.85rem;">
                        <label style="display:inline-flex; align-items:center; gap:4px; margin:0;"><input type="checkbox" name="revisi_tabs[]" value="pemohon"> Data Pribadi</label>
                        <label style="display:inline-flex; align-items:center; gap:4px; margin:0;"><input type="checkbox" name="revisi_tabs[]" value="usaha"> Usaha/Neraca</label>
                        <label style="display:inline-flex; align-items:center; gap:4px; margin:0;"><input type="checkbox" name="revisi_tabs[]" value="penghasilan"> Penghasilan</label>
                        <label style="display:inline-flex; align-items:center; gap:4px; margin:0;"><input type="checkbox" name="revisi_tabs[]" value="struktur"> Struktur Kredit</label>
                        <label style="display:inline-flex; align-items:center; gap:4px; margin:0;"><input type="checkbox" name="revisi_tabs[]" value="agunan"> Agunan</label>
                        <label style="display:inline-flex; align-items:center; gap:4px; margin:0;"><input type="checkbox" name="revisi_tabs[]" value="6c"> Analisa 6C</label>
                        <label style="display:inline-flex; align-items:center; gap:4px; margin:0;"><input type="checkbox" name="revisi_tabs[]" value="scoring"> Review/Scoring</label>
                    </div>
                    <p style="font-size:0.7rem; color:#64748b; margin:6px 0 0 0;">*Tab yang tidak dicentang akan otomatis terkunci (Approved).</p>
                </div>

                <div class="modal-footer" style="margin-top:10px;">
                    <button type="button" onclick="document.getElementById('modal-approve').style.display='none'" class="btn btn-secondary">Batal</button>
                    <button type="submit" name="submit_decision" id="btn_submit_decision" class="btn btn-primary">Simpan Keputusan</button>
                </div>
            </form>
        </div>
    </div>

    <script>
        function openModal(id, nama, nominal) {
            document.getElementById('modal-approve').style.display = 'flex';
            document.getElementById('p_id').value = id;
            document.getElementById('p_nama').innerText = nama;
            document.getElementById('p_nominal').innerText = nominal;
            
            // Trigger change event to set correct initial state
            document.getElementById('select_keputusan').dispatchEvent(new Event('change'));
        }

        document.getElementById('select_keputusan').addEventListener('change', function() {
            var revCont = document.getElementById('revisi_tabs_container');
            if (this.value === 'revisi') {
                revCont.style.display = 'block';
            } else {
                revCont.style.display = 'none';
            }
        });

        document.querySelector('#modal-approve form').addEventListener('submit', function(e) {
            var kep = document.getElementById('select_keputusan').value;
            if (kep === 'revisi') {
                var checked = document.querySelectorAll('input[name="revisi_tabs[]"]:checked');
                if (checked.length === 0) {
                    e.preventDefault();
                    alert('Silakan pilih minimal 1 tab yang harus diperbaiki oleh analis!');
                }
            }
        });
    </script>
</body>
</html>
