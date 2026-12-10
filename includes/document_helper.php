<?php
if (isset($_SERVER['SCRIPT_FILENAME']) && @realpath((string) $_SERVER['SCRIPT_FILENAME']) === @realpath(__FILE__)) {
    http_response_code(403);
    exit;
}

/**
 * Resolver & auditor dokumen/foto pengajuan kredit (Single Source of Truth untuk detail.php & print.php).
 */

if (!function_exists('resolveUploadFileEntry')) {
    /**
     * Resolusi path file unggahan secara aman dan konsisten terhadap struktur folder proyek.
     *
     * @return array{filename:string,url_rel:string,abs_path:string,exists:bool,ext:string,is_image:bool,is_pdf:bool,label:string}|null
     */
    function resolveUploadFileEntry(string $rawName, string $label = '', ?string $rootDir = null): ?array
    {
        $clean = trim($rawName);
        if ($clean === '' || $clean === '-') {
            return null;
        }

        // Normalisasi separator & hapus prefix ./ atau /
        $clean = str_replace('\\', '/', $clean);
        $clean = preg_replace('#^\./+#', '', $clean);
        $clean = ltrim((string) $clean, '/');

        // Hindari path traversal
        if (strpos($clean, '..') !== false) {
            return null;
        }

        $root = $rootDir ? rtrim(str_replace('\\', '/', $rootDir), '/') : str_replace('\\', '/', dirname(__DIR__));
        $baseName = basename($clean);
        $ext = strtolower(pathinfo($baseName, PATHINFO_EXTENSION));
        $isImage = in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'], true);
        $isPdf = ($ext === 'pdf');

        // Urutan kandidat lokasi file fisik di server
        $candidates = [];
        if (strpos($clean, 'assets/uploads/') === 0) {
            $candidates[] = $clean;
        } elseif (strpos($clean, 'uploads/') === 0) {
            $candidates[] = 'assets/' . $clean;
            $candidates[] = $clean;
        } else {
            $candidates[] = 'assets/uploads/' . $clean;
            $candidates[] = 'assets/uploads/' . $baseName;
            $candidates[] = 'assets/uploads/kepatuhan/' . $baseName;
            $candidates[] = 'assets/uploads/agunan/' . $baseName;
            $candidates[] = 'analis/' . $baseName;
            $candidates[] = $baseName;
        }

        $resolvedRel = 'assets/uploads/' . $baseName;
        $resolvedAbs = $root . '/' . $resolvedRel;
        $exists = false;

        foreach ($candidates as $relCand) {
            $absCand = $root . '/' . $relCand;
            if (is_file($absCand) && is_readable($absCand)) {
                $resolvedRel = $relCand;
                $resolvedAbs = $absCand;
                $exists = true;
                break;
            }
        }

        return [
            'filename' => $baseName,
            'url_rel' => $resolvedRel,
            'abs_path' => $resolvedAbs,
            'exists' => $exists,
            'ext' => $ext,
            'is_image' => $isImage,
            'is_pdf' => $isPdf,
            'label' => $label !== '' ? $label : $baseName,
        ];
    }
}

if (!function_exists('extractDocumentListFromField')) {
    /**
     * Pecah kolom pipe-delimited ('a.jpg|b.pdf') atau single string menjadi daftar entry dokumen ter-resolusi.
     *
     * @return array<int, array<string, mixed>>
     */
    function extractDocumentListFromField(?string $rawField, string $label = '', ?string $rootDir = null): array
    {
        if ($rawField === null || trim($rawField) === '') {
            return [];
        }
        $parts = preg_split('/\s*\|\s*/', trim($rawField)) ?: [];
        $items = [];
        foreach ($parts as $part) {
            $entry = resolveUploadFileEntry((string) $part, $label, $rootDir);
            if ($entry !== null) {
                $items[] = $entry;
            }
        }
        return $items;
    }
}

