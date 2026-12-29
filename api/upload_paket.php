<?php
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/schema_realtime_migrate.php';
require_once __DIR__ . '/../helpers/MasterExcelIdentifier.php';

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

$userId = (int) ($_SESSION['user_id'] ?? 0);
$userRole = (string) ($_SESSION['role'] ?? '');
if (!in_array($userRole, ['analis', 'Superadmin'], true)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Hanya analis atau administrator yang dapat mengunggah paket pengajuan.']);
    exit;
}

$previewToken = trim((string) ($_POST['preview_token'] ?? ''));
$staged = $_SESSION['uf_master_preview'] ?? null;

$masterSourcePath = null;
$masterOrigName = '';
$masterSize = 0;
$isUploadedTmpMaster = false;

if (
    $previewToken !== ''
    && is_array($staged)
    && hash_equals((string) ($staged['token'] ?? ''), $previewToken)
    && !empty($staged['staged_path'])
    && is_file($staged['staged_path'])
) {
    $masterSourcePath = (string) $staged['staged_path'];
    $masterOrigName = (string) ($staged['original_name'] ?? basename($masterSourcePath));
    $masterSize = (int) ($staged['file_size'] ?? filesize($masterSourcePath));
} elseif (isset($_FILES['master_excel']) && ($_FILES['master_excel']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
    $masterSourcePath = (string) $_FILES['master_excel']['tmp_name'];
    $masterOrigName = (string) $_FILES['master_excel']['name'];
    $masterSize = (int) $_FILES['master_excel']['size'];
    $isUploadedTmpMaster = true;
} else {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'File MASTER Excel belum teridentifikasi atau sesi preview sudah kedaluwarsa. Silakan pilih ulang MASTER Excel.']);
    exit;
}

$jenisTemplate = strtoupper(trim((string) ($_POST['jenis_template'] ?? ($staged['jenis_template'] ?? 'UMUM')))) === 'PERANGKAT_DESA'
    ? 'PERANGKAT_DESA'
    : 'UMUM';

// Re-validasi ID dan data dari file MASTER Excel di server (never trust client)
$extracted = $jenisTemplate === 'PERANGKAT_DESA'
    ? MasterExcelIdentifier::extractFromPerangkatDesaFile($masterSourcePath, $masterOrigName)
    : MasterExcelIdentifier::extractFromFile($masterSourcePath, $masterOrigName);
if (!$extracted['ok']) {
    if (!$isUploadedTmpMaster && is_file($masterSourcePath)) {
        @unlink($masterSourcePath);
        unset($_SESSION['uf_master_preview']);
    }
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => $extracted['message']]);
    exit;
}

$dbMatch = MasterExcelIdentifier::checkDatabaseMatch($pdo, $extracted['master_id'], $userId, $userRole);
if (!$dbMatch['allowed']) {
    if (!$isUploadedTmpMaster && is_file($masterSourcePath)) {
        @unlink($masterSourcePath);
        unset($_SESSION['uf_master_preview']);
    }
    http_response_code(409);
    echo json_encode(['success' => false, 'message' => $dbMatch['message']]);
    exit;
}

