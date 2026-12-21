<?php
if (isset($_SERVER['SCRIPT_FILENAME']) && @realpath((string) $_SERVER['SCRIPT_FILENAME']) === @realpath(__FILE__)) {
    http_response_code(403);
    exit;
}

require_once __DIR__ . '/AnalisisKreditImporter.php';
require_once __DIR__ . '/PerangkatDesaImporter.php';
require_once __DIR__ . '/PengajuanDocumentService.php';
require_once __DIR__ . '/../includes/functions.php';

/**
 * MasterExcelIdentifier
 *
 * Membaca ID pengajuan/nasabah dan metadata verifikasi secara otomatis dari file MASTER Excel,
 * serta melakukan validasi duplikasi, kepemilikan analis, dan status pengajuan di database.
 */
class MasterExcelIdentifier
{
    /**
     * Validasi format ID yang dibaca dari MASTER Excel.
     */
    public static function validateIdFormat(string $rawId): array
    {
        $id = trim($rawId);
        if ($id === '' || $id === '0' || $id === '-') {
            return [
                'ok' => false,
                'id' => '',
                'message' => 'ID Pengajuan / Nasabah ID kosong pada file MASTER Excel (periksa sheet MASTER NASABAH sel B8 / Nasabah ID).',
            ];
        }

        if (preg_match('/^(#|Err:|#VALUE!|#REF!|#N\/A)/i', $id)) {
            return [
                'ok' => false,
                'id' => '',
                'message' => 'ID pada file MASTER Excel mengandung error formula (' . $id . '). Perbaiki file Excel terlebih dahulu.',
            ];
        }

        if (strlen($id) < 3 || strlen($id) > 50 || !preg_match('/^[A-Za-z0-9._\/-]+$/', $id)) {
            return [
                'ok' => false,
                'id' => '',
                'message' => 'Format ID "' . $id . '" tidak valid. ID harus 3–50 karakter alfanumerik (contoh: 026451 atau KRD-2026-0001).',
            ];
        }

        return ['ok' => true, 'id' => $id, 'message' => 'OK'];
    }

    /**
     * Ekstrak ID & data identitas verifikasi dari file MASTER Excel (.xlsx / .xls).
     */
    public static function extractFromFile(string $filePath, string $originalName = ''): array
    {
        if (!is_file($filePath) || filesize($filePath) <= 0) {
            return ['ok' => false, 'message' => 'File MASTER Excel tidak ditemukan atau kosong.'];
        }

        try {
            $importer = new AnalisisKreditImporter($filePath);
            $parsed = $importer->parse();
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'message' => 'Gagal membaca file MASTER Excel: ' . $e->getMessage(),
            ];
        }

        $nasabah = $parsed['nasabah'] ?? [];
        $pinjaman = $parsed['pinjaman'] ?? [];

        $nik = preg_replace('/[^\d]/', '', (string) ($nasabah['nik'] ?? ''));
        $rawId = trim((string) ($nasabah['id_nasabah'] ?? ''));
        $idSource = 'MASTER NASABAH / DATA AWAL NASABAH';
        $idCheck = self::validateIdFormat($rawId);

        // Fallback: jika Nasabah ID kosong, gunakan NO KTP (NIK) dari sheet DATA AWAL NASABAH
        if (!$idCheck['ok'] && $nik !== '' && $nik !== '0') {
            $nikCheck = self::validateIdFormat($nik);
            if ($nikCheck['ok']) {
                $idCheck = $nikCheck;
                $idSource = 'NO KTP (DATA AWAL NASABAH)';
            }
        }

        if (!$idCheck['ok']) {
            return [
                'ok' => false,
                'message' => 'ID Pengajuan / Nasabah ID maupun NO KTP pada sheet DATA AWAL NASABAH kosong atau tidak valid. Lengkapi data pada sheet DATA AWAL NASABAH terlebih dahulu.',
            ];
        }

        $namaDebitur = trim((string) ($nasabah['nama_debitur'] ?? ''));
        if ($namaDebitur === '' || $namaDebitur === '0') {
            return [
                'ok' => false,
                'message' => 'Nama debitur pada sheet DATA AWAL NASABAH kosong atau belum diisi.',
            ];
        }

