<?php
if (isset($_SERVER['SCRIPT_FILENAME']) && @realpath((string) $_SERVER['SCRIPT_FILENAME']) === @realpath(__FILE__)) {
    http_response_code(403);
    exit;
}

require_once __DIR__ . '/../helpers/PengajuanDocumentService.php';

$docPengajuanId = (int) ($data['id_pengajuan'] ?? 0);
$docUserRole = (string) ($_SESSION['role'] ?? '');
$docCanEdit = !empty($can_edit);
$docIsAtasan = in_array($docUserRole, ['kasubag_analis', 'kabag_kredit', 'kadiv_bisnis', 'direktur_utama', 'kepatuhan', 'Superadmin'], true);

$docBundleV2 = PengajuanDocumentService::getPengajuanDocuments($pdo, $docPengajuanId);
$docCategories = PengajuanDocumentService::getCategoriesGrouped($pdo);
$docAuditTrail = PengajuanDocumentService::getAuditTrail($pdo, $docPengajuanId, 40);

$needRevisionDocs = [];
foreach ($docBundleV2['by_folder'] as $ft => $items) {
    foreach ($items as $it) {
        if (($it['revision_status'] ?? '') === 'NEED_REVISION') {
            $needRevisionDocs[] = $it;
        }
    }
}
?>
<style>
.dm-panel { border: 1px solid #cbd5e1; border-radius: 12px; background: #fff; padding: 1.25rem; margin-top: 1.5rem; box-shadow: 0 2px 8px rgba(15,23,42,.04); width: 100%; max-width: 100%; min-width: 0; overflow-x: auto; box-sizing: border-box; }
.dm-header { display:flex; flex-direction:column; align-items:stretch; gap:0.75rem; border-bottom:1px solid #e2e8f0; padding-bottom:0.85rem; margin-bottom:1rem; min-width: 0; }
.dm-header-text { min-width: 0; max-width: 100%; }
.dm-header-text h3 { margin:0; font-size:1.05rem; color:#0f172a; overflow-wrap:anywhere; word-break:break-word; line-height:1.35; }
.dm-header-text small { display:block; margin-top:0.25rem; overflow-wrap:anywhere; word-break:break-word; }
.dm-header-actions { display:flex; flex-wrap:wrap; gap:0.4rem; justify-content:flex-start; max-width:100%; }
.dm-id-badge { display:inline-block; margin-left:0.35rem; padding:0.1rem 0.5rem; border-radius:999px; background:#e2e8f0; color:#0f172a; font-size:0.78rem; font-weight:700; vertical-align:middle; white-space:nowrap; }
@media (min-width: 1100px) {
  .dm-header { flex-direction:row; justify-content:space-between; align-items:flex-start; }
  .dm-header-text { flex: 1 1 auto; }
  .dm-header-actions { flex: 0 1 auto; justify-content:flex-end; }
}
.dm-tabs { display:flex; flex-wrap:wrap; gap:0.4rem; margin-bottom:1rem; }
.dm-tab { padding:0.45rem 0.85rem; border-radius:8px; border:1px solid #cbd5e1; background:#f8fafc; color:#334155; font-size:0.8rem; font-weight:600; cursor:pointer; display:inline-flex; align-items:center; gap:0.4rem; }
.dm-tab.active { background:#0f172a; color:#fff; border-color:#0f172a; }
.dm-tab .dm-cnt { background:rgba(148,163,184,.25); padding:0.1rem 0.4rem; border-radius:999px; font-size:0.72rem; }
.dm-tab.active .dm-cnt { background:rgba(255,255,255,.22); }
.dm-upload-box { background:#f8fafc; border:1px dashed #94a3b8; border-radius:10px; padding:1.1rem 1.25rem; margin-bottom:1.1rem; }
.dm-upload-box label { font-size:0.78rem; font-weight:600; color:#334155; display:block; margin-bottom:0.3rem; }
.dm-upload-box select, .dm-upload-box input[type="text"], .dm-upload-box input[type="file"] { width:100%; padding:0.45rem 0.65rem; border:1px solid #cbd5e1; border-radius:7px; background:#fff; font-size:0.84rem; box-sizing:border-box; }
.dm-upload-2col { display:grid; grid-template-columns:1fr 1fr; gap:0.75rem; margin-bottom:0.75rem; }
@media (max-width: 768px) { .dm-upload-2col { grid-template-columns:1fr; } }
.dm-grid { display:grid; grid-template-columns:repeat(auto-fill, minmax(235px, 1fr)); gap:0.9rem; }
.dm-card { border:1px solid #e2e8f0; border-radius:10px; overflow:hidden; background:#fff; display:flex; flex-direction:column; transition:box-shadow .15s; }
.dm-card:hover { box-shadow:0 4px 12px rgba(15,23,42,.08); }
.dm-card.dm-rev { border:2px solid #dc2626; background:#fef2f2; }
.dm-card.dm-fixed { border:2px solid #16a34a; }
.dm-thumb-wrap { position:relative; height:155px; background:#f1f5f9; display:flex; align-items:center; justify-content:center; overflow:hidden; cursor:pointer; }
.dm-thumb-wrap img { width:100%; height:100%; object-fit:cover; }
.dm-badge-ver { position:absolute; top:6px; left:6px; background:rgba(15,23,42,.82); color:#fff; font-size:0.68rem; font-weight:700; padding:0.15rem 0.45rem; border-radius:6px; }
.dm-badge-rev { position:absolute; top:6px; right:6px; background:#dc2626; color:#fff; font-size:0.68rem; font-weight:700; padding:0.15rem 0.45rem; border-radius:6px; }
.dm-badge-fixed { position:absolute; top:6px; right:6px; background:#16a34a; color:#fff; font-size:0.68rem; font-weight:700; padding:0.15rem 0.45rem; border-radius:6px; }
.dm-body { padding:0.75rem; font-size:0.8rem; flex:1; display:flex; flex-direction:column; gap:0.35rem; }
.dm-title { font-weight:700; color:#0f172a; word-break:break-word; font-size:0.82rem; }
.dm-meta { color:#64748b; font-size:0.72rem; }
.dm-actions { display:flex; flex-wrap:wrap; gap:0.3rem; margin-top:auto; padding-top:0.45rem; border-top:1px solid #f1f5f9; }
.dm-btn { border:none; border-radius:5px; padding:0.28rem 0.5rem; font-size:0.72rem; font-weight:600; cursor:pointer; text-decoration:none; display:inline-flex; align-items:center; gap:0.2rem; }
.dm-btn-dark { background:#1e293b; color:#fff; }
.dm-btn-blue { background:#2563eb; color:#fff; }
.dm-btn-green { background:#059669; color:#fff; }
.dm-btn-amber { background:#d97706; color:#fff; }
.dm-btn-red { background:#dc2626; color:#fff; }
.dm-btn-light { background:#e2e8f0; color:#1e293b; }
.dm-modal { display:none; position:fixed; inset:0; background:rgba(15,23,42,.82); z-index:10050; align-items:center; justify-content:center; padding:1rem; }
.dm-modal-box { background:#fff; border-radius:12px; max-width:960px; width:100%; max-height:92vh; overflow:auto; padding:1.25rem; position:relative; }
.dm-zoom-stage { position:relative; width:100%; height:68vh; background:#0f172a; border-radius:8px; overflow:hidden; display:flex; align-items:center; justify-content:center; cursor:grab; user-select:none; }
.dm-zoom-stage img { max-width:95%; max-height:95%; transition:transform .12s ease-out; transform-origin:center center; }
.dm-compare-grid { display:grid; grid-template-columns:1fr 1fr; gap:1rem; }
@media (max-width: 768px) { .dm-compare-grid { grid-template-columns:1fr; } }
.dm-excel-table { width:100%; border-collapse:collapse; font-size:0.76rem; }
.dm-excel-table td, .dm-excel-table th { border:1px solid #cbd5e1; padding:0.3rem 0.45rem; white-space:nowrap; }
.dm-excel-table tr:nth-child(even) { background:#f8fafc; }
</style>

<div class="dm-panel" id="dokumen-pengajuan-v2">
    <div class="dm-header">
        <div class="dm-header-text">
            <h3>Folder Foto &amp; Dokumen Pengajuan <span class="dm-id-badge">ID #<?= $docPengajuanId ?></span></h3>
            <small style="color:#64748b;">Penyimpanan non-public terpisah dari MASTER Excel • Versioning aktif • Checksum SHA-256 • Audit Trail</small>
        </div>
        <div class="dm-header-actions">
            <?php if ($docCanEdit): ?>
                <button type="button" class="dm-btn dm-btn-green" onclick="dmToggleUploadPanel('category')">+ Upload per Kategori</button>
                <button type="button" class="dm-btn dm-btn-blue" onclick="dmToggleUploadPanel('folder')">📂 Upload 1 Folder</button>
                <button type="button" class="dm-btn dm-btn-dark" onclick="dmToggleUploadPanel('zip')">🗜 Upload ZIP</button>
            <?php endif; ?>
            <?php if ($docCanEdit || $docIsAtasan): ?>
                <button type="button" class="dm-btn dm-btn-light" onclick="dmOpenAddCategoryModal()">+ Kategori Baru</button>
                <button type="button" class="dm-btn dm-btn-light" onclick="dmToggleAuditPanel()">📜 Audit Trail (<?= count($docAuditTrail) ?>)</button>
            <?php endif; ?>
        </div>
    </div>

    <?php if (!empty($needRevisionDocs)): ?>
        <div class="alert alert-danger" style="margin-bottom:1rem; border-left:4px solid #dc2626;">
            <div>
                <strong>⚠️ Terdapat <?= count($needRevisionDocs) ?> Foto/Dokumen yang Ditandai Revisi oleh Atasan:</strong>
                <ul style="margin:0.35rem 0 0 1.2rem; padding:0; font-size:0.84rem;">
                    <?php foreach ($needRevisionDocs as $rd): ?>
                        <li>
                            <strong>[<?= htmlspecialchars($rd['folder_type']) ?> / <?= htmlspecialchars($rd['category_name']) ?>]</strong>
                            <?= htmlspecialchars($rd['original_filename']) ?> —
                            <em><?= htmlspecialchars($rd['revision_note'] ?? 'Perlu diperbaiki') ?></em>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </div>
    <?php endif; ?>

    <!-- Upload Panels -->
    <?php if ($docCanEdit || $docIsAtasan): ?>
    <div id="dmUploadCategoryPanel" class="dm-upload-box" style="display:none;">
        <h4 style="margin:0 0 0.65rem 0; font-size:0.92rem;">Upload Dokumen / Foto Berdasarkan Kategori</h4>
        <form id="dmFormUploadCategory" onsubmit="return dmSubmitCategoryUpload(event)">
            <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(190px, 1fr)); gap:0.65rem; margin-bottom:0.65rem;">
                <div>
                    <label style="font-size:0.78rem; font-weight:600; display:block;">Folder Tujuan</label>
                    <select id="dmUpFolder" name="folder_type" class="form-control" onchange="dmSyncCategoryDropdown('dmUpFolder', 'dmUpCategory')" style="width:100%; padding:0.4rem;">
                        <?php foreach (PengajuanDocumentService::FOLDERS as $fKey => $fLabel): ?>
                            <?php if (!$docCanEdit && $fKey !== 'HASIL_PENGESAHAN') continue; ?>
                            <option value="<?= htmlspecialchars($fKey) ?>"><?= htmlspecialchars($fKey) ?> (<?= htmlspecialchars($fLabel) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label style="font-size:0.78rem; font-weight:600; display:block;">Kategori Dokumen</label>
                    <select id="dmUpCategory" name="category_name" class="form-control" style="width:100%; padding:0.4rem;"></select>
                </div>
                <div>
                    <label style="font-size:0.78rem; font-weight:600; display:block;">Hubungkan Bagian Analisis (Opsional)</label>
                    <select name="linked_section" class="form-control" style="width:100%; padding:0.4rem;">
                        <option value="">-- Tidak dihubungkan --</option>
                        <?php foreach (PengajuanDocumentService::CREDIT_SECTIONS as $sKey => $sLabel): ?>
                            <option value="<?= htmlspecialchars($sKey) ?>"><?= htmlspecialchars($sLabel) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <div class="dm-upload-2col">
                <div>
                    <label style="font-size:0.78rem; font-weight:600; display:block;">Pilih File (Multi-file, Maks 15MB/file)</label>
                    <input type="file" id="dmUpFiles" name="files[]" multiple accept=".jpg,.jpeg,.png,.gif,.webp,.bmp,.pdf,.doc,.docx,.xls,.xlsx" style="width:100%;">
                </div>
                <div>
                    <label style="font-size:0.78rem; font-weight:600; display:block;">Keterangan Foto / Dokumen</label>
                    <input type="text" name="keterangan" placeholder="Contoh: Tampak depan kendaraan, BPKB halaman 1" style="width:100%; padding:0.4rem; border:1px solid #cbd5e1; border-radius:6px;">
                </div>
            </div>
            <button type="submit" class="dm-btn dm-btn-green" style="padding:0.45rem 0.9rem; font-size:0.82rem;">✔ Mulai Upload</button>
            <button type="button" class="dm-btn dm-btn-light" onclick="dmToggleUploadPanel('none')" style="padding:0.45rem 0.9rem; font-size:0.82rem;">Tutup</button>
        </form>
    </div>

    <div id="dmUploadFolderPanel" class="dm-upload-box" style="display:none;">
        <h4 style="margin:0 0 0.45rem 0; font-size:0.92rem;">📂 Upload Satu Folder Sekaligus (Pemilihan Direktori)</h4>
        <p style="margin:0 0 0.65rem 0; font-size:0.78rem; color:#475569;">
            Struktur subfolder (misal <code>IDENTITAS_NASABAH/KTP/</code>, <code>AGUNAN/BPKB/</code>, <code>SURVEY/Foto rumah/</code>) dan nama file asli akan dipertahankan otomatis.
        </p>
        <form id="dmFormUploadFolder" onsubmit="return dmSubmitFolderUpload(event)">
            <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(210px, 1fr)); gap:0.65rem; margin-bottom:0.65rem;">
                <div>
                    <label style="font-size:0.78rem; font-weight:600; display:block;">Pilih Direktori / Folder</label>
                    <input type="file" id="dmFolderInput" webkitdirectory directory multiple style="width:100%;">
                </div>
                <div>
                    <label style="font-size:0.78rem; font-weight:600; display:block;">Folder Fallback (jika nama subfolder tidak cocok)</label>
                    <select id="dmFolderFallback" name="folder_type" onchange="dmSyncCategoryDropdown('dmFolderFallback', 'dmFolderCatFallback')" style="width:100%; padding:0.4rem;">
                        <?php foreach (PengajuanDocumentService::FOLDERS as $fKey => $fLabel): ?>
                            <option value="<?= htmlspecialchars($fKey) ?>" <?= $fKey === 'DOKUMEN_PENDUKUNG' ? 'selected' : '' ?>><?= htmlspecialchars($fKey) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label style="font-size:0.78rem; font-weight:600; display:block;">Kategori Fallback</label>
                    <select id="dmFolderCatFallback" name="category_name" style="width:100%; padding:0.4rem;"></select>
                </div>
            </div>
            <button type="submit" class="dm-btn dm-btn-blue" style="padding:0.45rem 0.9rem; font-size:0.82rem;">✔ Upload Seluruh Folder</button>
            <button type="button" class="dm-btn dm-btn-light" onclick="dmToggleUploadPanel('none')" style="padding:0.45rem 0.9rem; font-size:0.82rem;">Tutup</button>
        </form>
    </div>

    <div id="dmUploadZipPanel" class="dm-upload-box" style="display:none;">
        <h4 style="margin:0 0 0.45rem 0; font-size:0.92rem;">🗜 Upload Arsip ZIP (Ekstrak Aman Anti ZIP-Slip)</h4>
        <p style="margin:0 0 0.65rem 0; font-size:0.78rem; color:#475569;">
            Sistem mengekstrak folder di dalam ZIP secara aman, menolak path traversal (ZIP Slip), symlink, dan file berbahaya.
        </p>
        <form id="dmFormUploadZip" onsubmit="return dmSubmitZipUpload(event)">
            <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(210px, 1fr)); gap:0.65rem; margin-bottom:0.65rem;">
                <div>
                    <label style="font-size:0.78rem; font-weight:600; display:block;">Pilih File .ZIP (Maks 100 MB)</label>
                    <input type="file" id="dmZipInput" name="zip_file" accept=".zip" style="width:100%;">
                </div>
                <div>
                    <label style="font-size:0.78rem; font-weight:600; display:block;">Folder Fallback</label>
                    <select id="dmZipFallback" name="folder_type" onchange="dmSyncCategoryDropdown('dmZipFallback', 'dmZipCatFallback')" style="width:100%; padding:0.4rem;">
                        <?php foreach (PengajuanDocumentService::FOLDERS as $fKey => $fLabel): ?>
                            <option value="<?= htmlspecialchars($fKey) ?>" <?= $fKey === 'DOKUMEN_PENDUKUNG' ? 'selected' : '' ?>><?= htmlspecialchars($fKey) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label style="font-size:0.78rem; font-weight:600; display:block;">Kategori Fallback</label>
                    <select id="dmZipCatFallback" name="category_name" style="width:100%; padding:0.4rem;"></select>
                </div>
            </div>
            <button type="submit" class="dm-btn dm-btn-dark" style="padding:0.45rem 0.9rem; font-size:0.82rem;">✔ Ekstrak &amp; Simpan</button>
            <button type="button" class="dm-btn dm-btn-light" onclick="dmToggleUploadPanel('none')" style="padding:0.45rem 0.9rem; font-size:0.82rem;">Tutup</button>
        </form>
    </div>
    <?php endif; ?>

    <div id="dmStatusMsg" style="display:none; padding:0.65rem 0.9rem; border-radius:8px; margin-bottom:0.85rem; font-size:0.84rem;"></div>

    <!-- Filter & Folder Tabs -->
    <div style="display:flex; flex-wrap:wrap; justify-content:space-between; align-items:center; gap:0.5rem; margin-bottom:0.6rem;">
        <div class="dm-tabs" style="margin-bottom:0;">
            <button type="button" class="dm-tab active" data-folder="ALL" onclick="dmSwitchFolder('ALL', this)">
                Semua Folder <span class="dm-cnt"><?= (int) $docBundleV2['total_latest'] ?></span>
            </button>
            <?php foreach (PengajuanDocumentService::FOLDERS as $fKey => $fLabel):
                $cnt = count($docBundleV2['by_folder'][$fKey] ?? []);
            ?>
                <button type="button" class="dm-tab" data-folder="<?= htmlspecialchars($fKey) ?>" onclick="dmSwitchFolder('<?= htmlspecialchars($fKey) ?>', this)">
                    <?= htmlspecialchars($fKey) ?> <span class="dm-cnt"><?= $cnt ?></span>
                </button>
            <?php endforeach; ?>
        </div>
        <select id="dmFilterSection" onchange="dmApplyFilters()" style="padding:0.38rem 0.6rem; border:1px solid #cbd5e1; border-radius:6px; font-size:0.78rem;">
            <option value="">Filter: Semua Bagian Analisis</option>
            <?php foreach (PengajuanDocumentService::CREDIT_SECTIONS as $sKey => $sLabel): ?>
                <option value="<?= htmlspecialchars($sKey) ?>"><?= htmlspecialchars($sLabel) ?></option>
            <?php endforeach; ?>
        </select>
    </div>

    <!-- Document Grid -->
    <div id="dmGrid" class="dm-grid">
        <?php if ($docBundleV2['total_latest'] === 0): ?>
            <div style="grid-column:1 / -1; padding:1.5rem; text-align:center; background:#f8fafc; border-radius:8px; color:#64748b; font-size:0.85rem;">
                Belum ada file di repositori folder pengajuan ini. Gunakan tombol upload di atas untuk mengunggah folder, kategori, atau arsip ZIP.
            </div>
        <?php else: ?>
            <?php foreach ($docBundleV2['by_folder'] as $fKey => $items): ?>
                <?php foreach ($items as $doc):
                    $docId = (int) $doc['id_dokumen'];
                    $groupId = (string) $doc['document_group_id'];
                    $verNum = (int) $doc['version_number'];
                    $isImg = PengajuanDocumentService::isImageExt((string) $doc['file_ext']);
                    $isExcel = in_array(strtolower((string) $doc['file_ext']), ['xls', 'xlsx'], true);
                    $serveUrl = BASE_URL . '/api/dokumen_serve.php?id=' . $docId;
                    $versions = $docBundleV2['versions_by_group'][$groupId] ?? [];
                    $verCount = count($versions);
                    $revStatus = (string) ($doc['revision_status'] ?? 'NONE');
                    $cardClass = $revStatus === 'NEED_REVISION' ? 'dm-rev' : ($revStatus === 'FIXED' ? 'dm-fixed' : '');
                    $secKey = (string) ($doc['linked_section'] ?? '');
                    $secLabel = $secKey !== '' ? (PengajuanDocumentService::CREDIT_SECTIONS[$secKey] ?? $secKey) : '';
                ?>
                <div class="dm-card <?= $cardClass ?>" data-folder="<?= htmlspecialchars($fKey) ?>" data-section="<?= htmlspecialchars($secKey) ?>">
                    <div class="dm-thumb-wrap" onclick="<?= $isImg ? "dmOpenZoomLightbox(" . $docId . ", " . htmlspecialchars(json_encode($doc['original_filename']), ENT_QUOTES, 'UTF-8') . ")" : ($isExcel && $fKey === 'MASTER' ? "dmPreviewMasterExcel(" . $docId . ")" : "window.open('" . htmlspecialchars($serveUrl) . "', '_blank')") ?>">
                        <?php if ($isImg): ?>
                            <img src="<?= htmlspecialchars($serveUrl) ?>" alt="<?= htmlspecialchars($doc['original_filename']) ?>" loading="lazy">
                        <?php else: ?>
                            <div style="text-align:center; padding:0.75rem;">
                                <div style="font-size:2rem;"><?= $isExcel ? '📊' : '📄' ?></div>
                                <span style="font-size:0.75rem; font-weight:700; text-transform:uppercase; color:#1e293b;"><?= htmlspecialchars($doc['file_ext']) ?></span>
                            </div>
                        <?php endif; ?>
                        <span class="dm-badge-ver">v<?= $verNum ?><?= $verCount > 1 ? " ($verCount arsip)" : '' ?></span>
                        <?php if ($revStatus === 'NEED_REVISION'): ?>
                            <span class="dm-badge-rev">PERLU REVISI</span>
                        <?php elseif ($revStatus === 'FIXED'): ?>
                            <span class="dm-badge-fixed">SUDAH REVISI</span>
                        <?php endif; ?>
                    </div>
                    <div class="dm-body">
                        <div style="display:flex; justify-content:space-between; gap:0.25rem; font-size:0.7rem; font-weight:700; color:#0369a1;">
                            <span><?= htmlspecialchars($fKey) ?></span>
                            <span><?= htmlspecialchars($doc['category_name']) ?></span>
                        </div>
                        <div class="dm-title" title="<?= htmlspecialchars($doc['original_filename']) ?>"><?= htmlspecialchars($doc['original_filename']) ?></div>
                        <?php if (!empty($doc['keterangan'])): ?>
                            <div style="font-size:0.75rem; color:#334155; background:#f8fafc; padding:0.25rem 0.4rem; border-radius:4px;">💬 <?= htmlspecialchars($doc['keterangan']) ?></div>
                        <?php endif; ?>
                        <?php if ($secLabel !== ''): ?>
                            <div style="font-size:0.71rem; color:#4338ca; font-weight:600;">🔗 Terhubung: <?= htmlspecialchars($secLabel) ?></div>
                        <?php endif; ?>
                        <?php if ($revStatus === 'NEED_REVISION' && !empty($doc['revision_note'])): ?>
                            <div style="font-size:0.73rem; color:#991b1b; background:#fee2e2; padding:0.3rem 0.45rem; border-radius:4px;">
                                <strong>Revisi:</strong> <?= htmlspecialchars($doc['revision_note']) ?>
                            </div>
                        <?php endif; ?>
                        <div class="dm-meta">
                            <?= number_format(((int) $doc['file_size']) / 1024, 1) ?> KB • <?= date('d/m/y H:i', strtotime($doc['created_at'])) ?>
                            <br>SHA256: <code title="<?= htmlspecialchars($doc['checksum_sha256']) ?>"><?= htmlspecialchars(substr((string) $doc['checksum_sha256'], 0, 10)) ?>…</code>
                        </div>

                        <div class="dm-actions">
                            <?php if ($isImg): ?>
                                <button type="button" class="dm-btn dm-btn-blue" onclick="dmOpenZoomLightbox(<?= $docId ?>, <?= htmlspecialchars(json_encode($doc['original_filename']), ENT_QUOTES, 'UTF-8') ?>)">🔍 Zoom</button>
                                <button type="button" class="dm-btn dm-btn-dark" onclick="dmRunOcr(<?= $docId ?>, <?= htmlspecialchars(json_encode($serveUrl), ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars(json_encode($doc['ocr_text'] ?? ''), ENT_QUOTES, 'UTF-8') ?>)">📝 OCR</button>
                            <?php elseif ($isExcel && $fKey === 'MASTER'): ?>
                                <button type="button" class="dm-btn dm-btn-green" onclick="dmPreviewMasterExcel(<?= $docId ?>)">📊 Preview Excel</button>
                            <?php endif; ?>
                            <a href="<?= htmlspecialchars($serveUrl) ?>&download=1" class="dm-btn dm-btn-light">⬇ Unduh</a>
                            <?php if ($verCount > 1): ?>
                                <button type="button" class="dm-btn dm-btn-amber" onclick="dmOpenCompareModal(<?= htmlspecialchars(json_encode($groupId), ENT_QUOTES, 'UTF-8') ?>)">⇄ Bandingkan (<?= $verCount ?>)</button>
                            <?php endif; ?>
                            <?php if ($docCanEdit): ?>
                                <button type="button" class="dm-btn dm-btn-green" onclick="dmOpenReplaceModal(<?= htmlspecialchars(json_encode($groupId), ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars(json_encode($doc['original_filename']), ENT_QUOTES, 'UTF-8') ?>)">↻ Ganti Versi</button>
                                <button type="button" class="dm-btn dm-btn-red" onclick="dmDeleteDoc(<?= $docId ?>, <?= htmlspecialchars(json_encode($doc['original_filename']), ENT_QUOTES, 'UTF-8') ?>)">🗑</button>
                            <?php endif; ?>
                            <?php if ($docCanEdit || $docIsAtasan): ?>
                                <button type="button" class="dm-btn dm-btn-light" onclick="dmEditCaptionAndSection(<?= $docId ?>, <?= htmlspecialchars(json_encode($doc['keterangan'] ?? ''), ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars(json_encode($secKey), ENT_QUOTES, 'UTF-8') ?>)">✏ Info</button>
                            <?php endif; ?>
                            <?php if ($docIsAtasan): ?>
                                <button type="button" class="dm-btn dm-btn-red" onclick="dmMarkRevision(<?= $docId ?>, <?= htmlspecialchars(json_encode($doc['original_filename']), ENT_QUOTES, 'UTF-8') ?>)">🚩 Revisi</button>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>

    <!-- Audit Trail Collapsible -->
    <div id="dmAuditPanel" style="display:none; margin-top:1rem; border-top:1px solid #e2e8f0; padding-top:0.9rem;">
        <h4 style="margin:0 0 0.5rem 0; font-size:0.9rem;">📜 Audit Trail Dokumen &amp; Foto</h4>
        <?php if (empty($docAuditTrail)): ?>
            <p style="font-size:0.8rem; color:#64748b; margin:0;">Belum ada catatan aktivitas dokumen.</p>
        <?php else: ?>
            <div style="max-height:240px; overflow:auto; border:1px solid #e2e8f0; border-radius:8px;">
                <table style="width:100%; border-collapse:collapse; font-size:0.76rem;">
                    <thead style="background:#f8fafc; position:sticky; top:0;">
                        <tr>
                            <th style="padding:0.4rem; text-align:left; border-bottom:1px solid #e2e8f0;">Waktu</th>
                            <th style="padding:0.4rem; text-align:left; border-bottom:1px solid #e2e8f0;">Aktor</th>
                            <th style="padding:0.4rem; text-align:left; border-bottom:1px solid #e2e8f0;">Aksi</th>
                            <th style="padding:0.4rem; text-align:left; border-bottom:1px solid #e2e8f0;">Detail</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($docAuditTrail as $au): ?>
                            <tr>
                                <td style="padding:0.35rem 0.4rem; border-bottom:1px solid #f1f5f9; white-space:nowrap;"><?= date('d/m/Y H:i', strtotime($au['created_at'])) ?></td>
                                <td style="padding:0.35rem 0.4rem; border-bottom:1px solid #f1f5f9;"><?= htmlspecialchars($au['actor_name'] ?? '-') ?> <small class="text-muted">(<?= htmlspecialchars($au['actor_role'] ?? '') ?>)</small></td>
                                <td style="padding:0.35rem 0.4rem; border-bottom:1px solid #f1f5f9;"><code><?= htmlspecialchars($au['action_type']) ?></code></td>
                                <td style="padding:0.35rem 0.4rem; border-bottom:1px solid #f1f5f9;"><?= htmlspecialchars($au['detail'] ?? '') ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<!-- Modal Zoom Lightbox (Non-destructive) -->
<div id="dmZoomModal" class="dm-modal">
    <div class="dm-modal-box" style="max-width:1020px; background:#0f172a; color:#fff;">
        <div style="display:flex; flex-wrap:wrap; justify-content:space-between; align-items:center; gap:0.5rem; margin-bottom:0.65rem;">
            <strong id="dmZoomTitle" style="font-size:0.95rem;">Preview Foto</strong>
            <div style="display:flex; gap:0.35rem; flex-wrap:wrap;">
                <button type="button" class="dm-btn dm-btn-blue" onclick="dmZoomAdjust(0.25)">➕ Zoom In</button>
                <button type="button" class="dm-btn dm-btn-blue" onclick="dmZoomAdjust(-0.25)">➖ Zoom Out</button>
                <button type="button" class="dm-btn dm-btn-light" onclick="dmRotateAdjust(-90)">↺ Putar Kiri</button>
                <button type="button" class="dm-btn dm-btn-light" onclick="dmRotateAdjust(90)">↻ Putar Kanan</button>
                <button type="button" class="dm-btn dm-btn-amber" onclick="dmZoomReset()">⟲ Reset</button>
                <button type="button" class="dm-btn dm-btn-red" onclick="dmCloseModal('dmZoomModal')">✕ Tutup</button>
            </div>
        </div>
        <div class="dm-zoom-stage" id="dmZoomStage">
            <img id="dmZoomImg" src="" alt="Preview">
        </div>
        <small style="display:block; margin-top:0.45rem; color:#94a3b8;">Mode tampilan non-destruktif: foto asli di server tidak diubah. Gunakan scroll mouse atau tombol untuk zoom.</small>
    </div>
</div>

<!-- Modal Bandingkan Versi -->
<div id="dmCompareModal" class="dm-modal">
    <div class="dm-modal-box">
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:0.75rem;">
            <h4 style="margin:0;">⇄ Perbandingan Foto / Dokumen Antarversi</h4>
            <button type="button" class="dm-btn dm-btn-red" onclick="dmCloseModal('dmCompareModal')">✕</button>
        </div>
        <div id="dmCompareContent">Memuat versi...</div>
    </div>
</div>

<!-- Modal OCR -->
<div id="dmOcrModal" class="dm-modal">
    <div class="dm-modal-box" style="max-width:720px;">
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:0.75rem;">
            <h4 style="margin:0;">📝 Ekstraksi Teks Dokumen (OCR)</h4>
            <button type="button" class="dm-btn dm-btn-red" onclick="dmCloseModal('dmOcrModal')">✕</button>
        </div>
        <div id="dmOcrStatus" style="font-size:0.82rem; color:#0369a1; margin-bottom:0.5rem;"></div>
        <textarea id="dmOcrTextarea" rows="10" style="width:100%; padding:0.6rem; border:1px solid #cbd5e1; border-radius:8px; font-family:monospace; font-size:0.82rem;"></textarea>
        <div style="margin-top:0.65rem; display:flex; gap:0.5rem;">
            <button type="button" class="dm-btn dm-btn-dark" id="dmBtnRunOcrNow">▶ Jalankan OCR Ulang</button>
            <button type="button" class="dm-btn dm-btn-green" id="dmBtnSaveOcr">💾 Simpan Teks OCR ke Database</button>
        </div>
    </div>
</div>

<!-- Modal Preview MASTER Excel -->
<div id="dmExcelModal" class="dm-modal">
    <div class="dm-modal-box" style="max-width:1100px;">
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:0.75rem;">
            <h4 style="margin:0;" id="dmExcelTitle">📊 Preview MASTER Excel</h4>
            <button type="button" class="dm-btn dm-btn-red" onclick="dmCloseModal('dmExcelModal')">✕</button>
        </div>
        <div id="dmExcelContent" style="max-height:72vh; overflow:auto;">Memuat MASTER Excel...</div>
    </div>
</div>

<script>
(function() {
    const API_BASE = <?= json_encode(BASE_URL . '/api', JSON_UNESCAPED_SLASHES) ?>;
    const PENGAJUAN_ID = <?= $docPengajuanId ?>;
    const CSRF = window.__CSRF_TOKEN__ || '';
    const CATEGORIES_BY_FOLDER = <?= json_encode($docCategories, JSON_UNESCAPED_UNICODE) ?>;

    window.dmSyncCategoryDropdown = function(folderSelId, catSelId) {
        const fSel = document.getElementById(folderSelId);
        const cSel = document.getElementById(catSelId);
        if (!fSel || !cSel) return;
        const cats = CATEGORIES_BY_FOLDER[fSel.value] || [];
        cSel.innerHTML = '';
        cats.forEach(c => {
            const opt = document.createElement('option');
            opt.value = c.category_name;
            opt.textContent = c.category_name;
            cSel.appendChild(opt);
        });
    };

    dmSyncCategoryDropdown('dmUpFolder', 'dmUpCategory');
    dmSyncCategoryDropdown('dmFolderFallback', 'dmFolderCatFallback');
    dmSyncCategoryDropdown('dmZipFallback', 'dmZipCatFallback');

    function showStatus(msg, ok, details) {
        const el = document.getElementById('dmStatusMsg');
        if (!el) return;
        el.style.display = 'block';
        el.style.background = ok ? '#dcfce7' : '#fee2e2';
        el.style.color = ok ? '#166534' : '#991b1b';
        el.innerHTML = '';
        const titleDiv = document.createElement('div');
        titleDiv.style.fontWeight = '700';
        titleDiv.textContent = msg;
        el.appendChild(titleDiv);
        if (Array.isArray(details) && details.length > 0) {
            const ul = document.createElement('ul');
            ul.style.margin = '0.4rem 0 0 1.2rem';
            ul.style.padding = '0';
            ul.style.fontSize = '0.78rem';
            details.forEach(item => {
                const li = document.createElement('li');
                li.textContent = item;
                ul.appendChild(li);
            });
            el.appendChild(ul);
        }
    }

    window.dmToggleUploadPanel = function(mode) {
        ['dmUploadCategoryPanel', 'dmUploadFolderPanel', 'dmUploadZipPanel'].forEach(id => {
            const el = document.getElementById(id);
            if (el) el.style.display = 'none';
        });
        if (mode === 'category') document.getElementById('dmUploadCategoryPanel').style.display = 'block';
        if (mode === 'folder') document.getElementById('dmUploadFolderPanel').style.display = 'block';
        if (mode === 'zip') document.getElementById('dmUploadZipPanel').style.display = 'block';
    };

    window.dmToggleAuditPanel = function() {
        const p = document.getElementById('dmAuditPanel');
        if (p) p.style.display = p.style.display === 'none' ? 'block' : 'none';
    };

    let currentFolderFilter = 'ALL';
    window.dmSwitchFolder = function(folder, btn) {
        currentFolderFilter = folder;
        document.querySelectorAll('.dm-tab').forEach(t => t.classList.remove('active'));
        if (btn) btn.classList.add('active');
        dmApplyFilters();
    };

    window.dmApplyFilters = function() {
        const sec = document.getElementById('dmFilterSection')?.value || '';
        document.querySelectorAll('#dmGrid .dm-card').forEach(card => {
            const fMatch = (currentFolderFilter === 'ALL' || card.dataset.folder === currentFolderFilter);
            const sMatch = (!sec || card.dataset.section === sec);
            card.style.display = (fMatch && sMatch) ? 'flex' : 'none';
        });
    };

    window.dmSubmitCategoryUpload = function(e) {
        e.preventDefault();
        const files = document.getElementById('dmUpFiles').files;
        if (!files || files.length === 0) { alert('Pilih minimal 1 file.'); return false; }
        const fd = new FormData(e.target);
        fd.append('csrf_token', CSRF);
        fd.append('id_pengajuan', PENGAJUAN_ID);
        fd.append('mode', 'category');
        showStatus('Mengunggah ' + files.length + ' file...', true);
        fetch(API_BASE + '/dokumen_upload.php', { method: 'POST', body: fd })
            .then(r => r.json())
            .then(d => {
                if (d.success) { location.reload(); }
                else { showStatus(d.message || 'Gagal upload.', false, d.failed || []); }
            }).catch(err => showStatus('Error: ' + err.message, false));
        return false;
    };

    window.dmSubmitFolderUpload = function(e) {
        e.preventDefault();
        const files = document.getElementById('dmFolderInput').files;
        if (!files || files.length === 0) { alert('Pilih folder terlebih dahulu.'); return false; }
        const fd = new FormData();
        fd.append('csrf_token', CSRF);
        fd.append('id_pengajuan', PENGAJUAN_ID);
        fd.append('mode', 'folder');
        fd.append('folder_type', document.getElementById('dmFolderFallback').value);
        fd.append('category_name', document.getElementById('dmFolderCatFallback').value);
        for (let i = 0; i < files.length; i++) {
            fd.append('files[]', files[i]);
            fd.append('relative_paths[]', files[i].webkitRelativePath || files[i].name);
        }
        showStatus('Mengunggah folder (' + files.length + ' file)...', true);
        fetch(API_BASE + '/dokumen_upload.php', { method: 'POST', body: fd })
            .then(r => r.json())
            .then(d => {
                if (d.success) { location.reload(); }
                else { showStatus(d.message || 'Gagal upload folder.', false, d.failed || []); }
            }).catch(err => showStatus('Error: ' + err.message, false));
        return false;
    };

    window.dmSubmitZipUpload = function(e) {
        e.preventDefault();
        const file = document.getElementById('dmZipInput').files[0];
        if (!file) { alert('Pilih file ZIP terlebih dahulu.'); return false; }
        const fd = new FormData(e.target);
        fd.append('csrf_token', CSRF);
        fd.append('id_pengajuan', PENGAJUAN_ID);
        fd.append('mode', 'zip');
        showStatus('Mengekstrak arsip ZIP secara aman...', true);
        fetch(API_BASE + '/dokumen_upload.php', { method: 'POST', body: fd })
            .then(r => r.json())
            .then(d => {
                if (d.success) { alert(d.message); location.reload(); }
                else { showStatus(d.message || 'Gagal ekstrak ZIP.', false, d.skipped || []); }
            }).catch(err => showStatus('Error: ' + err.message, false));
        return false;
    };

    // Zoom & Rotate Viewer (non-destructive)
    let zoomScale = 1, zoomRot = 0;
    window.dmOpenZoomLightbox = function(docId, title) {
        zoomScale = 1; zoomRot = 0;
        const img = document.getElementById('dmZoomImg');
        img.src = API_BASE + '/dokumen_serve.php?id=' + docId;
        img.style.transform = 'scale(1) rotate(0deg)';
        document.getElementById('dmZoomTitle').textContent = title || 'Preview Foto';
        document.getElementById('dmZoomModal').style.display = 'flex';
    };
    window.dmZoomAdjust = function(delta) {
        zoomScale = Math.min(4, Math.max(0.5, zoomScale + delta));
        document.getElementById('dmZoomImg').style.transform = `scale(${zoomScale}) rotate(${zoomRot}deg)`;
    };
    window.dmRotateAdjust = function(deg) {
        zoomRot = (zoomRot + deg) % 360;
        document.getElementById('dmZoomImg').style.transform = `scale(${zoomScale}) rotate(${zoomRot}deg)`;
    };
    window.dmZoomReset = function() {
        zoomScale = 1; zoomRot = 0;
        document.getElementById('dmZoomImg').style.transform = 'scale(1) rotate(0deg)';
    };
    document.getElementById('dmZoomStage')?.addEventListener('wheel', function(e) {
        e.preventDefault();
        dmZoomAdjust(e.deltaY < 0 ? 0.15 : -0.15);
    });

    window.dmCloseModal = function(id) {
        const el = document.getElementById(id);
        if (el) el.style.display = 'none';
    };

    window.dmOpenReplaceModal = function(groupId, origName) {
        const inp = document.createElement('input');
        inp.type = 'file';
        inp.accept = '.jpg,.jpeg,.png,.gif,.webp,.bmp,.pdf,.doc,.docx,.xls,.xlsx';
        inp.onchange = function() {
            const file = inp.files[0];
            if (!file) return;
            const ket = prompt('Keterangan versi baru untuk "' + origName + '" (opsional):', '') ?? '';
            const fd = new FormData();
            fd.append('csrf_token', CSRF);
            fd.append('id_pengajuan', PENGAJUAN_ID);
            fd.append('action', 'replace_version');
            fd.append('document_group_id', groupId);
            fd.append('keterangan', ket);
            fd.append('file', file);
            fetch(API_BASE + '/dokumen_manage.php', { method: 'POST', body: fd })
                .then(r => r.json())
                .then(d => {
                    if (d.success) { alert(d.message); location.reload(); }
                    else { alert(d.message || 'Gagal mengganti versi.'); }
                });
        };
        inp.click();
    };

    window.dmEditCaptionAndSection = function(docId, currentKet, currentSec) {
        const newKet = prompt('Keterangan foto/dokumen:', currentKet || '');
        if (newKet === null) return;
        const secList = <?= json_encode(PengajuanDocumentService::CREDIT_SECTIONS) ?>;
        const secKeys = Object.keys(secList);
        const newSec = prompt('Hubungkan ke bagian analisis kredit (ketik salah satu: ' + secKeys.join(', ') + ' atau kosongkan):', currentSec || '');
        if (newSec === null) return;

        const fd1 = new FormData();
        fd1.append('csrf_token', CSRF); fd1.append('id_pengajuan', PENGAJUAN_ID);
        fd1.append('action', 'update_caption'); fd1.append('id_dokumen', docId); fd1.append('keterangan', newKet);

        fetch(API_BASE + '/dokumen_manage.php', { method: 'POST', body: fd1 })
            .then(r => r.json())
            .then(() => {
                const fd2 = new FormData();
                fd2.append('csrf_token', CSRF); fd2.append('id_pengajuan', PENGAJUAN_ID);
                fd2.append('action', 'link_section'); fd2.append('id_dokumen', docId); fd2.append('linked_section', newSec.trim());
                return fetch(API_BASE + '/dokumen_manage.php', { method: 'POST', body: fd2 }).then(r => r.json());
            })
            .then(d => {
                if (d.success) location.reload();
                else alert(d.message || 'Sebagian pembaruan gagal.');
            });
    };

    window.dmMarkRevision = function(docId, origName) {
        const note = prompt('Catatan revisi untuk "' + origName + '" (wajib):');
        if (!note || !note.trim()) return;
        const fd = new FormData();
        fd.append('csrf_token', CSRF); fd.append('id_pengajuan', PENGAJUAN_ID);
        fd.append('action', 'mark_revision'); fd.append('scope', 'document');
        fd.append('id_dokumen', docId); fd.append('revision_note', note.trim());
        fetch(API_BASE + '/dokumen_manage.php', { method: 'POST', body: fd })
            .then(r => r.json())
            .then(d => {
                if (d.success) { alert(d.message); location.reload(); }
                else { alert(d.message || 'Gagal menandai revisi.'); }
            });
    };

    window.dmDeleteDoc = function(docId, origName) {
        const reason = prompt('Alasan menghapus "' + origName + '" (tercatat di audit log):', 'Salah unggah');
        if (reason === null) return;
        const fd = new FormData();
        fd.append('csrf_token', CSRF); fd.append('id_pengajuan', PENGAJUAN_ID);
        fd.append('action', 'delete_document'); fd.append('id_dokumen', docId); fd.append('reason', reason);
        fetch(API_BASE + '/dokumen_manage.php', { method: 'POST', body: fd })
            .then(r => r.json())
            .then(d => {
                if (d.success) { alert(d.message); location.reload(); }
                else { alert(d.message || 'Gagal menghapus dokumen.'); }
            });
    };

    window.dmOpenAddCategoryModal = function() {
        const folder = prompt('Masukkan Folder Tujuan (MASTER, IDENTITAS_NASABAH, AGUNAN, SURVEY, DOKUMEN_PENDUKUNG, HASIL_PENGESAHAN):', 'DOKUMEN_PENDUKUNG');
        if (!folder) return;
        const cat = prompt('Nama Kategori Baru:');
        if (!cat || !cat.trim()) return;
        const fd = new FormData();
        fd.append('csrf_token', CSRF); fd.append('id_pengajuan', PENGAJUAN_ID);
        fd.append('action', 'add_category'); fd.append('folder_type', folder.trim().toUpperCase()); fd.append('category_name', cat.trim());
        fetch(API_BASE + '/dokumen_manage.php', { method: 'POST', body: fd })
            .then(r => r.json())
            .then(d => {
                if (d.success) { alert(d.message); location.reload(); }
                else { alert(d.message || 'Gagal menambah kategori.'); }
            });
    };

    window.dmOpenCompareModal = function(groupId) {
        document.getElementById('dmCompareModal').style.display = 'flex';
        const box = document.getElementById('dmCompareContent');
        box.innerHTML = 'Memuat riwayat versi...';
        fetch(`${API_BASE}/dokumen_manage.php?action=get_versions&id_pengajuan=${PENGAJUAN_ID}&document_group_id=${encodeURIComponent(groupId)}`)
            .then(r => r.json())
            .then(d => {
                if (!d.success || !d.versions || d.versions.length === 0) {
                    box.innerHTML = '<p>Tidak ada data versi.</p>'; return;
                }
                const latest = d.versions[0];
                const older = d.versions[1] || d.versions[0];
                const renderCol = (v, label) => `
                    <div style="border:1px solid #cbd5e1; border-radius:8px; padding:0.75rem;">
                        <div style="font-weight:700; margin-bottom:0.4rem;">${label} — Versi ${v.version_number}</div>
                        <div style="font-size:0.75rem; color:#475569; margin-bottom:0.5rem;">
                            File: ${v.original_filename}<br>
                            Upload: ${v.created_at} oleh ${v.uploaded_by_name || '-'}<br>
                            SHA256: <code>${(v.checksum_sha256 || '').slice(0,16)}…</code>
                        </div>
                        <img src="${API_BASE}/dokumen_serve.php?id=${v.id_dokumen}" style="width:100%; max-height:360px; object-fit:contain; background:#0f172a; border-radius:6px;">
                    </div>`;
                box.innerHTML = `<div class="dm-compare-grid">${renderCol(older, 'Versi Sebelumnya')}${renderCol(latest, 'Versi Terbaru')}</div>`;
            });
    };

    let activeOcrDocId = 0;
    let activeOcrUrl = '';
    window.dmRunOcr = function(docId, serveUrl, existingText) {
        activeOcrDocId = docId;
        activeOcrUrl = serveUrl;
        document.getElementById('dmOcrTextarea').value = existingText || '';
        document.getElementById('dmOcrStatus').textContent = existingText ? 'Menampilkan hasil OCR tersimpan. Klik "Jalankan OCR Ulang" untuk memindai ulang.' : 'Klik "Jalankan OCR Ulang" untuk mengekstrak teks dari gambar.';
        document.getElementById('dmOcrModal').style.display = 'flex';
    };

    document.getElementById('dmBtnRunOcrNow')?.addEventListener('click', function() {
        const st = document.getElementById('dmOcrStatus');
        const ta = document.getElementById('dmOcrTextarea');
        const execOcr = () => {
            st.textContent = 'Memindai teks pada gambar (Tesseract OCR)...';
            Tesseract.recognize(activeOcrUrl, 'ind+eng', {
                logger: m => { if (m.status) st.textContent = `OCR: ${m.status} (${Math.round((m.progress || 0) * 100)}%)`; }
            }).then(({ data: { text } }) => {
                ta.value = text.trim();
                st.textContent = 'Ekstraksi OCR selesai. Klik Simpan untuk menyimpan ke database.';
            }).catch(err => {
                st.textContent = 'Gagal menjalankan OCR: ' + err.message;
            });
        };
        if (window.Tesseract) { execOcr(); }
        else {
            st.textContent = 'Memuat library OCR...';
            const s = document.createElement('script');
            s.src = 'https://cdn.jsdelivr.net/npm/tesseract.js@5/dist/tesseract.min.js';
            s.onload = execOcr;
            s.onerror = () => { st.textContent = 'Gagal memuat Tesseract.js (periksa koneksi internet).'; };
            document.head.appendChild(s);
        }
    });

    document.getElementById('dmBtnSaveOcr')?.addEventListener('click', function() {
        const fd = new FormData();
        fd.append('csrf_token', CSRF); fd.append('id_pengajuan', PENGAJUAN_ID);
        fd.append('action', 'save_ocr'); fd.append('id_dokumen', activeOcrDocId);
        fd.append('ocr_text', document.getElementById('dmOcrTextarea').value);
        fetch(API_BASE + '/dokumen_manage.php', { method: 'POST', body: fd })
            .then(r => r.json())
            .then(d => {
                document.getElementById('dmOcrStatus').textContent = d.message || 'Tersimpan.';
            });
    });

    window.dmPreviewMasterExcel = function(docId) {
        document.getElementById('dmExcelModal').style.display = 'flex';
        const box = document.getElementById('dmExcelContent');
        box.innerHTML = 'Membaca file MASTER Excel...';
        fetch(`${API_BASE}/dokumen_manage.php?action=preview_master_excel&id_pengajuan=${PENGAJUAN_ID}&id_dokumen=${docId}`)
            .then(r => r.json())
            .then(d => {
                if (!d.success) { box.innerHTML = `<p style="color:#dc2626;">${d.message}</p>`; return; }
                document.getElementById('dmExcelTitle').textContent = '📊 Preview MASTER Excel: ' + (d.filename || '');
                let html = '';
                (d.sheets || []).forEach(sh => {
                    html += `<h5 style="margin:0.85rem 0 0.35rem 0; color:#0f172a;">Sheet: ${sh.name} (${sh.total_rows} baris)</h5>`;
                    html += '<div style="overflow:auto; max-height:340px; border:1px solid #cbd5e1; border-radius:6px;"><table class="dm-excel-table">';
                    (sh.rows || []).forEach(row => {
                        html += '<tr>' + row.map(c => `<td>${String(c ?? '').replace(/</g, '&lt;')}</td>`).join('') + '</tr>';
                    });
                    html += '</table></div>';
                });
                box.innerHTML = html || '<p>Workbook kosong.</p>';
            });
    };
})();
</script>