try {
    // 1. Buat pengajuan baru atau gunakan pengajuan yang sudah ada
    if ($dbMatch['mode'] === 'new') {
        if ($jenisTemplate === 'PERANGKAT_DESA') {
            $importer = new PerangkatDesaImporter();
        } else {
            $importer = new AnalisisKreditImporter();
        }
        $idPengajuan = $importer->saveToDatabase($pdo, $extracted['parsed_data'], $userId);
        // Pastikan id_nasabah & jenis_template terisi sesuai MASTER Excel
        $pdo->prepare("UPDATE pengajuan_kredit SET id_nasabah = ?, jenis_template = ? WHERE id_pengajuan = ?")
            ->execute([$extracted['master_id'], $jenisTemplate, $idPengajuan]);
        $nomorPengajuan = ensureNomorPengajuan($pdo, $idPengajuan);
        recordPengajuanStatusHistory(
            $pdo,
            $idPengajuan,
            $userId,
            $userRole,
            'Membuat paket pengajuan dari MASTER Excel ' . $jenisTemplate . ' (ID: ' . $extracted['master_id'] . ')',
            'Draft',
            'Nama Debitur: ' . $extracted['nama_debitur']
        );
    } else {
        $idPengajuan = (int) $dbMatch['pengajuan']['id_pengajuan'];
        $nomorPengajuan = ensureNomorPengajuan($pdo, $idPengajuan);
        if ($jenisTemplate === 'PERANGKAT_DESA') {
            $komiteUpd = $extracted['parsed_data']['catatan_komite'] ?? [];
            $rcUpd = (float) ($komiteUpd['sisa_gaji'] ?? 0);
            $angUpd = (float) ($komiteUpd['angsuran_perbulan'] ?? 0);
            $stUpd = ($angUpd > 0) ? (($rcUpd >= $angUpd) ? 'LAYAK' : 'TIDAK LAYAK') : (($rcUpd > 0) ? 'LAYAK' : 'TIDAK LAYAK');
            $pdo->prepare("UPDATE pengajuan_kredit SET jenis_template = 'PERANGKAT_DESA', repayment_capacity = ?, repayment_capacity_dihitung = ?, angsuran_diajukan = ?, status_kelayakan = ? WHERE id_pengajuan = ?")
                ->execute([$rcUpd, $rcUpd, $angUpd, $stUpd, $idPengajuan]);
        } else {
            $pinjUpd = $extracted['parsed_data']['pinjaman'] ?? [];
            $keuUpd = $extracted['parsed_data']['keuangan'] ?? [];
            $usahaUpd = $extracted['parsed_data']['usaha'] ?? [];

            $rcUpd = (float) ($keuUpd['repayment_capacity'] ?? 0);
            $angUpd = (float) ($pinjUpd['angsuran_estimasi'] ?? 0);
            $sistemUpd = trim((string) ($pinjUpd['sistem_angsuran'] ?? ''));
            $plafonUpd = (float) ($pinjUpd['plafon_pengajuan'] ?? 0);
            $jwUpd = (int) ($pinjUpd['jangka_waktu'] ?? 0);
            $bungaUpd = (float) ($pinjUpd['suku_bunga_tahunan'] ?? 0);
            $omzetUpd = (float) ($usahaUpd['omzet_per_bulan'] ?? 0);
            $pendLainUpd = (float) ($keuUpd['pendapatan_lain'] ?? 0);
            $pengUpd = (float) ($keuUpd['total_pengeluaran'] ?? 0);
            $nasUpd = $extracted['parsed_data']['nasabah'] ?? [];
            $profilRisikoUpd = strtoupper(trim((string) ($nasUpd['profil_risiko'] ?? '')));

            $stUpd = ($angUpd > 0) ? (($rcUpd >= $angUpd) ? 'LAYAK' : 'TIDAK LAYAK') : (($rcUpd > 0) ? 'LAYAK' : 'TIDAK LAYAK');
            $pdo->prepare("UPDATE pengajuan_kredit SET jenis_template = 'UMUM', jumlah_kredit = IF(? > 0, ?, jumlah_kredit), jangka_waktu = IF(? > 0, ?, jangka_waktu), suku_bunga = IF(? > 0, ?, suku_bunga), sistem_angsuran = IF(? <> '', ?, sistem_angsuran), angsuran_diajukan = IF(? > 0, ?, angsuran_diajukan), omset_per_bulan = IF(? > 0, ?, omset_per_bulan), pendapatan_lain = IF(? > 0, ?, pendapatan_lain), total_pengeluaran_tetap = IF(? > 0, ?, total_pengeluaran_tetap), repayment_capacity = IF(? > 0, ?, repayment_capacity), repayment_capacity_dihitung = IF(? > 0, ?, repayment_capacity_dihitung), profil_risiko = IF(? <> '', ?, profil_risiko), status_kelayakan = ? WHERE id_pengajuan = ?")
                ->execute([
                    $plafonUpd, $plafonUpd,
                    $jwUpd, $jwUpd,
                    $bungaUpd, $bungaUpd,
                    $sistemUpd, $sistemUpd,
                    $angUpd, $angUpd,
                    $omzetUpd, $omzetUpd,
                    $pendLainUpd, $pendLainUpd,
                    $pengUpd, $pengUpd,
                    $rcUpd, $rcUpd,
                    $rcUpd, $rcUpd,
                    $profilRisikoUpd, $profilRisikoUpd,
                    $stUpd,
                    $idPengajuan,
                ]);
        }
        // Sinkronkan objek kendaraan dari MASTER Excel jika ada pada sheet KENDARAAN
        $agunanUpd = $extracted['parsed_data']['agunan'] ?? [];
        if (!empty($agunanUpd)) {
            AnalisisKreditImporter::syncKendaraanForPengajuan($pdo, $idPengajuan, $agunanUpd, (string) ($extracted['nama_debitur'] ?? ''));
        }
    }

    // 2. Simpan MASTER Excel ke folder MASTER (dengan versioning, tidak menimpa versi lama)
    $masterHash = @hash_file('sha256', $masterSourcePath) ?: '';
    $masterRes = PengajuanDocumentService::storeOrVersionFile(
        $pdo,
        $idPengajuan,
        $masterSourcePath,
        $masterOrigName,
        $masterSize,
        'MASTER',
        'MASTER Excel',
        $userId,
        $userRole,
        [
            'is_uploaded_tmp' => $isUploadedTmpMaster,
            'keterangan' => 'MASTER Excel (ID: ' . $extracted['master_id'] . ')',
        ]
    );
    if (!$masterRes['ok']) {
        throw new Exception('Gagal menyimpan MASTER Excel: ' . ($masterRes['message'] ?? 'Error tidak diketahui'));
    }

    if (!$isUploadedTmpMaster && is_file($masterSourcePath)) {
        @unlink($masterSourcePath);
    }
    unset($_SESSION['uf_master_preview']);

    // 3. Simpan folder/dokumen pendukung (jika disertakan dalam paket upload)
    $uploadedCount = empty($masterRes['skipped_identical']) ? 1 : 0;
    $skippedCount = !empty($masterRes['skipped_identical']) ? 1 : 0;
    $failed = [];

    $fallbackFolder = trim((string) ($_POST['folder_type'] ?? 'DOKUMEN_PENDUKUNG'));
    if (!isset(PengajuanDocumentService::FOLDERS[$fallbackFolder])) {
        $fallbackFolder = 'DOKUMEN_PENDUKUNG';
    }
    $fallbackCategory = trim((string) ($_POST['category_name'] ?? 'Dokumen lainnya'));

    if (!empty($_FILES['files']) && is_array($_FILES['files']['name'])) {
        $names = $_FILES['files']['name'];
        $tmps = $_FILES['files']['tmp_name'];
        $errors = $_FILES['files']['error'];
        $sizes = $_FILES['files']['size'];
        $relPaths = $_POST['relative_paths'] ?? [];

        $totalFiles = min(count($names), PengajuanDocumentService::MAX_BATCH_FILES);
        for ($i = 0; $i < $totalFiles; $i++) {
            $origName = (string) ($names[$i] ?? '');
            $tmpPath = (string) ($tmps[$i] ?? '');
            $errCode = (int) ($errors[$i] ?? UPLOAD_ERR_NO_FILE);
            $fileSize = (int) ($sizes[$i] ?? 0);
            $relPath = is_array($relPaths) && isset($relPaths[$i]) ? (string) $relPaths[$i] : $origName;

            $base = basename(str_replace('\\', '/', $origName));
            if ($base === '' || $base === '.DS_Store' || $base === 'Thumbs.db' || strpos($relPath, '__MACOSX/') !== false) {
                continue;
            }
            if ($errCode !== UPLOAD_ERR_OK) {
                $failed[] = $origName . ' (Error upload kode ' . $errCode . ')';
                continue;
            }

            // Hindari duplikasi MASTER Excel jika file MASTER juga ikut terpilih di dalam folder
            $fHash = @hash_file('sha256', $tmpPath) ?: '';
            if ($masterHash !== '' && $fHash !== '' && hash_equals($masterHash, $fHash)) {
                $skippedCount++;
                continue;
            }

            [$mappedFolder, $mappedCat] = PengajuanDocumentService::mapPathToFolderAndCategory($pdo, $relPath, $fallbackFolder, $fallbackCategory);
            $docRes = PengajuanDocumentService::storeOrVersionFile(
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
                ]
            );
            if ($docRes['ok']) {
                if (!empty($docRes['skipped_identical'])) {
                    $skippedCount++;
                } else {
                    $uploadedCount++;
                }
            } else {
                $failed[] = $origName . ': ' . ($docRes['message'] ?? 'Gagal');
            }
        }
    }

    // 4. Ekstrak ZIP jika disertakan
    if (isset($_FILES['zip_file']) && ($_FILES['zip_file']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
        $zipFile = $_FILES['zip_file'];
        $zipExt = strtolower(pathinfo((string) $zipFile['name'], PATHINFO_EXTENSION));
        if ($zipExt === 'zip' && (int) $zipFile['size'] <= PengajuanDocumentService::MAX_ZIP_UNCOMPRESSED_BYTES) {
            $zipRes = PengajuanDocumentService::extractAndImportZip(
                $pdo,
                $idPengajuan,
                (string) $zipFile['tmp_name'],
                $userId,
                $userRole,
                $fallbackFolder,
                $fallbackCategory
            );
            $uploadedCount += (int) ($zipRes['imported_count'] ?? 0);
            $skippedCount += (int) ($zipRes['skipped_count'] ?? 0);
        } else {
            $failed[] = (string) $zipFile['name'] . ': File ZIP tidak valid atau melebihi 100 MB.';
        }
    }

    auditLog($pdo, $userId, "Upload paket pengajuan #{$idPengajuan} (Master ID: {$extracted['master_id']}, mode: {$dbMatch['mode']}, baru/versi: {$uploadedCount})");

    echo json_encode([
        'success' => true,
        'id_pengajuan' => $idPengajuan,
        'nomor_pengajuan' => $nomorPengajuan,
        'master_id' => $extracted['master_id'],
        'mode' => $dbMatch['mode'],
        'uploaded_count' => $uploadedCount,
        'skipped_count' => $skippedCount,
        'failed' => $failed,
        'message' => "Paket pengajuan #{$idPengajuan} (ID MASTER: {$extracted['master_id']}) berhasil disimpan ({$uploadedCount} file disimpan/diperbarui, {$skippedCount} file identik dilewati).",
        'redirect_url' => 'upload_folder.php?id=' . $idPengajuan,
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Gagal memproses paket pengajuan: ' . $e->getMessage(),
    ]);
}