        $plafond = SimpleXlsxReader::parseCurrencyValue($pinjaman['plafon_pengajuan'] ?? 0);
        $jenisKredit = trim((string) ($pinjaman['jenis_pinjaman'] ?? ($pinjaman['jenis_kredit'] ?? '')));
        if ($jenisKredit === '') {
            $jenisKredit = 'KREDIT UMUM';
        }
        $namaAnalis = trim((string) ($nasabah['nama_analis'] ?? ''));

        return [
            'ok' => true,
            'master_id' => $idCheck['id'],
            'id_source' => $idSource,
            'nama_debitur' => strtoupper($namaDebitur),
            'nik' => $nik,
            'plafond' => (float) $plafond,
            'jenis_kredit' => strtoupper($jenisKredit),
            'nama_analis' => $namaAnalis !== '' ? $namaAnalis : '-',
            'nama_file_master' => $originalName !== '' ? basename($originalName) : basename($filePath),
            'jenis_template' => 'UMUM',
            'parsed_data' => $parsed,
        ];
    }

    /**
     * Ekstrak ID & data identitas verifikasi khusus file MASTER Excel Perangkat Desa / PPPK.
     */
    public static function extractFromPerangkatDesaFile(string $filePath, string $originalName = ''): array
    {
        if (!is_file($filePath) || filesize($filePath) <= 0) {
            return ['ok' => false, 'message' => 'File MASTER Excel Perangkat Desa/PPPK tidak ditemukan atau kosong.'];
        }

        try {
            $importer = new PerangkatDesaImporter($filePath);
            $parsed = $importer->parse();
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'message' => 'Gagal membaca file MASTER Excel Perangkat Desa/PPPK: ' . $e->getMessage(),
            ];
        }

        $nasabah = $parsed['nasabah'] ?? [];
        $pinjaman = $parsed['pinjaman'] ?? [];
        $komite = $parsed['catatan_komite'] ?? [];

        if (empty($komite['found_sheet'])) {
            return [
                'ok' => false,
                'message' => 'Sheet CATATAN KOMITE tidak ditemukan pada file Excel Perangkat Desa/PPPK.',
            ];
        }

        $nik = preg_replace('/[^\d]/', '', (string) ($nasabah['nik'] ?? ''));
        $rawId = trim((string) ($nasabah['id_nasabah'] ?? ''));
        $idSource = 'MASTER NASABAH / DATA AWAL NASABAH';
        $idCheck = self::validateIdFormat($rawId);

        if (!$idCheck['ok'] && $nik !== '' && $nik !== '0') {
            $nikCheck = self::validateIdFormat($nik);
            if ($nikCheck['ok']) {
                $idCheck = $nikCheck;
                $idSource = 'NO KTP (DATA AWAL NASABAH)';
            }
        }

        $namaDebitur = trim((string) ($nasabah['nama_debitur'] ?? ''));
        if ($namaDebitur === '' || $namaDebitur === '0') {
            return [
                'ok' => false,
                'message' => 'Nama debitur pada file Excel Perangkat Desa/PPPK kosong atau belum diisi.',
            ];
        }

        // Fallback ID jika tidak ada Nasabah ID maupun NIK: gunakan slug nama + plafon
        if (!$idCheck['ok']) {
            $fallbackId = 'PD-' . substr(strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $namaDebitur)), 0, 12);
            if (strlen($fallbackId) >= 4) {
                $idCheck = ['ok' => true, 'id' => $fallbackId, 'message' => 'OK'];
                $idSource = 'AUTO (NAMA DEBITUR)';
            } else {
                return [
                    'ok' => false,
                    'message' => 'ID Pengajuan / Nasabah ID maupun NO KTP pada file Excel Perangkat Desa/PPPK kosong atau tidak valid.',
                ];
            }
        }

        $plafond = SimpleXlsxReader::parseCurrencyValue($pinjaman['plafon_pengajuan'] ?? 0);
        $jenisKredit = trim((string) ($pinjaman['jenis_pinjaman'] ?? 'KREDIT PERANGKAT DESA / PPPK'));
        $namaAnalis = trim((string) ($nasabah['nama_analis'] ?? ''));

        return [
            'ok' => true,
            'master_id' => $idCheck['id'],
            'id_source' => $idSource,
            'nama_debitur' => strtoupper($namaDebitur),
            'nik' => $nik,
            'plafond' => (float) $plafond,
            'jenis_kredit' => strtoupper($jenisKredit),
            'nama_analis' => $namaAnalis !== '' ? $namaAnalis : '-',
            'nama_file_master' => $originalName !== '' ? basename($originalName) : basename($filePath),
            'jenis_template' => 'PERANGKAT_DESA',
            'sisa_gaji' => (float) ($komite['sisa_gaji'] ?? 0),
            'angsuran_perbulan' => (float) ($komite['angsuran_perbulan'] ?? 0),
            'parsed_data' => $parsed,
        ];
    }

    /**
     * Periksa apakah ID sudah ada di database, validasi kepemilikan analis & status pengajuan.
     */
    public static function checkDatabaseMatch(PDO $pdo, string $masterId, int $userId, string $userRole): array
    {
        $stmt = $pdo->prepare("
            SELECT pk.*, u.nama AS nama_user_input
            FROM pengajuan_kredit pk
            LEFT JOIN users u ON u.id_user = pk.input_by
            WHERE pk.id_nasabah = ? OR pk.nomor_pengajuan = ?
            ORDER BY pk.id_pengajuan DESC
            LIMIT 1
        ");
        $stmt->execute([$masterId, $masterId]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$existing) {
            return [
                'found' => false,
                'allowed' => true,
                'mode' => 'new',
                'message' => "ID {$masterId} belum ada di database. Pengajuan baru akan dibuat otomatis saat upload disimpan.",
                'pengajuan' => null,
                'existing_docs' => ['total_docs' => 0, 'master_doc' => null],
            ];
        }

        $idPengajuan = (int) $existing['id_pengajuan'];
        $isOwner = ($userRole === 'Superadmin' || (int) ($existing['input_by'] ?? 0) === $userId);
        if (!$isOwner) {
            $ownerName = trim((string) ($existing['nama_user_input'] ?? 'Analis lain'));
            return [
                'found' => true,
                'allowed' => false,
                'mode' => 'conflict_owner',
                'message' => "ID {$masterId} sudah digunakan oleh pengajuan #{$idPengajuan} milik {$ownerName}. Proses dihentikan untuk mencegah duplikasi atau penimpaan data analis lain.",
                'pengajuan' => $existing,
                'existing_docs' => ['total_docs' => 0, 'master_doc' => null],
            ];
        }

        $canEdit = canEditPengajuan($existing);
        $statusLabel = getStatusLabel($existing['status_pengajuan'] ?? 'draft');
        if (!$canEdit) {
            return [
                'found' => true,
                'allowed' => false,
                'mode' => 'conflict_status',
                'message' => "ID {$masterId} sudah terdaftar pada pengajuan #{$idPengajuan} dengan status '{$statusLabel}' sehingga terkunci dan tidak dapat diunggah ulang.",
                'pengajuan' => $existing,
                'existing_docs' => ['total_docs' => 0, 'master_doc' => null],
            ];
        }

        $kelengkapan = checkKelengkapanPengajuanUntukKirim($pdo, $idPengajuan);
        $st = strtolower((string) ($existing['status_pengajuan'] ?? 'draft'));
        $mode = in_array($st, ['revisi', 'ditolak'], true) ? 'revision' : 'reupload';
        $modeText = $mode === 'revision'
            ? "Pengajuan #{$idPengajuan} berstatus '{$statusLabel}'. Upload akan disimpan sebagai versi revisi baru pada ID yang sama (versi lama tetap tersimpan)."
            : "Pengajuan #{$idPengajuan} sudah ada (status '{$statusLabel}'). Upload akan ditambahkan/diperbarui sebagai versi baru pada paket yang sama tanpa membuat pengajuan duplikat.";

        return [
            'found' => true,
            'allowed' => true,
            'mode' => $mode,
            'message' => $modeText,
            'pengajuan' => $existing,
            'existing_docs' => [
                'total_docs' => (int) ($kelengkapan['total_docs'] ?? 0),
                'master_doc' => $kelengkapan['master_doc'] ?? null,
            ],
        ];
    }
}
