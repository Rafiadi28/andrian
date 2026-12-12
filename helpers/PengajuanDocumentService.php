<?php
if (isset($_SERVER['SCRIPT_FILENAME']) && @realpath((string) $_SERVER['SCRIPT_FILENAME']) === @realpath(__FILE__)) {
    http_response_code(403);
    exit;
}

/**
 * PengajuanDocumentService
 *
 * Layanan terpusat untuk manajemen folder foto & dokumen pendukung pengajuan kredit:
 * - Penyimpanan non-public terpisah dari MASTER Excel (storage/pengajuan/{id}/)
 * - 6 folder wajib: MASTER, IDENTITAS_NASABAH, AGUNAN, SURVEY, DOKUMEN_PENDUKUNG, HASIL_PENGESAHAN
 * - Upload folder (directory selection), upload per kategori, & ekstrak ZIP aman (anti ZIP-Slip)
 * - Versioning (arsip versi lama tidak pernah dihapus), SHA-256 checksum, audit trail, OCR, & revisi atasan
 */
class PengajuanDocumentService
{
    public const FOLDERS = [
        'MASTER' => 'MASTER Excel',
        'IDENTITAS_NASABAH' => 'Identitas Nasabah',
        'AGUNAN' => 'Agunan',
        'SURVEY' => 'Survey Lapangan',
        'DOKUMEN_PENDUKUNG' => 'Dokumen Pendukung',
        'HASIL_PENGESAHAN' => 'Hasil Pengesahan',
    ];

    public const CREDIT_SECTIONS = [
        'pemohon' => 'Data Pemohon',
        'usaha' => 'Data Usaha & Neraca',
        'penghasilan' => 'Penghasilan Pegawai',
        'struktur' => 'Struktur Kredit',
        'neraca' => 'Analisa Neraca / Cashflow',
        'agunan' => 'Analisa Agunan',
        '6c' => 'Analisa 6C',
        'scoring' => 'Scoring & Kesimpulan',
        'kepatuhan' => 'Assessment Kepatuhan',
    ];

    public const MAX_FILE_SIZE_BYTES = 15 * 1024 * 1024; // 15 MB per file
    public const MAX_BATCH_FILES = 100;
    public const MAX_ZIP_UNCOMPRESSED_BYTES = 100 * 1024 * 1024; // 100 MB
    public const MAX_DOCS_PER_PENGAJUAN = 250;

    /**
     * Whitelist ekstensi & MIME yang diizinkan.
     */
    public static function allowedMimeMap(): array
    {
        return [
            'jpg' => ['image/jpeg', 'image/pjpeg'],
            'jpeg' => ['image/jpeg', 'image/pjpeg'],
            'jfif' => ['image/jpeg', 'image/pjpeg'],
            'png' => ['image/png', 'image/x-png'],
            'gif' => ['image/gif'],
            'webp' => ['image/webp'],
            'bmp' => ['image/bmp', 'image/x-ms-bmp'],
            'pdf' => ['application/pdf', 'application/x-pdf'],
            'doc' => ['application/msword', 'application/octet-stream', 'application/CDFV2'],
            'docx' => [
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'application/zip',
                'application/octet-stream',
            ],
            'xls' => [
                'application/vnd.ms-excel',
                'application/octet-stream',
                'application/CDFV2',
            ],
            'xlsx' => [
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'application/zip',
                'application/octet-stream',
            ],
            'txt' => ['text/plain'],
            'rtf' => ['application/rtf', 'text/rtf', 'text/plain'],
        ];
    }

    public static function isImageExt(string $ext): bool
    {
        return in_array(strtolower($ext), ['jpg', 'jpeg', 'jfif', 'png', 'gif', 'webp', 'bmp'], true);
    }

    public static function projectRoot(): string
    {
        return str_replace('\\', '/', dirname(__DIR__));
    }

    /**
     * Resolusi root penyimpanan non-public yang benar-benar writable di server.
     * Prioritas:
     * 1. <projectRoot>/storage (non-public utama)
     * 2. <projectRoot>/assets/uploads/_dokumen_storage (dilindungi .htaccess Deny All)
     * 3. <sys_get_temp_dir>/bankwonosobo_dokumen_storage
     *
     * @return array{abs:string,rel_prefix:string}
     */
    public static function resolveWritableStorageRoot(): array
    {
        $root = self::projectRoot();
        $candidates = [
            ['abs' => $root . '/storage', 'rel_prefix' => 'storage'],
            ['abs' => $root . '/assets/uploads/_dokumen_storage', 'rel_prefix' => 'assets/uploads/_dokumen_storage'],
            ['abs' => rtrim(str_replace('\\', '/', (string) sys_get_temp_dir()), '/') . '/bankwonosobo_dokumen_storage', 'rel_prefix' => 'abs:' . rtrim(str_replace('\\', '/', (string) sys_get_temp_dir()), '/') . '/bankwonosobo_dokumen_storage'],
        ];

        foreach ($candidates as $cand) {
            $dir = $cand['abs'];
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            if (is_dir($dir)) {
                $probe = $dir . '/.write_probe_' . bin2hex(random_bytes(3));
                if (@file_put_contents($probe, '1') !== false) {
                    @unlink($probe);
                    return $cand;
                }
            }
        }

        return $candidates[0];
    }