if (!function_exists('getPengajuanDokumenBundle')) {
    /**
     * Kumpulkan seluruh foto & dokumen pengajuan kredit sesuai ID pengajuan.
     *
     * @param array<string, mixed> $data
     * @param array<int, array<string, mixed>> $jaminan_tanah
     * @param array<int, array<string, mixed>> $jaminan_kendaraan
     * @param array<int, array<string, mixed>> $jaminan_emas
     * @param array<int, array<string, mixed>> $agunan_foto_all
     * @return array<string, mixed>
     */
    function getPengajuanDokumenBundle(
        array $data,
        array $jaminan_tanah = [],
        array $jaminan_kendaraan = [],
        array $jaminan_emas = [],
        array $agunan_foto_all = [],
        ?string $rootDir = null
    ): array {
        $dedupe = static function (array $list): array {
            $seen = [];
            $out = [];
            foreach ($list as $item) {
                $key = strtolower((string) ($item['url_rel'] ?? $item['filename'] ?? ''));
                if ($key === '' || isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $out[] = $item;
            }
            return $out;
        };

        // 1. Data Pendukung Usaha & Pemohon (KTP/KK/SK/Neraca/Lainnya)
        $pendukung = array_merge(
            extractDocumentListFromField($data['file_pendukung'] ?? null, 'Dokumen Pemohon / KTP / KK', $rootDir),
            extractDocumentListFromField($data['file_sk_pppk'] ?? null, 'Dokumen SK / Pegawai', $rootDir),
            extractDocumentListFromField($data['file_pendukung_neraca'] ?? null, 'Lampiran Neraca', $rootDir),
            extractDocumentListFromField($data['foto_data_pendukung'] ?? null, 'Data Pendukung Tambahan', $rootDir)
        );
        $pendukung = $dedupe($pendukung);

        // 2. Dokumen Jaminan (Scan Sertifikat / BPKB / Polis / Agunan)
        $dokJaminan = extractDocumentListFromField($data['file_jaminan'] ?? null, 'Scan Dokumen Jaminan', $rootDir);
        foreach ($jaminan_tanah as $idx => $jt) {
            if (!empty($jt['file_jaminan'])) {
                $lbl = 'Scan Tanah/Bangunan #' . ($idx + 1) . (!empty($jt['nomor_surat']) ? ' (' . $jt['nomor_surat'] . ')' : '');
                $dokJaminan = array_merge($dokJaminan, extractDocumentListFromField($jt['file_jaminan'], $lbl, $rootDir));
            }
        }
        foreach ($jaminan_kendaraan as $idx => $jk) {
            if (!empty($jk['file_jaminan'])) {
                $lbl = 'Scan BPKB/STNK #' . ($idx + 1) . (!empty($jk['no_polisi']) ? ' (' . $jk['no_polisi'] . ')' : '');
                $dokJaminan = array_merge($dokJaminan, extractDocumentListFromField($jk['file_jaminan'], $lbl, $rootDir));
            }
        }
        foreach ($jaminan_emas as $idx => $je) {
            if (!empty($je['file_jaminan'])) {
                $dokJaminan = array_merge($dokJaminan, extractDocumentListFromField($je['file_jaminan'], 'Dokumen Emas #' . ($idx + 1), $rootDir));
            }
        }
        $dokJaminan = $dedupe($dokJaminan);

        // 3. Foto Rumah / Agunan (Legacy + Per-Agunan + Tabel agunan_foto)
        $fotoAgunan = [];
        foreach ($agunan_foto_all as $af) {
            $lblParts = [];
            if (!empty($af['tipe_jaminan'])) {
                $lblParts[] = ucwords(str_replace('_', ' ', (string) $af['tipe_jaminan']));
            }
            if (!empty($af['agunan_desc'])) {
                $lblParts[] = (string) $af['agunan_desc'];
            }
            if (!empty($af['keterangan'])) {
                $lblParts[] = (string) $af['keterangan'];
            }
            $lbl = !empty($lblParts) ? implode(' - ', $lblParts) : 'Foto Agunan';
            $entry = resolveUploadFileEntry((string) ($af['nama_file'] ?? ''), $lbl, $rootDir);
            if ($entry !== null) {
                $entry['id_foto'] = (int) ($af['id'] ?? 0);
                $entry['created_at'] = $af['created_at'] ?? null;
                $fotoAgunan[] = $entry;
            }
        }
        $fotoAgunan = array_merge(
            $fotoAgunan,
            extractDocumentListFromField($data['foto_rumah'] ?? null, 'Foto Rumah / Agunan Utama', $rootDir)
        );
        foreach ($jaminan_tanah as $idx => $jt) {
            if (!empty($jt['foto_rumah'])) {
                $lbl = 'Foto Tanah/Bangunan #' . ($idx + 1);
                $fotoAgunan = array_merge($fotoAgunan, extractDocumentListFromField($jt['foto_rumah'], $lbl, $rootDir));
            }
        }
        foreach ($jaminan_kendaraan as $idx => $jk) {
            if (!empty($jk['foto_rumah'])) {
                $lbl = 'Foto Kendaraan #' . ($idx + 1);
                $fotoAgunan = array_merge($fotoAgunan, extractDocumentListFromField($jk['foto_rumah'], $lbl, $rootDir));
            }
        }
        $fotoAgunan = $dedupe($fotoAgunan);

        // 4. Foto Usaha
        $fotoUsaha = $dedupe(extractDocumentListFromField($data['foto_usaha'] ?? null, 'Foto Lokasi / Aktivitas Usaha', $rootDir));

        $totalAll = count($pendukung) + count($dokJaminan) + count($fotoAgunan) + count($fotoUsaha);
        $missingCount = 0;
        foreach ([$pendukung, $dokJaminan, $fotoAgunan, $fotoUsaha] as $grp) {
            foreach ($grp as $it) {
                if (empty($it['exists'])) {
                    $missingCount++;
                }
            }
        }

        return [
            'pendukung_usaha' => $pendukung,
            'dokumen_jaminan' => $dokJaminan,
            'foto_rumah_agunan' => $fotoAgunan,
            'foto_usaha' => $fotoUsaha,
            'total_count' => $totalAll,
            'missing_count' => $missingCount,
        ];
    }
}
