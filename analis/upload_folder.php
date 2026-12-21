<?php
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/schema_realtime_migrate.php';
require_once __DIR__ . '/../helpers/PengajuanDocumentService.php';

bankKreditEnsurePengajuanDocumentSchema($pdo);

if (!isLoggedIn()) {
    header("Location: " . BASE_URL . "/auth/login.php");
    exit;
}

$role = (string) ($_SESSION['role'] ?? '');
if (!in_array($role, ['analis', 'Superadmin'], true)) {
    http_response_code(403);
    die('Akses ditolak. Menu ini khusus untuk Analis atau Superadmin.');
}

$selectedId = intval($_GET['id'] ?? 0);
$data = null;
$can_edit = false;
$kelengkapan = null;
$statusInfo = null;
$nomorPengajuan = '';
$lastUploadAt = null;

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

$page_title = 'Upload Folder & Paket Pengajuan Kredit';
$page_subtitle = 'ID pengajuan dibaca otomatis dari MASTER Excel, terhubung langsung ke seluruh dokumen dan riwayat versi';
$page_actions = $data
    ? '<a href="../detail.php?id=' . (int) $data['id_pengajuan'] . '" class="btn btn-secondary btn-sm">Lihat Detail Pengajuan #' . (int) $data['id_pengajuan'] . ' &rarr;</a>'
    : '<a href="riwayat.php?view=status" class="btn btn-secondary btn-sm">Lihat Status Pengajuan &rarr;</a>';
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
        .uf-card {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            padding: 1.35rem 1.5rem;
            margin-bottom: 1.25rem;
            box-shadow: 0 2px 8px rgba(15, 23, 42, 0.04);
        }
        .uf-upload-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 1rem;
            margin-top: 0.9rem;
        }
        @media (max-width: 768px) {
            .uf-upload-grid { grid-template-columns: 1fr; }
        }
        .uf-dropzone {
            border: 1.5px dashed #94a3b8;
            border-radius: 10px;
            padding: 1rem 1.15rem;
            background: #f8fafc;
        }
        .uf-dropzone label {
            display: block;
            font-weight: 700;
            font-size: 0.86rem;
            color: #0f172a;
            margin-bottom: 0.35rem;
        }
        .uf-dropzone small {
            display: block;
            font-size: 0.76rem;
            color: #64748b;
            margin-bottom: 0.6rem;
        }
        .uf-guide-strip {
            display: flex;
            flex-wrap: wrap;
            gap: 0.45rem;
            margin-top: 0.95rem;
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
        .uf-preview-box {
            margin-top: 1rem;
            padding: 1.1rem 1.25rem;
            border-radius: 10px;
            border: 1px solid #cbd5e1;
            background: #f8fafc;
            display: none;
        }
        .uf-preview-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(185px, 1fr));
            gap: 0.75rem;
            font-size: 0.84rem;
            margin-top: 0.75rem;
        }
        .uf-kv span {
            color: #64748b;
            display: block;
            font-size: 0.74rem;
        }
        .uf-kv strong {
            color: #0f172a;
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

            <!-- KARTU IDENTIFIKASI OTOMATIS DARI MASTER EXCEL -->
            <div class="uf-card">
                <div style="display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:0.75rem;">
                    <div>
                        <h3 style="margin:0; font-size:1.05rem; color:#0f172a;">📊 Upload MASTER Excel &amp; Paket Pengajuan Otomatis</h3>
                        <p style="margin:0.25rem 0 0 0; font-size:0.82rem; color:#64748b;">
                            Unggah file <strong>MASTER Excel</strong> (atau pilih 1 folder lengkap yang berisi MASTER Excel &amp; dokumen). Sistem otomatis membaca <strong>ID Pengajuan / Nasabah ID</strong> dari file MASTER tanpa pemilihan manual.
                        </p>
                    </div>
                    <?php if ($data): ?>
                        <a href="upload_folder.php" class="btn btn-secondary btn-sm">+ Upload Paket Lain</a>
                    <?php endif; ?>
                </div>

                <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(240px, 1fr)); gap:0.75rem; margin-top:0.85rem;">
                    <label style="display:flex; align-items:flex-start; gap:0.55rem; padding:0.75rem 0.9rem; border:1.5px solid #cbd5e1; border-radius:8px; background:#f8fafc; cursor:pointer;">
                        <input type="radio" name="uf_jenis_template" value="UMUM" checked style="margin-top:0.2rem;">
                        <span>
                            <strong style="display:block; font-size:0.86rem; color:#0f172a;">Jalur Master Umum (UMUM)</strong>
                            <small style="color:#64748b; font-size:0.76rem;">Pembacaan &amp; rumus Neraca/Usaha Umum (proses lama).</small>
                        </span>
                    </label>
                    <label style="display:flex; align-items:flex-start; gap:0.55rem; padding:0.75rem 0.9rem; border:1.5px solid #0ea5e9; border-radius:8px; background:#f0f9ff; cursor:pointer;">
                        <input type="radio" name="uf_jenis_template" value="PERANGKAT_DESA" style="margin-top:0.2rem;">
                        <span>
                            <strong style="display:block; font-size:0.86rem; color:#0369a1;">Jalur Master Perangkat Desa / PPPK</strong>
                            <small style="color:#0284c7; font-size:0.76rem;">RC dari Sisa Gaji &amp; Angsuran dari Angsuran Perbulan (Catatan Komite).</small>
                        </span>
                    </label>
                </div>

                <div class="uf-upload-grid">
                    <div class="uf-dropzone">
                        <label for="ufMasterInput">1. File MASTER Excel (.xlsx / .xls) <span style="color:#dc2626;">*Wajib untuk identifikasi</span></label>
                        <small>ID dibaca otomatis dari sheet <code>DATA AWAL NASABAH</code> / <code>MASTER NASABAH</code>.</small>
                        <input type="file" id="ufMasterInput" accept=".xlsx,.xls" style="width:100%;">
                    </div>
                    <div class="uf-dropzone">
                        <label for="ufFolderInput">2. Folder Dokumen &amp; Foto <span style="color:#64748b;">(Opsional — boleh tanpa foto/dokumen pendukung)</span></label>
                        <small>Foto, dokumen pendukung, dan agunan dapat ditambahkan sekarang atau kemudian. Pengajuan tetap dapat diproses menggunakan MASTER Excel.</small>
                        <input type="file" id="ufFolderInput" webkitdirectory directory multiple style="width:100%;">
                    </div>
                </div>

                <div class="uf-guide-strip">
                    <span style="font-size:0.76rem; font-weight:700; color:#475569;">6 Kategori Paket Terhubung:</span>
                    <?php foreach (PengajuanDocumentService::FOLDERS as $fKey => $fLabel): ?>
                        <span class="uf-chip" title="<?= htmlspecialchars($fLabel) ?>"><?= htmlspecialchars($fKey) ?></span>
                    <?php endforeach; ?>
                </div>

                <!-- Status / Error Identifikasi -->
                <div id="ufIdentifyAlert" style="display:none; margin-top:0.9rem;"></div>

                <!-- Hasil Identifikasi MASTER Excel (Requirement 5) -->
                <div id="ufPreviewBox" class="uf-preview-box">
                    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:0.5rem;">
                        <strong style="font-size:0.94rem; color:#0f172a;">🔎 Hasil Identifikasi MASTER Excel</strong>
                        <span id="ufPreviewModeBadge" class="badge badge-info"></span>
                    </div>

                    <div id="ufPreviewModeMsg" style="margin-top:0.5rem; font-size:0.82rem; color:#334155;"></div>

                    <div class="uf-preview-grid">
                        <div class="uf-kv">
                            <span>ID Pengajuan / Nasabah ID</span>
                            <strong id="pvMasterId">-</strong>
                        </div>
                        <div class="uf-kv">
                            <span>Nama Debitur</span>
                            <strong id="pvNamaDebitur">-</strong>
                        </div>
                        <div class="uf-kv">
                            <span>Plafond</span>
                            <strong id="pvPlafond">-</strong>
                        </div>
                        <div class="uf-kv">
                            <span>Jenis Kredit</span>
                            <strong id="pvJenisKredit">-</strong>
                        </div>
                        <div class="uf-kv">
                            <span>Nama Analis</span>
                            <strong id="pvNamaAnalis">-</strong>
                        </div>
                        <div class="uf-kv">
                            <span>Nama File MASTER</span>
                            <strong id="pvNamaFileMaster">-</strong>
                        </div>
                        <div class="uf-kv">
                            <span>Jumlah Dokumen &amp; Foto</span>
                            <strong id="pvJumlahDokumen">0 file</strong>
                        </div>
                        <div class="uf-kv">
                            <span>Jenis Template</span>
                            <strong id="pvJenisTemplate">UMUM</strong>
                        </div>
                        <div class="uf-kv" id="pvKomiteRcWrap" style="display:none;">
                            <span>Sisa Gaji / RC (Catatan Komite)</span>
                            <strong id="pvKomiteRc" style="color:#0369a1;">-</strong>
                        </div>
                        <div class="uf-kv" id="pvKomiteAngsuranWrap" style="display:none;">
                            <span>Angsuran Perbulan (Catatan Komite)</span>
                            <strong id="pvKomiteAngsuran" style="color:#0369a1;">-</strong>
                        </div>
                    </div>

                    <div class="alert alert-info" style="margin-top:0.85rem; margin-bottom:0.85rem; font-size:0.81rem;">
                        ℹ️ Seluruh file (<strong>MASTER Excel</strong>, <strong>Identitas Nasabah</strong>, <strong>Dokumen Agunan</strong>, <strong>Foto Survei</strong>, <strong>Dokumen Pendukung</strong>, dan <strong>Hasil Pengesahan</strong>) akan disimpan pada <strong>satu paket pengajuan yang sama</strong> tanpa menimpa versi sebelumnya.
                    </div>

                    <div style="display:flex; gap:0.65rem; flex-wrap:wrap; align-items:center;">
                        <button type="button" id="ufSavePaketBtn" class="btn btn-primary" onclick="ufSubmitPaket()">
                            💾 Simpan &amp; Hubungkan ke Paket Pengajuan
                        </button>
                        <span id="ufUploadProgress" style="font-size:0.82rem; color:#475569;"></span>
                    </div>
                </div>
            </div>

            <?php if ($data): ?>
            <!-- RINGKASAN PAKET PENGAJUAN AKTIF & TOMBOL KIRIM KE ATASAN -->
            <div class="uf-card">
                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:0.75rem; margin-bottom:0.85rem;">
                    <div>
                        <h3 style="margin:0; font-size:1.02rem; color:#0f172a;">📦 Paket Pengajuan Aktif: <?= htmlspecialchars($nomorPengajuan) ?></h3>
                        <small style="color:#64748b;">ID Pengajuan Database: #<?= (int) $data['id_pengajuan'] ?><?= !empty($data['id_nasabah']) ? ' • ID MASTER / Nasabah: ' . htmlspecialchars($data['id_nasabah']) : '' ?></small>
                    </div>
                    <span class="badge <?= htmlspecialchars($statusInfo['badge']) ?>" style="padding:0.45rem 0.8rem; font-size:0.8rem;">
                        Status: <?= htmlspecialchars($statusInfo['label']) ?>
                    </span>
                </div>

                <div class="uf-preview-grid" style="background:#f8fafc; padding:1rem; border-radius:10px; border:1px solid #e2e8f0;">
                    <div class="uf-kv">
                        <span>ID Pengajuan / Nasabah</span>
                        <strong><?= htmlspecialchars(!empty($data['id_nasabah']) ? $data['id_nasabah'] : $nomorPengajuan) ?></strong>
                    </div>
                    <div class="uf-kv">
                        <span>Nama Debitur</span>
                        <strong><?= htmlspecialchars($data['nama_debitur'] ?? '-') ?></strong>
                    </div>
                    <div class="uf-kv">
                        <span>Plafond</span>
                        <strong><?= formatRupiah($data['jumlah_kredit'] ?? 0) ?></strong>
                    </div>
                    <div class="uf-kv">
                        <span>Jenis Kredit</span>
                        <strong><?= htmlspecialchars($data['jenis_kredit'] ?? ($data['jenis_pinjaman'] ?? '-')) ?></strong>
                    </div>
                    <div class="uf-kv">
                        <span>Nama Analis</span>
                        <strong><?= htmlspecialchars($data['nama_analis'] ?? ($_SESSION['nama'] ?? '-')) ?></strong>
                    </div>
                    <div class="uf-kv">
                        <span>File MASTER Excel</span>
                        <strong><?= !empty($kelengkapan['master_doc']) ? htmlspecialchars($kelengkapan['master_doc']['original_filename']) . ' (v' . (int) $kelengkapan['master_doc']['version_number'] . ')' : '<span style="color:#dc2626;">Belum diunggah</span>' ?></strong>
                    </div>
                    <div class="uf-kv">
                        <span>Total Dokumen &amp; Foto</span>
                        <strong><?= (int) ($kelengkapan['total_docs'] ?? 0) ?> file</strong>
                    </div>
                    <div class="uf-kv">
                        <span>Upload Terakhir</span>
                        <strong><?= $lastUploadAt ? date('d-m-Y H:i', strtotime($lastUploadAt)) : '-' ?></strong>
                    </div>
                </div>

                <?php if (!empty($kelengkapan['missing'])): ?>
                    <div class="alert alert-warning" style="margin-top:0.85rem; margin-bottom:0; font-size:0.82rem;">
                        <strong>Kekurangan Wajib Sebelum Dikirim:</strong>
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
                              onsubmit="return confirm('Apakah Anda yakin ingin mengirim pengajuan kredit <?= htmlspecialchars($nomorPengajuan, ENT_QUOTES, 'UTF-8') ?> kepada atasan untuk diperiksa?');">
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
                            <button type="submit" class="btn btn-success" <?= $kelengkapan['ready'] ? '' : 'disabled style="opacity:0.55; cursor:not-allowed;"' ?>>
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

                <?php if (!$can_edit): ?>
                    <div class="alert alert-warning" style="margin-top:0.85rem; margin-bottom:0;">
                        Pengajuan <strong>#<?= (int) $data['id_pengajuan'] ?></strong> berstatus <strong><?= htmlspecialchars(getStatusLabel($data['status_pengajuan'] ?? '')) ?></strong> sehingga mode upload/edit terkunci (hanya lihat/unduh).
                    </div>
                <?php endif; ?>
            </div>

            <?php include __DIR__ . '/../includes/dokumen_pengajuan_panel.php'; ?>
            <?php endif; ?>
        </div>
    </div>

    <script>
    (function() {
        const CSRF = window.__CSRF_TOKEN__ || '';
        const masterInput = document.getElementById('ufMasterInput');
        const folderInput = document.getElementById('ufFolderInput');
        const alertBox = document.getElementById('ufIdentifyAlert');
        const previewBox = document.getElementById('ufPreviewBox');
        const saveBtn = document.getElementById('ufSavePaketBtn');
        const progressEl = document.getElementById('ufUploadProgress');

        let currentPreviewToken = '';
        let detectedFolderMaster = null;

        function showAlert(msg, isSuccess) {
            alertBox.style.display = 'block';
            alertBox.className = 'alert ' + (isSuccess ? 'alert-success' : 'alert-danger');
            alertBox.textContent = (isSuccess ? '✔ ' : '⚠️ ') + msg;
        }

        function hideAlert() {
            alertBox.style.display = 'none';
        }

        function countSelectedSupportingFiles() {
            const files = folderInput.files;
            if (!files || files.length === 0) return 0;
            let count = 0;
            for (let i = 0; i < files.length; i++) {
                const name = (files[i].name || '').toLowerCase();
                if (name === '.ds_store' || name === 'thumbs.db') continue;
                count++;
            }
            return count;
        }

        function updateDocCountPreview(existingDocsCount) {
            const folderCount = countSelectedSupportingFiles();
            const masterSelected = (masterInput.files && masterInput.files.length > 0) ? 1 : 0;
            const parts = [];
            if (folderCount > 0) parts.push(folderCount + ' file di folder dipilih');
            else if (masterSelected) parts.push('1 file MASTER dipilih');
            if (existingDocsCount > 0) parts.push(existingDocsCount + ' file sudah tersimpan di paket');
            document.getElementById('pvJumlahDokumen').textContent = parts.length ? parts.join(' • ') : '0 file';
        }

        function getSelectedTemplate() {
            const checked = document.querySelector('input[name="uf_jenis_template"]:checked');
            return checked ? checked.value : 'UMUM';
        }

        function identifyMasterFile(file) {
            if (!file) return;
            hideAlert();
            previewBox.style.display = 'none';
            currentPreviewToken = '';

            const tpl = getSelectedTemplate();
            const fd = new FormData();
            fd.append('csrf_token', CSRF);
            fd.append('jenis_template', tpl);
            fd.append('master_excel', file);

            showAlert('Membaca dan memvalidasi ID dari MASTER Excel (' + tpl + ')...', true);

            fetch('../api/master_identify.php', { method: 'POST', body: fd })
                .then(r => r.json())
                .then(d => {
                    if (!d.success) {
                        showAlert(d.message || 'Gagal membaca MASTER Excel.', false);
                        return;
                    }
                    hideAlert();
                    currentPreviewToken = d.preview_token || '';
                    const idf = d.identification || {};
                    document.getElementById('pvMasterId').textContent = idf.master_id || '-';
                    document.getElementById('pvNamaDebitur').textContent = idf.nama_debitur || '-';
                    document.getElementById('pvPlafond').textContent = idf.plafond_formatted || '-';
                    document.getElementById('pvJenisKredit').textContent = idf.jenis_kredit || '-';
                    document.getElementById('pvNamaAnalis').textContent = idf.nama_analis || '-';
                    document.getElementById('pvNamaFileMaster').textContent = idf.nama_file_master || '-';
                    document.getElementById('pvJenisTemplate').textContent = idf.jenis_template || tpl;
                    const rcWrap = document.getElementById('pvKomiteRcWrap');
                    const angWrap = document.getElementById('pvKomiteAngsuranWrap');
                    if ((idf.jenis_template || tpl) === 'PERANGKAT_DESA') {
                        rcWrap.style.display = 'block';
                        angWrap.style.display = 'block';
                        document.getElementById('pvKomiteRc').textContent = idf.sisa_gaji_formatted || '-';
                        document.getElementById('pvKomiteAngsuran').textContent = idf.angsuran_perbulan_formatted || '-';
                    } else {
                        rcWrap.style.display = 'none';
                        angWrap.style.display = 'none';
                    }

                    const badge = document.getElementById('ufPreviewModeBadge');
                    if (d.mode === 'new') {
                        badge.className = 'badge badge-success';
                        badge.textContent = 'Pengajuan Baru';
                    } else if (d.mode === 'revision') {
                        badge.className = 'badge badge-warning';
                        badge.textContent = 'Revisi Pengajuan #' + d.existing_id_pengajuan;
                    } else {
                        badge.className = 'badge badge-info';
                        badge.textContent = 'Upload Ulang Pengajuan #' + d.existing_id_pengajuan;
                    }
                    document.getElementById('ufPreviewModeMsg').textContent = d.mode_message || '';
                    updateDocCountPreview(d.existing_docs_count || 0);
                    previewBox.style.display = 'block';
                })
                .catch(err => {
                    showAlert('Kesalahan koneksi saat membaca MASTER Excel: ' + err.message, false);
                });
        }

        masterInput.addEventListener('change', function() {
            detectedFolderMaster = null;
            if (this.files && this.files[0]) {
                identifyMasterFile(this.files[0]);
            }
        });

        folderInput.addEventListener('change', function() {
            const files = this.files;
            if (!files || files.length === 0) return;

            // Jika MASTER Excel belum dipilih manual, cari file MASTER (.xlsx/.xls) di dalam folder
            if (!(masterInput.files && masterInput.files[0]) && !currentPreviewToken) {
                let candidate = null;
                for (let i = 0; i < files.length; i++) {
                    const f = files[i];
                    const rel = (f.webkitRelativePath || f.name || '').toLowerCase();
                    if ((rel.endsWith('.xlsx') || rel.endsWith('.xls')) && !rel.includes('~$')) {
                        if (rel.includes('/master/') || rel.includes('master')) {
                            candidate = f;
                            break;
                        }
                        if (!candidate) candidate = f;
                    }
                }
                if (candidate) {
                    detectedFolderMaster = candidate;
                    identifyMasterFile(candidate);
                } else {
                    showAlert('File MASTER Excel (.xlsx / .xls) tidak ditemukan di dalam folder. Silakan pilih file MASTER Excel pada kolom 1.', false);
                }
            } else {
                updateDocCountPreview(0);
            }
        });

        window.ufSubmitPaket = function() {
            if (!currentPreviewToken) {
                showAlert('Silakan pilih dan identifikasi file MASTER Excel terlebih dahulu.', false);
                return;
            }
            const fd = new FormData();
            fd.append('csrf_token', CSRF);
            fd.append('preview_token', currentPreviewToken);
            fd.append('jenis_template', getSelectedTemplate());

            const folderFiles = folderInput.files;
            if (folderFiles && folderFiles.length > 0) {
                for (let i = 0; i < folderFiles.length; i++) {
                    fd.append('files[]', folderFiles[i]);
                    fd.append('relative_paths[]', folderFiles[i].webkitRelativePath || folderFiles[i].name);
                }
            }

            saveBtn.disabled = true;
            progressEl.textContent = 'Menyimpan paket pengajuan & dokumen...';

            fetch('../api/upload_paket.php', { method: 'POST', body: fd })
                .then(r => r.json())
                .then(d => {
                    saveBtn.disabled = false;
                    progressEl.textContent = '';
                    if (!d.success) {
                        showAlert(d.message || 'Gagal menyimpan paket pengajuan.', false);
                        return;
                    }
                    window.location.href = d.redirect_url || ('upload_folder.php?id=' + encodeURIComponent(d.id_pengajuan));
                })
                .catch(err => {
                    saveBtn.disabled = false;
                    progressEl.textContent = '';
                    showAlert('Kesalahan koneksi saat menyimpan paket: ' + err.message, false);
                });
        };
    })();
    </script>
</body>
</html>