    /**
     * Resolusi path absolut file dari storage_rel_path di DB.
     */
    public static function resolveStorageAbsPath(string $storageRelPath): string
    {
        if (strpos($storageRelPath, 'abs:') === 0) {
            return substr($storageRelPath, 4);
        }
        return self::projectRoot() . '/' . ltrim($storageRelPath, '/');
    }

    /**
     * Inisialisasi struktur folder non-public untuk satu pengajuan.
     *
     * @return array{base_abs:string,rel_prefix:string}
     */
    public static function ensurePengajuanStorageStructure(int $idPengajuan): array
    {
        $resolved = self::resolveWritableStorageRoot();
        $storageRoot = $resolved['abs'];

        $htaccessPath = $storageRoot . '/.htaccess';
        if (!is_file($htaccessPath)) {
            @file_put_contents(
                $htaccessPath,
                "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\nOptions -Indexes -ExecCGI\nphp_flag engine off\n"
            );
        }
        $indexPath = $storageRoot . '/index.php';
        if (!is_file($indexPath)) {
            @file_put_contents($indexPath, "<?php\nhttp_response_code(403);\nexit('403 Forbidden');\n");
        }

        $pengajuanBase = $storageRoot . '/pengajuan/' . $idPengajuan;
        if (!is_dir($pengajuanBase)) {
            @mkdir($pengajuanBase, 0775, true);
        }

        foreach (array_keys(self::FOLDERS) as $folder) {
            $sub = $pengajuanBase . '/' . $folder;
            if (!is_dir($sub)) {
                @mkdir($sub, 0775, true);
            }
        }

        return ['base_abs' => $pengajuanBase, 'rel_prefix' => $resolved['rel_prefix']];
    }

    /**
     * Validasi ekstensi, ukuran, dan MIME type menggunakan finfo.
     *
     * @return array{ok:bool,error:?string,ext:string,mime:string}
     */
    public static function validateFile(string $tmpPath, string $originalName, int $fileSize, string $folderType = ''): array
    {
        $baseName = basename(str_replace('\\', '/', $originalName));
        if ($baseName === '' || strpos($baseName, "\0") !== false) {
            return ['ok' => false, 'error' => 'Nama file tidak valid.', 'ext' => '', 'mime' => ''];
        }

        $ext = strtolower(pathinfo($baseName, PATHINFO_EXTENSION));
        $allowedMap = self::allowedMimeMap();
        if ($ext === '' || !isset($allowedMap[$ext])) {
            return ['ok' => false, 'error' => "Ekstensi .$ext tidak diizinkan.", 'ext' => $ext, 'mime' => ''];
        }

        // Folder MASTER hanya boleh berisi file Excel (.xls / .xlsx) dan foto tidak boleh disisipkan ke MASTER
        if ($folderType === 'MASTER' && !in_array($ext, ['xls', 'xlsx'], true)) {
            return ['ok' => false, 'error' => 'Folder MASTER hanya menerima file Excel (.xlsx / .xls).', 'ext' => $ext, 'mime' => ''];
        }

        if ($fileSize <= 0) {
            return ['ok' => false, 'error' => 'File kosong (0 byte).', 'ext' => $ext, 'mime' => ''];
        }
        if ($fileSize > self::MAX_FILE_SIZE_BYTES) {
            return ['ok' => false, 'error' => 'Ukuran file melebihi batas 15 MB.', 'ext' => $ext, 'mime' => ''];
        }

        if (!is_file($tmpPath)) {
            return ['ok' => false, 'error' => 'File sementara tidak ditemukan.', 'ext' => $ext, 'mime' => ''];
        }

        $mime = '';
        if (function_exists('finfo_open')) {
            $f = finfo_open(FILEINFO_MIME_TYPE);
            if ($f) {
                $detected = finfo_file($f, $tmpPath);
                finfo_close($f);
                if (is_string($detected)) {
                    $mime = ($detected === 'image/jpg') ? 'image/jpeg' : $detected;
                }
            }
        }

        if ($mime === '') {
            if (defined('BK_PRODUCTION') && BK_PRODUCTION) {
                return ['ok' => false, 'error' => 'Verifikasi MIME gagal (fileinfo diperlukan).', 'ext' => $ext, 'mime' => ''];
            }
            $mime = $allowedMap[$ext][0];
        } elseif (!in_array($mime, $allowedMap[$ext], true)) {
            return ['ok' => false, 'error' => "MIME type ($mime) tidak sesuai dengan ekstensi .$ext.", 'ext' => $ext, 'mime' => $mime];
        }

        return ['ok' => true, 'error' => null, 'ext' => $ext, 'mime' => $mime];
    }

    /**
     * Ambil daftar kategori aktif dikelompokkan per folder.
     */
    public static function getCategoriesGrouped(PDO $pdo): array
    {
        $grouped = [];
        foreach (array_keys(self::FOLDERS) as $f) {
            $grouped[$f] = [];
        }

        $stmt = $pdo->query("SELECT id_kategori, folder_type, category_name, is_system FROM pengajuan_kategori_dokumen WHERE is_active = 1 ORDER BY folder_type ASC, sort_order ASC, category_name ASC");
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $ft = $row['folder_type'];
            if (isset($grouped[$ft])) {
                $grouped[$ft][] = $row;
            }
        }
        return $grouped;
    }

    /**
     * Tambah kategori dinamis baru tanpa mengubah struktur aplikasi.
     */
    public static function addCategory(PDO $pdo, string $folderType, string $categoryName, int $userId, string $role = ''): array
    {
        if (!isset(self::FOLDERS[$folderType])) {
            return ['ok' => false, 'message' => 'Folder tujuan tidak valid.'];
        }
        $cleanName = trim(strip_tags($categoryName));
        $cleanName = preg_replace('/\s+/', ' ', $cleanName);
        if ($cleanName === '' || mb_strlen($cleanName) > 90) {
            return ['ok' => false, 'message' => 'Nama kategori wajib diisi (maks 90 karakter).'];
        }

        $stmt = $pdo->prepare("SELECT id_kategori FROM pengajuan_kategori_dokumen WHERE folder_type = ? AND LOWER(category_name) = LOWER(?)");
        $stmt->execute([$folderType, $cleanName]);
        if ($stmt->fetch()) {
            return ['ok' => false, 'message' => 'Kategori sudah ada di folder tersebut.'];
        }

        $ins = $pdo->prepare("INSERT INTO pengajuan_kategori_dokumen (folder_type, category_name, is_system, is_active, sort_order, created_by) VALUES (?, ?, 0, 1, 99, ?)");
        $ins->execute([$folderType, $cleanName, $userId]);

        return ['ok' => true, 'message' => 'Kategori berhasil ditambahkan.', 'category_name' => $cleanName];
    }

    /**
     * Pemetaan otomatis path relatif folder/ZIP ke folder_type dan category_name.
     */
    public static function mapPathToFolderAndCategory(
        PDO $pdo,
        string $relativePath,
        string $fallbackFolder = 'DOKUMEN_PENDUKUNG',
        string $fallbackCategory = 'Dokumen lainnya'
    ): array {
        $norm = str_replace('\\', '/', trim($relativePath, '/'));
        $segments = array_values(array_filter(explode('/', $norm), static fn($s) => $s !== '' && $s !== '.'));
        if (count($segments) <= 1) {
            // Tidak ada subfolder di path — deteksi dari ekstensi bila fallback adalah DOKUMEN_PENDUKUNG
            $ext = strtolower(pathinfo($norm, PATHINFO_EXTENSION));
            if ($fallbackFolder === 'DOKUMEN_PENDUKUNG' && $fallbackCategory === 'Dokumen lainnya') {
                if ($ext === 'pdf') {
                    $fallbackCategory = 'PDF';
                } elseif (in_array($ext, ['doc', 'docx'], true)) {
                    $fallbackCategory = 'Word';
                } elseif (in_array($ext, ['xls', 'xlsx'], true)) {
                    $fallbackCategory = 'Excel tambahan';
                }
            }
            return [$fallbackFolder, $fallbackCategory];
        }

        // Buang nama file di segmen terakhir
        array_pop($segments);

        $detectedFolder = null;
        $detectedCategory = null;

        // Ambil semua kategori dari DB untuk pencocokan fleksibel
        $allCats = $pdo->query("SELECT folder_type, category_name FROM pengajuan_kategori_dokumen WHERE is_active = 1")->fetchAll(PDO::FETCH_ASSOC);

        foreach ($segments as $seg) {
            $upper = strtoupper(str_replace([' ', '-'], '_', trim($seg)));
            if (isset(self::FOLDERS[$upper])) {
                $detectedFolder = $upper;
                continue;
            }
            // Alias umum nama folder
            if (strpos($upper, 'IDENTITAS') !== false || $upper === 'NASABAH') {
                $detectedFolder = 'IDENTITAS_NASABAH';
                continue;
            }
            if (strpos($upper, 'AGUNAN') !== false || strpos($upper, 'JAMINAN') !== false) {
                $detectedFolder = 'AGUNAN';
                continue;
            }
            if (strpos($upper, 'SURVEY') !== false || strpos($upper, 'SURVEI') !== false) {
                $detectedFolder = 'SURVEY';
                continue;
            }
            if (strpos($upper, 'PENGESAHAN') !== false) {
                $detectedFolder = 'HASIL_PENGESAHAN';
                continue;
            }
            if ($upper === 'MASTER' || $upper === 'MASTER_EXCEL') {
                $ext = strtolower(pathinfo($norm, PATHINFO_EXTENSION));
                if (in_array($ext, ['xls', 'xlsx'], true)) {
                    $detectedFolder = 'MASTER';
                }
                continue;
            }
            if (strpos($upper, 'PENDUKUNG') !== false) {
                $detectedFolder = 'DOKUMEN_PENDUKUNG';
                continue;
            }

            // Cocokkan segmen dengan category_name di DB
            $segLower = strtolower(str_replace(['_', '-'], ' ', trim($seg)));
            foreach ($allCats as $cat) {
                $catLower = strtolower($cat['category_name']);
                if ($segLower === $catLower || strpos($segLower, $catLower) !== false || strpos($catLower, $segLower) !== false) {
                    if ($detectedFolder === null || $detectedFolder === $cat['folder_type']) {
                        $detectedFolder = $cat['folder_type'];
                        $detectedCategory = $cat['category_name'];
                        break;
                    }
                }
            }
        }

        $folder = $detectedFolder ?? $fallbackFolder;
        $category = $detectedCategory ?? $fallbackCategory;

        // Jika folder MASTER terdeteksi, pastikan kategori sesuai
        if ($folder === 'MASTER') {
            $category = 'MASTER Excel';
        } elseif ($folder === 'HASIL_PENGESAHAN' && $detectedCategory === null) {
            $category = 'Dokumen Pengesahan';
        }

        return [$folder, $category];
    }

    /**
     * Hitung total dokumen aktif (latest & non-deleted) pada pengajuan.
     */
    public static function countActiveDocuments(PDO $pdo, int $idPengajuan): int
    {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM pengajuan_dokumen WHERE id_pengajuan = ? AND is_latest = 1 AND is_deleted = 0");
        $stmt->execute([$idPengajuan]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Simpan file baru (atau versi baru) ke penyimpanan non-public dan catat ke DB + audit trail.
     */
    public static function storeFile(
        PDO $pdo,
        int $idPengajuan,
        string $sourcePath,
        string $originalFilename,
        int $fileSize,
        string $folderType,
        string $categoryName,
        int $userId,
        string $userRole,
        array $options = []
    ): array {
        if (!isset(self::FOLDERS[$folderType])) {
            return ['ok' => false, 'message' => 'Folder tidak valid.'];
        }

        $skipQuota = !empty($options['skip_quota']);
        if (!$skipQuota && empty($options['document_group_id'])) {
            if (self::countActiveDocuments($pdo, $idPengajuan) >= self::MAX_DOCS_PER_PENGAJUAN) {
                return ['ok' => false, 'message' => 'Batas maksimal ' . self::MAX_DOCS_PER_PENGAJUAN . ' dokumen per pengajuan tercapai.'];
            }
        }

        $val = self::validateFile($sourcePath, $originalFilename, $fileSize, $folderType);
        if (!$val['ok']) {
            return ['ok' => false, 'message' => $val['error']];
        }

        $storageInfo = self::ensurePengajuanStorageStructure($idPengajuan);
        $ext = $val['ext'];
        $mime = $val['mime'];

        $groupId = $options['document_group_id'] ?? bin2hex(random_bytes(16));
        $versionNumber = (int) ($options['version_number'] ?? 1);
        $storedFilename = sprintf('v%d_%s_%s.%s', $versionNumber, date('YmdHis'), bin2hex(random_bytes(8)), $ext);
        $storageRelPath = $storageInfo['rel_prefix'] . '/pengajuan/' . $idPengajuan . '/' . $folderType . '/' . $storedFilename;
        $destDir = $storageInfo['base_abs'] . '/' . $folderType;
        if (!is_dir($destDir)) {
            return ['ok' => false, 'message' => "Folder penyimpanan gagal dibuat ($folderType). Periksa izin tulis folder storage/ atau assets/uploads/."];
        }
        $destPath = $destDir . '/' . $storedFilename;

        $moved = !empty($options['is_uploaded_tmp'])
            ? @move_uploaded_file($sourcePath, $destPath)
            : @copy($sourcePath, $destPath);

        if (!$moved || !is_file($destPath)) {
            return ['ok' => false, 'message' => "Gagal menulis file ke $storageRelPath. Periksa permission folder storage/."];
        }

        @chmod($destPath, 0640);
        $checksum = hash_file('sha256', $destPath) ?: '';
        $cleanOriginal = basename(str_replace('\\', '/', $originalFilename));
        $relPath = isset($options['relative_path']) ? mb_substr((string) $options['relative_path'], 0, 490) : $cleanOriginal;
        $keterangan = isset($options['keterangan']) ? trim(strip_tags((string) $options['keterangan'])) : null;
        if ($keterangan === '') {
            $keterangan = null;
        }
        $linkedSection = isset($options['linked_section']) && isset(self::CREDIT_SECTIONS[$options['linked_section']])
            ? $options['linked_section']
            : null;
        $revisionStatus = $options['revision_status'] ?? 'NONE';

        $stmt = $pdo->prepare("
            INSERT INTO pengajuan_dokumen
            (id_pengajuan, document_group_id, version_number, is_latest, folder_type, category_name,
             original_filename, relative_path, stored_filename, storage_rel_path, mime_type, file_ext,
             file_size, checksum_sha256, keterangan, linked_section, revision_status, uploaded_by)
            VALUES (?, ?, ?, 1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $idPengajuan,
            $groupId,
            $versionNumber,
            $folderType,
            $categoryName,
            mb_substr($cleanOriginal, 0, 250),
            $relPath,
            $storedFilename,
            $storageRelPath,
            $mime,
            $ext,
            $fileSize,
            $checksum,
            $keterangan,
            $linkedSection,
            $revisionStatus,
            $userId,
        ]);
        $newDocId = (int) $pdo->lastInsertId();

        $actionType = $options['audit_action'] ?? 'UPLOAD';
        $auditDetail = $options['audit_detail'] ?? sprintf(
            'Upload [%s / %s] "%s" (v%d, %s bytes, SHA256: %s...)',
            $folderType,
            $categoryName,
            $cleanOriginal,
            $versionNumber,
            number_format($fileSize),
            substr($checksum, 0, 12)
        );
        self::logAudit($pdo, $idPengajuan, $newDocId, $groupId, $actionType, $auditDetail, $userId, $userRole);

        return [
            'ok' => true,
            'id_dokumen' => $newDocId,
            'document_group_id' => $groupId,
            'version_number' => $versionNumber,
            'checksum' => $checksum,
            'original_filename' => $cleanOriginal,
            'folder_type' => $folderType,
            'category_name' => $categoryName,
        ];
    }

    /**
     * Ganti foto/dokumen melalui proses versioning (arsip versi lama tetap tersimpan!).
     */
    public static function replaceVersion(
        PDO $pdo,
        int $idPengajuan,
        string $documentGroupId,
        string $tmpPath,
        string $originalFilename,
        int $fileSize,
        int $userId,
        string $userRole,
        ?string $keterangan = null
    ): array {
        $stmt = $pdo->prepare("
            SELECT * FROM pengajuan_dokumen
            WHERE id_pengajuan = ? AND document_group_id = ? AND is_latest = 1 AND is_deleted = 0
            LIMIT 1
        ");
        $stmt->execute([$idPengajuan, $documentGroupId]);
        $prev = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$prev) {
            return ['ok' => false, 'message' => 'Dokumen asal tidak ditemukan.'];
        }

        $nextVersion = ((int) $prev['version_number']) + 1;
        $wasRevision = ($prev['revision_status'] === 'NEED_REVISION');

        // Tandai versi lama sebagai arsip (is_latest = 0), JANGAN hapus file fisiknya
        $upd = $pdo->prepare("UPDATE pengajuan_dokumen SET is_latest = 0 WHERE id_pengajuan = ? AND document_group_id = ? AND is_latest = 1");
        $upd->execute([$idPengajuan, $documentGroupId]);

        $res = self::storeFile(
            $pdo,
            $idPengajuan,
            $tmpPath,
            $originalFilename,
            $fileSize,
            $prev['folder_type'],
            $prev['category_name'],
            $userId,
            $userRole,
            [
                'is_uploaded_tmp' => true,
                'document_group_id' => $documentGroupId,
                'version_number' => $nextVersion,
                'relative_path' => $prev['relative_path'],
                'keterangan' => $keterangan !== null ? $keterangan : $prev['keterangan'],
                'linked_section' => $prev['linked_section'],
                'revision_status' => $wasRevision ? 'FIXED' : 'NONE',
                'audit_action' => $wasRevision ? 'FIX_REVISION' : 'REPLACE_VERSION',
                'audit_detail' => sprintf(
                    '%s "%s" dari v%d ke v%d (arsip v%d tetap disimpan)',
                    $wasRevision ? 'Upload foto pengganti revisi' : 'Upload versi baru',
                    basename($originalFilename),
                    (int) $prev['version_number'],
                    $nextVersion,
                    (int) $prev['version_number']
                ),
            ]
        );

        if (!$res['ok']) {
            // Rollback is_latest jika gagal
            $pdo->prepare("UPDATE pengajuan_dokumen SET is_latest = 1 WHERE id_dokumen = ?")->execute([$prev['id_dokumen']]);
        }

        return $res;
    }

    /**
     * Simpan file baru atau buat versi baru otomatis jika dokumen sejenis sudah ada (tanpa menimpa versi lama).
     * Untuk folder MASTER, versi baru dibuat terhadap MASTER terakhir; untuk folder lain, dicocokkan per folder_type + original_filename.
     */
    public static function storeOrVersionFile(
        PDO $pdo,
        int $idPengajuan,
        string $sourcePath,
        string $originalFilename,
        int $fileSize,
        string $folderType,
        string $categoryName,
        int $userId,
        string $userRole,
        array $options = []
    ): array {
        $cleanOriginal = basename(str_replace('\\', '/', $originalFilename));
        if ($folderType === 'MASTER') {
            $stmt = $pdo->prepare("
                SELECT * FROM pengajuan_dokumen
                WHERE id_pengajuan = ? AND folder_type = 'MASTER' AND is_latest = 1 AND is_deleted = 0
                ORDER BY version_number DESC, id_dokumen DESC
                LIMIT 1
            ");
            $stmt->execute([$idPengajuan]);
        } else {
            $stmt = $pdo->prepare("
                SELECT * FROM pengajuan_dokumen
                WHERE id_pengajuan = ? AND folder_type = ? AND original_filename = ? AND is_latest = 1 AND is_deleted = 0
                ORDER BY version_number DESC, id_dokumen DESC
                LIMIT 1
            ");
            $stmt->execute([$idPengajuan, $folderType, mb_substr($cleanOriginal, 0, 250)]);
        }

        $prev = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($prev) {
            $incomingHash = @hash_file('sha256', $sourcePath) ?: '';
            if ($incomingHash !== '' && hash_equals((string) $prev['checksum_sha256'], $incomingHash)) {
                return [
                    'ok' => true,
                    'skipped_identical' => true,
                    'id_dokumen' => (int) $prev['id_dokumen'],
                    'document_group_id' => (string) $prev['document_group_id'],
                    'version_number' => (int) $prev['version_number'],
                    'checksum' => $incomingHash,
                    'original_filename' => (string) $prev['original_filename'],
                    'folder_type' => $folderType,
                    'category_name' => (string) $prev['category_name'],
                ];
            }

            $nextVersion = ((int) $prev['version_number']) + 1;
            $wasRevision = (($prev['revision_status'] ?? '') === 'NEED_REVISION');

            $pdo->prepare("UPDATE pengajuan_dokumen SET is_latest = 0 WHERE id_dokumen = ?")
                ->execute([(int) $prev['id_dokumen']]);

            $verOptions = array_merge($options, [
                'document_group_id' => (string) $prev['document_group_id'],
                'version_number' => $nextVersion,
                'revision_status' => $wasRevision ? 'FIXED' : 'NONE',
                'audit_action' => $wasRevision ? 'FIX_REVISION' : 'REPLACE_VERSION',
                'audit_detail' => sprintf(
                    '%s [%s] "%s" dari v%d ke v%d (arsip v%d tetap disimpan)',
                    $wasRevision ? 'Upload revisi' : 'Upload versi baru',
                    $folderType,
                    $cleanOriginal,
                    (int) $prev['version_number'],
                    $nextVersion,
                    (int) $prev['version_number']
                ),
            ]);

            $res = self::storeFile(
                $pdo,
                $idPengajuan,
                $sourcePath,
                $originalFilename,
                $fileSize,
                $folderType,
                $categoryName,
                $userId,
                $userRole,
                $verOptions
            );

            if (!$res['ok']) {
                $pdo->prepare("UPDATE pengajuan_dokumen SET is_latest = 1 WHERE id_dokumen = ?")
                    ->execute([(int) $prev['id_dokumen']]);
            }
            return $res;
        }

        return self::storeFile(
            $pdo,
            $idPengajuan,
            $sourcePath,
            $originalFilename,
            $fileSize,
            $folderType,
            $categoryName,
            $userId,
            $userRole,
            $options
        );
    }

    /**
     * Ekstrak arsip ZIP secara aman dengan proteksi ZIP Slip, symlink, ekstensi berbahaya, & zip bomb.
     */
    public static function extractAndImportZip(
        PDO $pdo,
        int $idPengajuan,
        string $zipTmpPath,
        int $userId,
        string $userRole,
        string $fallbackFolder = 'DOKUMEN_PENDUKUNG',
        string $fallbackCategory = 'Dokumen lainnya'
    ): array {
        if (!class_exists('ZipArchive')) {
            return ['ok' => false, 'message' => 'Ekstensi PHP ZipArchive tidak tersedia di server.'];
        }

        $zip = new ZipArchive();
        if ($zip->open($zipTmpPath) !== true) {
            return ['ok' => false, 'message' => 'File ZIP tidak valid atau rusak.'];
        }

        $tempExtractRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bk_zip_' . bin2hex(random_bytes(8));
        @mkdir($tempExtractRoot, 0700, true);
        $realExtractRoot = realpath($tempExtractRoot);

        $imported = [];
        $skipped = [];
        $totalUncompressed = 0;
        $processedFiles = 0;

        try {
            $numFiles = $zip->numFiles;
            for ($i = 0; $i < $numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if (!$stat) {
                    continue;
                }
                $entryName = (string) $stat['name'];

                // Skip directory entries & OS metadata junk
                if (substr($entryName, -1) === '/' || substr($entryName, -1) === '\\') {
                    continue;
                }
                if (
                    strpos($entryName, '__MACOSX/') !== false ||
                    basename($entryName) === '.DS_Store' ||
                    basename($entryName) === 'Thumbs.db'
                ) {
                    continue;
                }

                // Proteksi ZIP Slip: tolak null byte, traversal '..', drive letter, atau path absolut
                if (
                    strpos($entryName, "\0") !== false ||
                    strpos($entryName, '..') !== false ||
                    preg_match('#^(/|\\\\|[A-Za-z]:)#', $entryName)
                ) {
                    $skipped[] = $entryName . ' (Ditolak: indikasi path traversal / ZIP Slip)';
                    continue;
                }

                // Cek symlink di atribut eksternal Unix (0120000 << 16)
                if (isset($stat['external_attributes'])) {
                    $mode = ($stat['external_attributes'] >> 16) & 0xF000;
                    if ($mode === 0xA000) {
                        $skipped[] = $entryName . ' (Ditolak: symlink tidak diizinkan)';
                        continue;
                    }
                }

                $processedFiles++;
                if ($processedFiles > self::MAX_BATCH_FILES) {
                    $skipped[] = $entryName . ' (Ditolak: melebihi batas ' . self::MAX_BATCH_FILES . ' file per batch)';
                    break;
                }

                $uncompSize = (int) ($stat['size'] ?? 0);
                if ($uncompSize > self::MAX_FILE_SIZE_BYTES) {
                    $skipped[] = $entryName . ' (Ditolak: ukuran > 15 MB)';
                    continue;
                }
                $totalUncompressed += $uncompSize;
                if ($totalUncompressed > self::MAX_ZIP_UNCOMPRESSED_BYTES) {
                    $skipped[] = $entryName . ' (Ditolak: total ukuran ekstrak melebihi 100 MB)';
                    break;
                }

                $normEntry = str_replace('\\', '/', $entryName);
                $safeFlatTemp = $realExtractRoot . DIRECTORY_SEPARATOR . 'item_' . $i . '_' . preg_replace('/[^A-Za-z0-9._-]/', '_', basename($normEntry));

                // Verifikasi realpath masih di dalam tempExtractRoot
                $parentReal = realpath(dirname($safeFlatTemp));
                if ($parentReal === false || strpos($parentReal, $realExtractRoot) !== 0) {
                    $skipped[] = $entryName . ' (Ditolak: jalur ekstraksi tidak valid)';
                    continue;
                }

                $stream = $zip->getStream($entryName);
                if (!$stream) {
                    $skipped[] = $entryName . ' (Gagal membaca stream ZIP)';
                    continue;
                }
                $out = @fopen($safeFlatTemp, 'wb');
                if (!$out) {
                    fclose($stream);
                    $skipped[] = $entryName . ' (Gagal menulis file sementara)';
                    continue;
                }
                $written = 0;
                $exceeded = false;
                while (!feof($stream)) {
                    $chunk = fread($stream, 8192);
                    if ($chunk === false) {
                        break;
                    }
                    $written += strlen($chunk);
                    if ($written > self::MAX_FILE_SIZE_BYTES) {
                        $exceeded = true;
                        break;
                    }
                    fwrite($out, $chunk);
                }
                fclose($out);
                fclose($stream);

                if ($exceeded) {
                    @unlink($safeFlatTemp);
                    $skipped[] = $entryName . ' (Ditolak: ukuran aktual > 15 MB)';
                    continue;
                }

                [$targetFolder, $targetCategory] = self::mapPathToFolderAndCategory($pdo, $normEntry, $fallbackFolder, $fallbackCategory);
                $res = self::storeFile(
                    $pdo,
                    $idPengajuan,
                    $safeFlatTemp,
                    basename($normEntry),
                    $written,
                    $targetFolder,
                    $targetCategory,
                    $userId,
                    $userRole,
                    [
                        'is_uploaded_tmp' => false,
                        'relative_path' => $normEntry,
                        'audit_action' => 'UPLOAD_ZIP',
                    ]
                );
                @unlink($safeFlatTemp);

                if ($res['ok']) {
                    $imported[] = $res;
                } else {
                    $skipped[] = $entryName . ' (' . $res['message'] . ')';
                }
            }
        } finally {
            $zip->close();
            if (is_dir($tempExtractRoot)) {
                $files = @scandir($tempExtractRoot) ?: [];
                foreach ($files as $f) {
                    if ($f !== '.' && $f !== '..') {
                        @unlink($tempExtractRoot . DIRECTORY_SEPARATOR . $f);
                    }
                }
                @rmdir($tempExtractRoot);
            }
        }

        return [
            'ok' => true,
            'imported_count' => count($imported),
            'skipped_count' => count($skipped),
            'imported' => $imported,
            'skipped' => $skipped,
        ];
    }

    public static function logAudit(
        PDO $pdo,
        int $idPengajuan,
        ?int $idDokumen,
        ?string $groupId,
        string $actionType,
        string $detail,
        int $actorId,
        string $actorRole = ''
    ): void {
        try {
            $ip = $_SERVER['REMOTE_ADDR'] ?? null;
            $stmt = $pdo->prepare("
                INSERT INTO pengajuan_dokumen_audit
                (id_pengajuan, id_dokumen, document_group_id, action_type, detail, actor_id, actor_role, ip_address)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([$idPengajuan, $idDokumen, $groupId, $actionType, $detail, $actorId, $actorRole, $ip]);
        } catch (Throwable $e) {
            error_log('PengajuanDocumentService::logAudit: ' . $e->getMessage());
        }
    }

    /**
     * Ambil seluruh dokumen aktif (latest) pengajuan beserta riwayat versi.
     */
    public static function getPengajuanDocuments(PDO $pdo, int $idPengajuan): array
    {
        $stmt = $pdo->prepare("
            SELECT d.*, u.nama AS uploaded_by_name, u.role AS uploaded_by_role,
                   ur.nama AS revision_by_name
            FROM pengajuan_dokumen d
            LEFT JOIN users u ON d.uploaded_by = u.id_user
            LEFT JOIN users ur ON d.revision_requested_by = ur.id_user
            WHERE d.id_pengajuan = ? AND d.is_deleted = 0
            ORDER BY d.folder_type ASC, d.category_name ASC, d.created_at DESC, d.version_number DESC
        ");
        $stmt->execute([$idPengajuan]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $latestByFolder = [];
        foreach (array_keys(self::FOLDERS) as $f) {
            $latestByFolder[$f] = [];
        }
        $versionsByGroup = [];

        foreach ($rows as $row) {
            $gid = $row['document_group_id'];
            $versionsByGroup[$gid][] = $row;
            if ((int) $row['is_latest'] === 1) {
                $ft = $row['folder_type'];
                if (!isset($latestByFolder[$ft])) {
                    $latestByFolder[$ft] = [];
                }
                $latestByFolder[$ft][] = $row;
            }
        }

        return [
            'by_folder' => $latestByFolder,
            'versions_by_group' => $versionsByGroup,
            'total_latest' => array_sum(array_map('count', $latestByFolder)),
        ];
    }

    /**
     * Ambil audit trail dokumen untuk suatu pengajuan.
     */
    public static function getAuditTrail(PDO $pdo, int $idPengajuan, int $limit = 50): array
    {
        $stmt = $pdo->prepare("
            SELECT a.*, u.nama AS actor_name
            FROM pengajuan_dokumen_audit a
            LEFT JOIN users u ON a.actor_id = u.id_user
            WHERE a.id_pengajuan = ?
            ORDER BY a.created_at DESC, a.id_audit DESC
            LIMIT " . max(1, (int) $limit)
        );
        $stmt->execute([$idPengajuan]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Baca preview MASTER Excel (.xlsx/.xls) untuk ditampilkan di halaman pemeriksaan atasan.
     */
    public static function readMasterExcelPreview(string $absPath, int $maxRowsPerSheet = 60): array
    {
        if (!is_file($absPath) || !is_readable($absPath)) {
            return ['ok' => false, 'message' => 'File MASTER Excel tidak ditemukan.'];
        }
        $ext = strtolower(pathinfo($absPath, PATHINFO_EXTENSION));
        if (!in_array($ext, ['xlsx', 'xls'], true)) {
            return ['ok' => false, 'message' => 'Format bukan Excel (.xlsx/.xls).'];
        }
        try {
            require_once __DIR__ . '/SimpleXlsxReader.php';
            $reader = SimpleXlsxReader::openSpreadsheet($absPath);
            $sheetsData = [];
            foreach ($reader->getSheetNames() as $name) {
                $rawRows = $reader->readSheetRaw($name);
                $totalRows = count($rawRows);
                $sliced = array_slice($rawRows, 0, $maxRowsPerSheet, true);
                $maxCol = 0;
                foreach ($sliced as $r) {
                    if (is_array($r) && !empty($r)) {
                        $maxCol = max($maxCol, (int) max(array_keys($r)));
                    }
                }
                $denseRows = [];
                foreach ($sliced as $r) {
                    $rowArr = [];
                    for ($c = 1; $c <= $maxCol; $c++) {
                        $rowArr[] = $r[$c] ?? '';
                    }
                    $denseRows[] = $rowArr;
                }
                $sheetsData[] = [
                    'name' => $name,
                    'total_rows' => $totalRows,
                    'rows' => $denseRows,
                ];
            }
            return ['ok' => true, 'sheets' => $sheetsData];
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Gagal membaca Excel: ' . $e->getMessage()];
        }
    }
}
