<?php
require_once __DIR__ . '/SimpleXlsxReader.php';
require_once __DIR__ . '/SimpleXlsReader.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/credit_helper.php';

/**
 * PerangkatDesaImporter
 *
 * Jalur pembacaan & penyimpanan Excel khusus untuk Master Perangkat Desa / PPPK.
 * Terpisah sepenuhnya dari AnalisisKreditImporter (UMUM).
 *
 * Dasar perhitungan:
 * - Repayment Capacity mengambil Sisa Gaji dari sheet CATATAN KOMITE.
 * - Angsuran mengambil Angsuran Perbulan dari sheet CATATAN KOMITE.
 */
class PerangkatDesaImporter
{
    private $reader = null;
    private $filePath;

    public function __construct(?string $filePath = null)
    {
        $this->filePath = $filePath;
        if ($filePath !== null && $filePath !== '') {
            $this->reader = SimpleXlsxReader::openSpreadsheet($filePath);
        }
    }

    /**
     * Ekstrak data CATATAN KOMITE langsung dari file Excel Perangkat Desa/PPPK.
     */
    public static function extractCatatanKomiteFromFile(string $filePath): array
    {
        if ($filePath === '' || !is_file($filePath)) {
            return [
                'found_sheet' => false,
                'sheet_name' => '',
                'sisa_gaji' => 0.0,
                'sisa_gaji_found' => false,
                'angsuran_perbulan' => 0.0,
                'angsuran_found' => false,
                'sistem_angsuran' => '',
            ];
        }

        try {
            $imp = new self($filePath);
            return $imp->extractCatatanKomite();
        } catch (Throwable $e) {
            return [
                'found_sheet' => false,
                'sheet_name' => '',
                'sisa_gaji' => 0.0,
                'sisa_gaji_found' => false,
                'angsuran_perbulan' => 0.0,
                'angsuran_found' => false,
                'sistem_angsuran' => '',
            ];
        }
    }

    /**
     * Parse seluruh workbook Excel Master Perangkat Desa / PPPK.
     */
    public function parse(): array
    {
        if (!$this->reader) {
            throw new Exception("Tidak ada file Excel Perangkat Desa/PPPK yang dimuat.");
        }

        $komite = $this->extractCatatanKomite();
        $rawAwal = $this->reader->hasSheet('DATA AWAL NASABAH') ? $this->reader->readSheetRaw('DATA AWAL NASABAH') : [];
        $rawMaster = $this->reader->hasSheet('MASTER NASABAH') ? $this->reader->readSheetRaw('MASTER NASABAH') : [];
        $rawAnalisis = $this->reader->hasSheet('ANALISIS') ? $this->reader->readSheetRaw('ANALISIS') : [];
        $raw6C = $this->reader->hasSheet('6 C') ? $this->reader->readSheetRaw('6 C') : [];
        $rawScore = $this->reader->hasSheet('SCORE') ? $this->reader->readSheetRaw('SCORE') : [];
        $rawCddTdk = $this->reader->hasSheet('CDD TDK SDRHN') ? $this->reader->readSheetRaw('CDD TDK SDRHN') : [];
        $rawCddSdr = $this->reader->hasSheet('CDD SDHRN') ? $this->reader->readSheetRaw('CDD SDHRN') : [];

        $masterInfo = $this->extractMasterNasabah($rawMaster);
        $awal = $this->extractDataAwalNasabah($rawAwal);
        $analisis = $this->extractAnalisisPegawai($rawAnalisis);
        $score6C = $this->extract6CAndScore($raw6C, $rawScore);
        $cdd = $this->extractCddSheet($rawCddTdk, $rawCddSdr, $masterInfo);

        $namaDebitur = trim((string) ($awal['nama_debitur'] ?: ($masterInfo['nama'] ?: ($komite['nama_debitur'] ?: ($analisis['nama_debitur'] ?? '')))));
        $nik = preg_replace('/[^\d]/', '', (string) ($awal['nik'] ?: ($masterInfo['nik'] ?: ($cdd['nik'] ?? ''))));
        $idNasabah = trim((string) ($awal['id_pengajuan_awal'] ?: ($masterInfo['id_nasabah'] ?? '')));
        $tglAnalisa = $awal['tanggal_analisa'] ?: ($komite['tanggal'] ?: ($score6C['tanggal'] ?? date('Y-m-d')));
        $tglLahir = $awal['tanggal_lahir'] ?: ($masterInfo['tanggal_lahir'] ?? '');
        $noHp = $this->normalizePhone($awal['no_hp'] ?: ($masterInfo['no_hp'] ?? ($analisis['no_hp'] ?? '')));
        $alamatKtp = $awal['alamat_ktp'] ?: ($komite['alamat'] ?: ($masterInfo['alamat'] ?? ($analisis['alamat_sekarang'] ?? '')));
        $alamatDomisili = $awal['alamat_domisili'] ?: $alamatKtp;

        $pekerjaanText = trim((string) ($komite['jenis_pekerjaan'] ?: ($awal['pekerjaan'] ?: ($masterInfo['pekerjaan'] ?: ($analisis['pekerjaan'] ?? 'PERANGKAT DESA')))));
        $jenisPinjaman = trim((string) ($awal['jenis_pinjaman'] ?: ($komite['jenis_pinjaman'] ?: 'KREDIT PERANGKAT DESA / PPPK')));
        $tujuan = trim((string) ($komite['tujuan_penggunaan'] ?: ($awal['tujuan_pinjaman'] ?: ($analisis['tujuan_pinjaman'] ?? 'KONSUMTIF / SERBAGUNA'))));

        // Deteksi kategori pppk vs perangkat_desa mengikuti identitas pada MASTER Excel (jenis_pinjaman & sheet CATATAN KOMITE),
        // bukan dari asumsi nama pekerjaan semata.
        $excelKategoriHint = strtoupper($jenisPinjaman . ' ' . ($komite['sheet_name'] ?? ''));
        if (strpos($excelKategoriHint, 'PPPK') !== false || strpos($excelKategoriHint, 'P3K') !== false) {
            $jenisPekerjaanForm = 'pppk';
        } elseif (strpos($excelKategoriHint, 'PERANGKAT') !== false || strpos($excelKategoriHint, 'DESA') !== false) {
            $jenisPekerjaanForm = 'perangkat_desa';
        } else {
            $fallbackHint = strtoupper($pekerjaanText . ' ' . basename((string) $this->filePath));
            $jenisPekerjaanForm = (strpos($fallbackHint, 'PPPK') !== false || strpos($fallbackHint, 'P3K') !== false)
                ? 'pppk'
                : 'perangkat_desa';
        }

        $plafon = (float) ($komite['plafon'] > 0 ? $komite['plafon'] : (($awal['plafon'] ?? 0) ?: (($analisis['plafon'] ?? 0) ?: ($score6C['plafon'] ?? 0))));
        $jw = (int) ($komite['jangka_waktu'] > 0 ? $komite['jangka_waktu'] : (($awal['jangka_waktu'] ?? 0) ?: (($analisis['jangka_waktu'] ?? 0) ?: ($score6C['jangka_waktu'] ?? 12))));
        if ($jw <= 0) {
            $jw = 12;
        }
        $sukuBunga = (float) ($komite['suku_bunga'] > 0 ? $komite['suku_bunga'] : (($awal['suku_bunga'] ?? 0) ?: (($analisis['suku_bunga'] ?? 0) ?: ($score6C['suku_bunga'] ?? 12.0))));
        if ($sukuBunga > 0 && $sukuBunga <= 1) {
            $sukuBunga *= 100;
        }

        $sistemAngsuran = normalizeSistemAngsuran(
            (string) ($komite['sistem_angsuran'] ?? ''),
            $jenisPinjaman,
            $tujuan
        );

        // DASAR PERHITUNGAN KHUSUS PERANGKAT DESA / PPPK:
        // 1. Repayment Capacity = Sisa Gaji dari CATATAN KOMITE
        // 2. Angsuran = Angsuran Perbulan dari CATATAN KOMITE
        $sisaGajiKomite = (float) ($komite['sisa_gaji'] ?? 0);
        $angsuranKomite = (float) ($komite['angsuran_perbulan'] ?? 0);

        $repaymentCapacity = max(0.0, round($sisaGajiKomite, 2));
        $angsuranFinal = $angsuranKomite > 0 ? round($angsuranKomite, 2) : 0.0;
        if ($angsuranFinal <= 0 && $plafon > 0) {
            $angsuranCalc = hitungAngsuranKredit($plafon, $sukuBunga, $jw, $sistemAngsuran);
            $angsuranFinal = (float) ($angsuranCalc['angsuran_bulanan'] ?? 0);
        }

        $gajiBersih = (float) ($komite['gaji_bersih'] > 0 ? $komite['gaji_bersih'] : ($analisis['gaji_bersih'] > 0 ? $analisis['gaji_bersih'] : ($masterInfo['penghasilan_per_bulan'] ?? 0)));
        if ($gajiBersih <= 0 && $repaymentCapacity > 0) {
            $gajiBersih = $repaymentCapacity;
        }
        $potonganLain = (float) ($komite['potongan'] > 0 ? $komite['potongan'] : ($analisis['potongan'] ?? 0));

        $statusKelayakan = 'TIDAK LAYAK';
        if ($angsuranFinal > 0) {
            $statusKelayakan = ($repaymentCapacity >= $angsuranFinal) ? 'LAYAK' : 'TIDAK LAYAK';
        } elseif ($repaymentCapacity > 0) {
            $statusKelayakan = 'LAYAK';
        }

        // Agunan opsional jika ada sheet agunan yang visible
        $agunanList = [];
        if ($this->reader->hasSheet('TANAH BANGUNAN') && !$this->reader->isSheetHidden('TANAH BANGUNAN')) {
            foreach ($this->extractTanahBangunan($this->reader->readSheetRaw('TANAH BANGUNAN'), $namaDebitur, $alamatKtp) as $ag) {
                $agunanList[] = $ag;
            }
        }
        if ($this->reader->hasSheet('KENDARAAN') && !$this->reader->isSheetHidden('KENDARAAN')) {
            foreach ($this->extractKendaraan($this->reader->readSheetRaw('KENDARAAN'), $namaDebitur, $alamatKtp) as $ag) {
                $agunanList[] = $ag;
            }
        }

        $totalTaksasi = 0.0;
        foreach ($agunanList as $ag) {
            $totalTaksasi += (float) ($ag['nilai_taksasi'] ?? 0);
        }

        $scoringEval = hitungScoring5CBankWonosobo([
            'character_score' => (int) ($score6C['character'] ?? 4),
            'capacity_score' => (int) ($score6C['capacity'] ?? ($repaymentCapacity >= $angsuranFinal ? 4 : 2)),
            'capital_score' => (int) ($score6C['capital'] ?? 3),
            'condition_score' => (int) ($score6C['condition'] ?? 4),
            'collateral_score' => (int) ($score6C['collateral'] ?? ($totalTaksasi > 0 ? 4 : 3)),
            'repayment_capacity' => $repaymentCapacity,
            'angsuran' => $angsuranFinal,
            'total_aktiva' => 0,
            'total_hutang' => 0,
            'nilai_taksasi_jaminan' => $totalTaksasi,
            'plafon' => $plafon,
        ]);

        $namaPasangan = ($awal['nama_pasangan'] ?? '') ?: (($analisis['nama_pasangan'] ?? '') ?: ($cdd['nama_ahli_waris'] ?? ''));
        $statusKawin = $masterInfo['status_perkawinan'] ?? ($namaPasangan !== '' ? 'menikah' : 'lajang');
        $jk = $masterInfo['jenis_kelamin'] ?? ($cdd['jenis_kelamin'] ?? 'L');
        $usiaInfo = hitungUsiaPadaTanggal($tglLahir, $tglAnalisa);

        $catatanKomiteText = trim((string) ($komite['catatan_text'] ?: ($score6C['catatan'] ?? '')));
        $rekomendasi = trim((string) ($komite['rekomendasi'] ?: ($score6C['rekomendasi'] ?? '')));
        if ($rekomendasi === '') {
            $rekomendasi = ($statusKelayakan === 'LAYAK') ? 'Layak Disetujui' : 'Perlu Pertimbangan / Tidak Layak';
        }

        $auditWarnings = [];
        if (!$komite['found_sheet']) {
            $auditWarnings[] = [
                'sheet' => 'CATATAN KOMITE',
                'kolom' => 'Sheet',
                'pesan' => 'Sheet CATATAN KOMITE tidak ditemukan pada file Excel Perangkat Desa/PPPK.',
            ];
        } else {
            if (!$komite['sisa_gaji_found']) {
                $auditWarnings[] = [
                    'sheet' => $komite['sheet_name'],
                    'kolom' => 'Sisa Gaji',
                    'pesan' => 'Label "Sisa Gaji" tidak ditemukan pada sheet ' . $komite['sheet_name'] . '.',
                ];
            }
            if (!$komite['angsuran_found']) {
                $auditWarnings[] = [
                    'sheet' => $komite['sheet_name'],
                    'kolom' => 'Angsuran Perbulan',
                    'pesan' => 'Label "Angsuran Perbulan" tidak ditemukan pada sheet ' . $komite['sheet_name'] . '.',
                ];
            }
        }

        return [
            'format' => 'perangkat_desa_komite',
            'jenis_template' => 'PERANGKAT_DESA',
            'audit_warnings' => $auditWarnings,
            'catatan_komite' => $komite,
            'nasabah' => [
                'tanggal_analisa' => $tglAnalisa,
                'id_nasabah' => $idNasabah,
                'cif' => trim((string) ($masterInfo['cif'] ?? '')),
                'nama_debitur' => $namaDebitur,
                'jenis_kelamin' => $jk,
                'tempat_lahir' => $awal['tempat_lahir'] ?: ($masterInfo['tempat_lahir'] ?? ''),
                'tanggal_lahir' => $tglLahir,
                'usia_label' => $usiaInfo['label_panjang'] ?? '',
                'nik' => $nik,
                'npwp' => $masterInfo['npwp'] ?? '',
                'nib' => '',
                'nama_ibu_kandung' => $awal['ibu_kandung'] ?: ($masterInfo['ibu_kandung'] ?? ''),
                'status_perkawinan' => $statusKawin,
                'jumlah_tanggungan' => (int) ($awal['jumlah_tanggungan'] ?? 0),
                'no_hp' => $noHp,
                'alamat_ktp' => $alamatKtp,
                'alamat_domisili' => $alamatDomisili,
                'dukuh' => $awal['dukuh'] ?? '',
                'desa' => $awal['desa'] ?: ($masterInfo['kelurahan'] ?? ''),
                'kecamatan' => $awal['kecamatan'] ?: ($masterInfo['kecamatan'] ?? ''),
                'kota_kabupaten' => $awal['kota_kabupaten'] ?: ($masterInfo['kabupaten'] ?? 'WONOSOBO'),
                'kode_pos' => $masterInfo['kode_pos'] ?? '',
                'profil_risiko' => $masterInfo['profil_risiko'] ?? '',
                'penghasilan_profil' => $gajiBersih,
                'nama_analis' => $awal['nama_analis'] ?? '',
            ],
            'pekerjaan' => [
                'jenis_pekerjaan' => $pekerjaanText,
                'jenis_pekerjaan_form' => $jenisPekerjaanForm,
                'nama_instansi_usaha' => $awal['nama_instansi'] ?: ($jenisPekerjaanForm === 'pppk' ? 'INSTANSI PPPK' : 'PEMERINTAH DESA'),
                'alamat_pekerjaan' => $awal['alamat_pekerjaan'] ?: $alamatKtp,
                'alamat_instansi' => $awal['alamat_instansi'] ?: $alamatKtp,
                'telepon_kantor' => $awal['telepon_kantor'] ?? '',
                'departemen_bagian' => $awal['departemen_bagian'] ?? '',
                'jabatan' => $awal['jabatan'] ?: ($jenisPekerjaanForm === 'pppk' ? 'PPPK' : 'PERANGKAT DESA'),
                'no_sk' => $komite['no_sk'] ?? '',
                'penghasilan_per_bulan' => $gajiBersih,
                'nama_pasangan' => $namaPasangan,
                'tempat_lahir_pasangan' => $awal['tempat_lahir_pasangan'] ?? '',
                'tanggal_lahir_pasangan' => $awal['tanggal_lahir_pasangan'] ?? '',
                'pekerjaan_pasangan' => $awal['pekerjaan_pasangan'] ?: ($analisis['pekerjaan_pasangan'] ?? ''),
                'alamat_pekerjaan_pasangan' => $awal['alamat_pekerjaan_pasangan'] ?: ($analisis['alamat_pasangan'] ?? ''),
            ],
            'pinjaman' => [
                'jenis_pinjaman' => $jenisPinjaman,
                'jenis_penggunaan' => $awal['jenis_penggunaan'] ?? 'KONSUMTIF',
                'jenis_pengguna' => $awal['jenis_penggunaan'] ?? 'KONSUMTIF',
                'sektor_ekonomi' => $awal['sektor_ekonomi'] ?? '',
                'tujuan_pinjaman' => $tujuan,
                'plafon_pengajuan' => $plafon,
                'jangka_waktu_bulan' => $jw,
                'suku_bunga_tahunan' => $sukuBunga,
                'sistem_angsuran' => $sistemAngsuran,
                'pinjaman_ke' => (int) ($komite['pinjaman_ke'] > 0 ? $komite['pinjaman_ke'] : ($awal['pinjaman_ke'] ?: 1)),
                'angsuran_total_estimasi' => $angsuranFinal,
            ],
            'usaha' => [
                'nama_usaha' => ($jenisPekerjaanForm === 'pppk' ? 'PPPK' : 'PERANGKAT DESA') . (!empty($awal['jabatan']) ? ' - ' . $awal['jabatan'] : ''),
                'jenis_usaha' => $komite['no_sk'] ?? '',
                'bidang_usaha' => $komite['no_sk'] ?? '',
                'alamat_usaha' => $awal['alamat_instansi'] ?: $alamatKtp,
                'lama_usaha' => $awal['lama_usaha'] ?? '',
                'status_kepemilikan_usaha' => '',
                'omzet_per_bulan' => $gajiBersih,
                'pendapatan_lain' => 0.0,
                'harga_pokok_penjualan' => 0.0,
                'biaya_tenaga_kerja' => 0.0,
                'biaya_operasional_usaha' => 0.0,
                'biaya_sewa' => 0.0,
                'biaya_lainnya' => 0.0,
                'laba_bersih_usaha' => $repaymentCapacity,
            ],
            'keuangan' => [
                'gaji_bersih' => $gajiBersih,
                'sisa_gaji' => $sisaGajiKomite,
                'potongan_lain' => $potonganLain,
                'pengeluaran_rumah_tangga' => 0.0,
                'pengeluaran_listrik_air' => 0.0,
                'pengeluaran_sosial_lain' => 0.0,
                'pengeluaran_angsuran_bank' => $potonganLain,
                'pengeluaran_angsuran_bawon' => 0.0,
                'total_pengeluaran_rutin' => $potonganLain,
                'pendapatan_bersih' => $repaymentCapacity,
                'repayment_capacity' => $repaymentCapacity,
                'status_kelayakan' => $statusKelayakan,
            ],
            'agunan' => $agunanList,
            'analisis_6c' => [
                'character_score' => (int) ($score6C['character'] ?? 4),
                'capacity_score' => (int) ($score6C['capacity'] ?? ($repaymentCapacity >= $angsuranFinal ? 4 : 2)),
                'capital_score' => (int) ($score6C['capital'] ?? 3),
                'condition_score' => (int) ($score6C['condition'] ?? 4),
                'collateral_score' => (int) ($score6C['collateral'] ?? ($totalTaksasi > 0 ? 4 : 3)),
                'constraint_risk_score' => 4,
                'total_score' => $scoringEval['weighted_score'] ?? 3.6,
                'rekomendasi' => $rekomendasi,
                'kesimpulan_6c' => $catatanKomiteText,
            ],
            'cdd' => $cdd,
            'catatan_analis' => [
                'hasil_survei' => $catatanKomiteText,
                'keterangan_tambahan' => 'Sumber Perhitungan: Catatan Komite (Sisa Gaji & Angsuran Perbulan)',
            ],
        ];
    }

    /**
     * Validasi data hasil parse Perangkat Desa / PPPK.
     */
    public function validate(array $data, ?PDO $pdo = null): array
    {
        $errors = [];
        $warnings = [];

        $nasabah = $data['nasabah'] ?? [];
        $pinjaman = $data['pinjaman'] ?? [];
        $komite = $data['catatan_komite'] ?? [];

        if (empty(trim((string) ($nasabah['nama_debitur'] ?? '')))) {
            $errors[] = [
                'sheet' => 'DATA AWAL / KOMITE',
                'kolom' => 'Nama Debitur',
                'pesan' => 'Nama Debitur wajib terisi di file Excel Perangkat Desa/PPPK.',
            ];
        }
        if ((float) ($pinjaman['plafon_pengajuan'] ?? 0) <= 0) {
            $errors[] = [
                'sheet' => 'CATATAN KOMITE / DATA AWAL',
                'kolom' => 'Plafon',
                'pesan' => 'Plafon pengajuan harus lebih dari 0.',
            ];
        }
        if (empty($komite['found_sheet'])) {
            $errors[] = [
                'sheet' => 'CATATAN KOMITE',
                'kolom' => 'Sheet',
                'pesan' => 'Sheet CATATAN KOMITE tidak ditemukan pada file Excel Perangkat Desa/PPPK.',
            ];
        } else {
            if (empty($komite['sisa_gaji_found'])) {
                $errors[] = [
                    'sheet' => $komite['sheet_name'] ?? 'CATATAN KOMITE',
                    'kolom' => 'Sisa Gaji',
                    'pesan' => 'Nilai "Sisa Gaji" tidak ditemukan di sheet ' . ($komite['sheet_name'] ?? 'CATATAN KOMITE') . '.',
                ];
            }
            if (empty($komite['angsuran_found'])) {
                $errors[] = [
                    'sheet' => $komite['sheet_name'] ?? 'CATATAN KOMITE',
                    'kolom' => 'Angsuran Perbulan',
                    'pesan' => 'Nilai "Angsuran Perbulan" tidak ditemukan di sheet ' . ($komite['sheet_name'] ?? 'CATATAN KOMITE') . '.',
                ];
            }
        }

        if (!empty($data['audit_warnings'])) {
            foreach ($data['audit_warnings'] as $aw) {
                $warnings[] = [
                    'sheet' => (string) ($aw['sheet'] ?? 'INFO'),
                    'kolom' => (string) ($aw['kolom'] ?? '-'),
                    'pesan' => (string) ($aw['pesan'] ?? ''),
                ];
            }
        }

        return [
            'is_valid' => count($errors) === 0,
            'error_count' => count($errors),
            'warning_count' => count($warnings),
            'errors' => $errors,
            'warnings' => $warnings,
        ];
    }

    /**
     * Simpan pengajuan Perangkat Desa / PPPK ke database dengan penanda jenis_template = 'PERANGKAT_DESA'.
     */
    public function saveToDatabase(PDO $pdo, array $parsedData, int $userId): int
    {
        $nasabah = $parsedData['nasabah'] ?? [];
        $pekerjaan = $parsedData['pekerjaan'] ?? [];
        $pinjaman = $parsedData['pinjaman'] ?? [];
        $usaha = $parsedData['usaha'] ?? [];
        $keuangan = $parsedData['keuangan'] ?? [];
        $agunanList = $parsedData['agunan'] ?? [];
        $c6 = $parsedData['analisis_6c'] ?? [];
        $catatan = $parsedData['catatan_analis'] ?? [];
        $komite = $parsedData['catatan_komite'] ?? [];

        $nik = preg_replace('/[^\d]/', '', (string) ($nasabah['nik'] ?? ''));
        $namaDebitur = strtoupper(trim((string) ($nasabah['nama_debitur'] ?? '')));
        $tglAnalisa = SimpleXlsxReader::parseDateValue($nasabah['tanggal_analisa'] ?? '') ?: date('Y-m-d');
        $tglLahir = SimpleXlsxReader::parseDateValue($nasabah['tanggal_lahir'] ?? '') ?: '1980-01-01';
        $tglLahirPasangan = SimpleXlsxReader::parseDateValue($pekerjaan['tanggal_lahir_pasangan'] ?? '');

        $statusKawin = strtolower(trim((string) ($nasabah['status_perkawinan'] ?? 'lajang')));
        if (!in_array($statusKawin, ['lajang', 'menikah', 'janda', 'duda'], true)) {
            $statusKawin = 'lajang';
        }

        $plafon = SimpleXlsxReader::parseCurrencyValue($pinjaman['plafon_pengajuan'] ?? 0);
        $jw = max(1, (int) ($pinjaman['jangka_waktu_bulan'] ?? 12));
        $sukuBunga = SimpleXlsxReader::parseCurrencyValue($pinjaman['suku_bunga_tahunan'] ?? 12.0);
        if ($sukuBunga > 0 && $sukuBunga <= 1) {
            $sukuBunga *= 100;
        }

        $sistemAngsuran = normalizeSistemAngsuran(
            (string) ($pinjaman['sistem_angsuran'] ?? 'FLAT'),
            (string) ($pinjaman['jenis_pinjaman'] ?? ''),
            (string) ($pinjaman['tujuan_pinjaman'] ?? '')
        );
        $jangkaTempo = (strpos($sistemAngsuran, 'TEMPO') !== false) ? 12 : 1;

        // Sumber utama: CATATAN KOMITE
        $repaymentCapacity = (float) ($komite['sisa_gaji'] ?? ($keuangan['repayment_capacity'] ?? 0));
        $angsuranDiajukan = (float) ($komite['angsuran_perbulan'] ?? ($pinjaman['angsuran_total_estimasi'] ?? 0));
        if ($angsuranDiajukan <= 0 && $plafon > 0) {
            $angsuranDiajukan = (float) (hitungAngsuranKredit($plafon, $sukuBunga, $jw, $sistemAngsuran, $jangkaTempo)['angsuran_bulanan'] ?? 0);
        }

        $statusKelayakan = ($angsuranDiajukan > 0)
            ? (($repaymentCapacity >= $angsuranDiajukan) ? 'LAYAK' : 'TIDAK LAYAK')
            : (($repaymentCapacity > 0) ? 'LAYAK' : 'TIDAK LAYAK');

        $jenisPekerjaanForm = in_array($pekerjaan['jenis_pekerjaan_form'] ?? '', ['pppk', 'perangkat_desa'], true)
            ? $pekerjaan['jenis_pekerjaan_form']
            : 'perangkat_desa';
        $pekerjaanText = strtoupper(trim((string) ($pekerjaan['jenis_pekerjaan'] ?? ($jenisPekerjaanForm === 'pppk' ? 'PPPK' : 'PERANGKAT DESA'))));
        $gajiBersih = (float) ($keuangan['gaji_bersih'] ?? $repaymentCapacity);
        $potonganLain = (float) ($keuangan['potongan_lain'] ?? 0);

        $jenisKredit = $jenisPekerjaanForm === 'pppk' ? 'KREDIT PPPK' : 'KREDIT PERANGKAT DESA';
        $jenisJaminanUtama = 'sk_pengangkatan';
        if (!empty($agunanList)) {
            $firstType = strtolower(trim((string) ($agunanList[0]['jenis_agunan'] ?? '')));
            if (in_array($firstType, ['tanah_bangunan', 'kendaraan', 'cashcolateral', 'emas'], true)) {
                $jenisJaminanUtama = $firstType;
            }
        }

        $noteLines = array_filter([
            trim((string) ($catatan['hasil_survei'] ?? '')),
            trim((string) ($c6['kesimpulan_6c'] ?? '')),
        ]);
        $noteAnalis = implode("\n", array_unique($noteLines));

        $colsPengajuan = $this->getTableColumns($pdo, 'pengajuan_kredit');

        $pdo->beginTransaction();
        try {
            $pkData = [
                'nama_debitur' => $namaDebitur,
                'nik' => $nik,
                'npwp' => trim((string) ($nasabah['npwp'] ?? '')),
                'nib' => '',
                'tempat_lahir' => strtoupper(trim((string) ($nasabah['tempat_lahir'] ?? ''))),
                'tanggal_lahir' => $tglLahir,
                'nama_ibu_kandung' => strtoupper(trim((string) ($nasabah['nama_ibu_kandung'] ?? ''))),
                'status_perkawinan' => $statusKawin,
                'nama_pasangan' => strtoupper(trim((string) ($pekerjaan['nama_pasangan'] ?? ''))),
                'tempat_lahir_pasangan' => strtoupper(trim((string) ($pekerjaan['tempat_lahir_pasangan'] ?? ''))),
                'tanggal_lahir_pasangan' => $tglLahirPasangan ?: null,
                'pekerjaan_pasangan' => strtoupper(trim((string) ($pekerjaan['pekerjaan_pasangan'] ?? ''))),
                'alamat_pekerjaan_pasangan' => strtoupper(trim((string) ($pekerjaan['alamat_pekerjaan_pasangan'] ?? ''))),
                'jumlah_tanggungan' => (int) ($nasabah['jumlah_tanggungan'] ?? 0),
                'no_hp' => $this->normalizePhone($nasabah['no_hp'] ?? ''),
                'alamat_ktp' => strtoupper(trim((string) ($nasabah['alamat_ktp'] ?? ''))),
                'alamat_domisili' => strtoupper(trim((string) ($nasabah['alamat_domisili'] ?? $nasabah['alamat_ktp'] ?? ''))),
                'dukuh' => strtoupper(trim((string) ($nasabah['dukuh'] ?? ''))),
                'desa' => strtoupper(trim((string) ($nasabah['desa'] ?? ''))),
                'kecamatan' => strtoupper(trim((string) ($nasabah['kecamatan'] ?? ''))),
                'kota_kabupaten' => strtoupper(trim((string) ($nasabah['kota_kabupaten'] ?? 'WONOSOBO'))),
                'pekerjaan' => $pekerjaanText,
                'jenis_pekerjaan' => $jenisPekerjaanForm,
                'jenis_template' => 'PERANGKAT_DESA',
                'id_nasabah' => trim((string) ($nasabah['id_nasabah'] ?? '')),
                'cif' => trim((string) ($nasabah['cif'] ?? '')),
                'jenis_kelamin' => strtoupper(trim((string) ($nasabah['jenis_kelamin'] ?? ''))),
                'kode_pos' => trim((string) ($nasabah['kode_pos'] ?? '')),
                'profil_risiko' => strtoupper(trim((string) ($nasabah['profil_risiko'] ?? ''))),
                'penghasilan_profil' => $gajiBersih,
                'nama_analis' => trim((string) ($nasabah['nama_analis'] ?? '')),
                'alamat_pekerjaan' => strtoupper(trim((string) ($pekerjaan['alamat_pekerjaan'] ?? ''))),
                'nama_instansi' => strtoupper(trim((string) ($pekerjaan['nama_instansi_usaha'] ?? ''))),
                'alamat_instansi' => strtoupper(trim((string) ($pekerjaan['alamat_instansi'] ?? ''))),
                'telepon_kantor' => trim((string) ($pekerjaan['telepon_kantor'] ?? '')),
                'departemen_bagian' => strtoupper(trim((string) ($pekerjaan['departemen_bagian'] ?? ''))),
                'jabatan' => strtoupper(trim((string) ($pekerjaan['jabatan'] ?? ''))),
                'nama_usaha' => strtoupper(trim((string) ($usaha['nama_usaha'] ?? ''))),
                'alamat_usaha' => strtoupper(trim((string) ($usaha['alamat_usaha'] ?? ''))),
                'bidang_usaha' => strtoupper(trim((string) ($usaha['bidang_usaha'] ?? ''))),
                'lama_usaha' => strtoupper(trim((string) ($usaha['lama_usaha'] ?? ''))),
                'omset_per_bulan' => $gajiBersih,
                'pendapatan_lain' => 0,
                'biaya_operasional' => 0,
                'laba_bersih' => $repaymentCapacity,
                'cashflow_usaha' => $repaymentCapacity,
                'repayment_capacity' => $repaymentCapacity,
                'repayment_capacity_dihitung' => $repaymentCapacity,
                'biaya_hidup' => 0,
                'cicilan_lain' => $potonganLain,
                'total_pengeluaran_tetap' => $potonganLain,
                'net_cashflow' => $repaymentCapacity,
                'jumlah_kredit' => $plafon,
                'jangka_waktu' => $jw,
                'jangka_tempo' => $jangkaTempo,
                'suku_bunga' => $sukuBunga,
                'tujuan_kredit' => strtoupper(trim((string) ($pinjaman['tujuan_pinjaman'] ?? 'KONSUMTIF'))),
                'pinjaman_ke' => max(1, (int) ($pinjaman['pinjaman_ke'] ?? 1)),
                'angsuran_diajukan' => $angsuranDiajukan,
                'jenis_kredit' => $jenisKredit,
                'jenis_pinjaman' => strtoupper((string) ($pinjaman['jenis_pinjaman'] ?? $jenisKredit)),
                'jenis_penggunaan' => strtoupper((string) ($pinjaman['jenis_penggunaan'] ?? 'KONSUMTIF')),
                'sektor_ekonomi' => strtoupper((string) ($pinjaman['sektor_ekonomi'] ?? '')),
                'sistem_angsuran' => $sistemAngsuran,
                'jenis_jaminan' => $jenisJaminanUtama,
                'status_kelayakan' => $statusKelayakan,
                'status_pengajuan' => 'draft',
                'posisi_saat_ini' => 'analis',
                'tanggal_analisa' => $tglAnalisa,
                'note_analis' => $noteAnalis,
                'input_by' => $userId,
            ];

            if (!empty($colsPengajuan)) {
                $pkData = array_filter($pkData, function ($k) use ($colsPengajuan) {
                    return isset($colsPengajuan[$k]);
                }, ARRAY_FILTER_USE_KEY);
            }

            $colList = implode(', ', array_map(fn($c) => "`$c`", array_keys($pkData)));
            $placeholders = implode(', ', array_fill(0, count($pkData), '?'));
            $stmtP = $pdo->prepare("INSERT INTO pengajuan_kredit ({$colList}) VALUES ({$placeholders})");
            $stmtP->execute(array_values($pkData));

            $idPengajuan = (int) $pdo->lastInsertId();
            if ($idPengajuan <= 0) {
                throw new Exception("Gagal membuat data pengajuan kredit Perangkat Desa/PPPK.");
            }

            // Simpan analisa_5c (kolom dinamis sesuai schema aktif)
            $cols5c = $this->getTableColumns($pdo, 'analisa_5c');
            $row5c = [
                'id_pengajuan' => $idPengajuan,
                'character_score' => (int) ($c6['character_score'] ?? 4),
                'capacity_score' => (int) ($c6['capacity_score'] ?? 4),
                'capital_score' => (int) ($c6['capital_score'] ?? 3),
                'condition_score' => (int) ($c6['condition_score'] ?? 4),
                'collateral_score' => (int) ($c6['collateral_score'] ?? 3),
                'constraint_risk_score' => (int) ($c6['constraint_risk_score'] ?? 4),
                'total_score' => (float) ($c6['total_score'] ?? 3.6),
                'rekomendasi' => (string) ($c6['rekomendasi'] ?? 'Layak Disetujui'),
                'catatan_5c' => $noteAnalis,
            ];
            if (!empty($cols5c)) {
                $row5c = array_filter($row5c, fn($k) => isset($cols5c[$k]), ARRAY_FILTER_USE_KEY);
            }
            if (!empty($row5c)) {
                $c5 = implode(', ', array_map(fn($x) => "`$x`", array_keys($row5c)));
                $p5 = implode(', ', array_fill(0, count($row5c), '?'));
                $pdo->prepare("INSERT INTO analisa_5c ($c5) VALUES ($p5)")->execute(array_values($row5c));
            }

            // Simpan agunan opsional jika ada
            $colsTanah = $this->getTableColumns($pdo, 'jaminan_tanah_bangunan');
            $colsKend = $this->getTableColumns($pdo, 'jaminan_kendaraan');
            foreach ($agunanList as $ag) {
                $jenisAg = strtolower((string) ($ag['jenis_agunan'] ?? ''));
                if ($jenisAg === 'tanah_bangunan' && !empty($colsTanah)) {
                    $row = array_filter([
                        'id_pengajuan' => $idPengajuan,
                        'jenis_dokumen' => $ag['jenis_dokumen'] ?? 'SHM',
                        'nomor_sertifikat' => $ag['nomor_dokumen'] ?? '',
                        'atas_nama' => $ag['atas_nama'] ?? $namaDebitur,
                        'alamat_agunan' => $ag['alamat_agunan'] ?? '',
                        'luas_tanah' => (float) ($ag['luas_tanah'] ?? 0),
                        'luas_bangunan' => (float) ($ag['luas_bangunan'] ?? 0),
                        'nilai_pasar' => (float) ($ag['nilai_pasar'] ?? 0),
                        'nilai_taksasi' => (float) ($ag['nilai_taksasi'] ?? 0),
                        'nilai_likuidasi' => (float) ($ag['nilai_likuidasi'] ?? 0),
                    ], fn($k) => isset($colsTanah[$k]), ARRAY_FILTER_USE_KEY);
                    if (!empty($row)) {
                        $c = implode(', ', array_map(fn($x) => "`$x`", array_keys($row)));
                        $p = implode(', ', array_fill(0, count($row), '?'));
                        $pdo->prepare("INSERT INTO jaminan_tanah_bangunan ($c) VALUES ($p)")->execute(array_values($row));
                    }
                } elseif ($jenisAg === 'kendaraan' && !empty($colsKend)) {
                    $stnkDate = SimpleXlsxReader::parseDateValue($ag['masa_berlaku_stnk'] ?? '');
                    $noBpkb = trim((string) ($ag['no_bpkb'] ?? $ag['nomor_dokumen'] ?? ''));
                    $nilaiPasarKend = (float) ($ag['nilai_pasar'] ?? 0);
                    $nilaiTaksasiKend = (float) ($ag['nilai_taksasi'] ?? 0);
                    $persenKend = (float) ($ag['persen_taksasi'] ?? ($nilaiPasarKend > 0 && $nilaiTaksasiKend > 0 ? round(($nilaiTaksasiKend / $nilaiPasarKend) * 100, 1) : 70.0));
                    $row = array_filter([
                        'id_pengajuan' => $idPengajuan,
                        'merk' => trim((string) ($ag['merk_kendaraan'] ?? $ag['merk'] ?? 'Kendaraan')),
                        'tipe' => trim((string) ($ag['tipe_kendaraan'] ?? $ag['tipe'] ?? '')),
                        'tahun_pembuatan' => (int) ($ag['tahun_pembuatan'] ?? $ag['tahun'] ?? (date('Y') - 5)),
                        'warna' => trim((string) ($ag['warna'] ?? '')),
                        'no_polisi' => trim((string) ($ag['no_polisi'] ?? $ag['nopol'] ?? '')),
                        'no_rangka' => trim((string) ($ag['no_rangka'] ?? '')),
                        'no_mesin' => trim((string) ($ag['no_mesin'] ?? '')),
                        'nama_pemilik' => trim((string) ($ag['nama_pemilik'] ?? $ag['atas_nama'] ?? $namaDebitur)),
                        'nilai_pasar' => $nilaiPasarKend,
                        'persentase_taksasi' => $persenKend,
                        'nilai_taksasi' => $nilaiTaksasiKend,
                        'tipe_valuasi' => 'manual',
                        'nilai_taksasi_manual' => $nilaiTaksasiKend,
                        'nilai_likuidasi' => (float) ($ag['nilai_likuidasi'] ?? ($nilaiTaksasiKend * 0.70)),
                        'no_bpkb' => $noBpkb ?: null,
                        'no_stnk' => $noBpkb ?: null,
                        'masa_berlaku_stnk' => $stnkDate ?: null,
                    ], fn($k) => isset($colsKend[$k]), ARRAY_FILTER_USE_KEY);
                    if (!empty($row)) {
                        $c = implode(', ', array_map(fn($x) => "`$x`", array_keys($row)));
                        $p = implode(', ', array_fill(0, count($row), '?'));
                        $pdo->prepare("INSERT INTO jaminan_kendaraan ($c) VALUES ($p)")->execute(array_values($row));
                    }
                }
            }

            $pdo->commit();
            return $idPengajuan;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Ekstrak sheet CATATAN KOMITE khusus Perangkat Desa / PPPK.
     */
    public function extractCatatanKomite(): array
    {
        $sheetName = $this->findSheetNameContaining(['CATATAN KOMITE', 'CATATAN_KOMITE']);
        if ($sheetName === null) {
            $sheetName = $this->findSheetNameContaining(['KOMITE']);
        }
        if ($sheetName === null) {
            return [
                'found_sheet' => false,
                'sheet_name' => '',
                'sisa_gaji' => 0.0,
                'sisa_gaji_found' => false,
                'angsuran_perbulan' => 0.0,
                'angsuran_found' => false,
                'gaji_bersih' => 0.0,
                'potongan' => 0.0,
                'plafon' => 0.0,
                'jangka_waktu' => 0,
                'suku_bunga' => 0.0,
                'sistem_angsuran' => '',
                'nama_debitur' => '',
                'alamat' => '',
                'jenis_pekerjaan' => '',
                'jenis_pinjaman' => '',
                'tujuan_penggunaan' => '',
                'pinjaman_ke' => 0,
                'no_sk' => '',
                'tanggal' => '',
                'catatan_text' => '',
                'rekomendasi' => '',
            ];
        }

        $raw = $this->reader->readSheetRaw($sheetName);

        $sisaGajiInfo = $this->extractCurrencyByLabels($raw, [
            'SISA GAJI PERBULAN',
            'SISA GAJI PER BULAN',
            'SISA GAJI/BULAN',
            'SISA GAJI / BULAN',
            'SISA GAJI/BLN',
            'SISA GAJI / BLN',
            'SISA GAJI BERSIH',
            'SISA GAJI',
            'SISA PENGHASILAN',
            'REPAYMENT CAPACITY',
        ]);

        $angsuranInfo = $this->extractCurrencyByLabels($raw, [
            'ANGSURAN PERBULAN',
            'ANGSURAN PER BULAN',
            'ANGSURAN/BULAN',
            'ANGSURAN / BULAN',
            'ANGSURAN/BLN',
            'ANGSURAN / BLN',
            'ANGSURAN BULANAN',
            'JML ANGSURAN',
            'JUMLAH ANGSURAN',
            'ANGSURAN',
        ]);

        // Jika D18 (#NUM! / kosong), cek sel PEMBULATAN ANGSURAN (kolom M baris 20)
        if (!$angsuranInfo['found'] || $angsuranInfo['value'] <= 0) {
            foreach ($raw as $rIdx => $rCells) {
                if (!is_array($rCells)) {
                    continue;
                }
                foreach ($rCells as $cIdx => $cVal) {
                    if (stripos((string) $cVal, 'PEMBULATAN ANGSURAN') !== false) {
                        $cand = trim((string) ($raw[$rIdx + 1][$cIdx] ?? ($raw[$rIdx][$cIdx + 1] ?? ($raw[$rIdx][$cIdx + 2] ?? ''))));
                        if ($cand !== '' && preg_match('/\d/', $cand) && !preg_match('/^(#|Err:|#VALUE!|#REF!|#N\/A)/i', $cand)) {
                            $parsedCand = (float) SimpleXlsxReader::parseCurrencyValue($cand);
                            if ($parsedCand > 0) {
                                $angsuranInfo = ['found' => true, 'value' => $parsedCand];
                                break 2;
                            }
                        }
                    }
                }
            }
        }

        $gajiInfo = $this->extractCurrencyByLabels($raw, [
            'GAJI BERSIH',
            'TOTAL GAJI',
            'GAJI POKOK',
            'PENGHASILAN BERSIH',
            'PENGHASILAN',
            'GAJI',
        ]);

        $potonganInfo = $this->extractCurrencyByLabels($raw, [
            'TOTAL POTONGAN',
            'POTONGAN LAIN',
            'POTONGAN',
            'ANGSURAN LAIN',
        ]);

        $plafonInfo = $this->extractCurrencyByLabels($raw, ['PLAFON', 'PLAFOND', 'JUMLAH KREDIT']);
        $jwText = $this->extractTextByLabels($raw, ['JANGKA WAKTU', 'TENOR']);
        $jw = (int) preg_replace('/[^\d]/', '', $jwText);
        $bungaText = $this->extractTextByLabels($raw, ['SUKU BUNGA', 'BUNGA']);
        $bunga = $bungaText !== '' ? SimpleXlsxReader::parseCurrencyValue($bungaText) : 0.0;
        if ($bunga > 0 && $bunga <= 1) {
            $bunga *= 100;
        }

        $sistemText = $this->extractTextByLabels($raw, ['SISTEM ANGSURAN']);
        $pinjamanKeText = $this->extractTextByLabels($raw, ['PENGAMBILAN KE', 'PINJAMAN KE']);
        $pinjamanKe = (int) preg_replace('/[^\d]/', '', $pinjamanKeText);

        $tglRaw = $this->extractTextByLabels($raw, ['TANGGAL']);
        $tgl = $tglRaw !== '' ? (SimpleXlsxReader::parseDateValue($tglRaw) ?: '') : '';

        $catatanLines = [];
        $rekomendasi = $this->extractTextByLabels($raw, ['REKOMENDASI', 'KEPUTUSAN']);
        foreach ($raw as $cells) {
            if (!is_array($cells)) {
                continue;
            }
            $cols = array_keys($cells);
            sort($cols, SORT_NUMERIC);
            foreach ($cols as $idx => $c) {
                $v = trim((string) ($cells[$c] ?? ''));
                if (preg_match('/^\d+\.$/', $v) && isset($cols[$idx + 1])) {
                    $note = trim((string) ($cells[$cols[$idx + 1]] ?? ''));
                    if ($note !== '' && $note !== '0') {
                        $catatanLines[] = $v . ' ' . $note;
                    }
                }
            }
        }

        return [
            'found_sheet' => true,
            'sheet_name' => $sheetName,
            'sisa_gaji' => $sisaGajiInfo['value'],
            'sisa_gaji_found' => $sisaGajiInfo['found'],
            'angsuran_perbulan' => $angsuranInfo['value'],
            'angsuran_found' => $angsuranInfo['found'],
            'gaji_bersih' => $gajiInfo['value'],
            'potongan' => $potonganInfo['value'],
            'plafon' => $plafonInfo['value'],
            'jangka_waktu' => $jw,
            'suku_bunga' => $bunga,
            'sistem_angsuran' => $sistemText,
            'nama_debitur' => $this->extractTextByLabels($raw, ['NAMA DEBITUR', 'NAMA PEMOHON', 'NAMA']),
            'alamat' => $this->extractTextByLabels($raw, ['ALAMAT']),
            'jenis_pekerjaan' => $this->extractTextByLabels($raw, ['JENIS PEKERJAAN', 'PEKERJAAN']),
            'jenis_pinjaman' => $this->extractTextByLabels($raw, ['JENIS PINJAMAN', 'JENIS KREDIT']),
            'tujuan_penggunaan' => $this->extractTextByLabels($raw, ['TUJUAN PENGGUNAAN', 'TUJUAN']),
            'jaminan' => $this->extractTextByLabels($raw, ['JAMINAN']),
            'pinjaman_ke' => $pinjamanKe,
            'no_sk' => $this->extractTextByLabels($raw, ['NO SK', 'NOMOR SK', 'SK PENGANGKATAN']),
            'tanggal' => $tgl,
            'catatan_text' => implode("\n", $catatanLines),
            'rekomendasi' => $rekomendasi,
        ];
    }

    private function findSheetNameContaining(array $needles): ?string
    {
        if (!$this->reader) {
            return null;
        }
        foreach ($this->reader->getSheetNames() as $name) {
            $u = strtoupper(trim($name));
            foreach ($needles as $needle) {
                if (strpos($u, strtoupper((string) $needle)) !== false) {
                    return $name;
                }
            }
        }
        return null;
    }

    /**
     * Cari nilai currency berdasarkan prioritas label pada sheet raw.
     *
     * @return array{found:bool,value:float}
     */
    private function extractCurrencyByLabels(array $raw, array $labels): array
    {
        foreach ($labels as $needle) {
            $n = strtoupper(preg_replace('/\s+/', ' ', trim($needle)));
            foreach ($raw as $cells) {
                if (!is_array($cells)) {
                    continue;
                }
                $cols = array_keys($cells);
                sort($cols, SORT_NUMERIC);
                foreach ($cols as $c) {
                    $lbl = strtoupper(preg_replace('/\s+/', ' ', trim((string) ($cells[$c] ?? ''))));
                    $lblClean = rtrim($lbl, ': ');
                    if ($lblClean === '' || ($lblClean !== $n && strpos($lblClean, $n) === false)) {
                        continue;
                    }
                    // Ambil nilai hanya pada kolom tepat di kanan label (jika ada ':', hanya cek c+2)
                    $hasColon = isset($cells[$c + 1]) && trim((string) $cells[$c + 1]) === ':';
                    $maxCol = $hasColon ? ($c + 2) : ($c + 2);
                    foreach ($cols as $c2) {
                        if ($c2 <= $c) {
                            continue;
                        }
                        if ($c2 > $maxCol) {
                            break;
                        }
                        $v = trim((string) ($cells[$c2] ?? ''));
                        if ($v === '' || $v === ':' || $v === '=') {
                            continue;
                        }
                        if ($v === '-') {
                            return ['found' => true, 'value' => 0.0];
                        }
                        if (preg_match('/^(#|Err:|#VALUE!|#REF!|#N\/A)/i', $v)) {
                            continue;
                        }
                        // Tolak nilai berformat satuan waktu/jumlah (mis. "9 TAHUN", "60 BULAN")
                        if (preg_match('/\b(TAHUN|THN|BULAN|BLN|HARI|ORANG)\b/i', $v)) {
                            continue;
                        }
                        // Pastikan bukan label teks tanpa angka
                        if (!preg_match('/\d/', $v)) {
                            break;
                        }
                        return ['found' => true, 'value' => (float) SimpleXlsxReader::parseCurrencyValue($v)];
                    }
                }
            }
        }
        return ['found' => false, 'value' => 0.0];
    }

    private function extractTextByLabels(array $raw, array $labels): string
    {
        foreach ($labels as $needle) {
            $n = strtoupper(preg_replace('/\s+/', ' ', trim($needle)));
            foreach ($raw as $cells) {
                if (!is_array($cells)) {
                    continue;
                }
                $cols = array_keys($cells);
                sort($cols, SORT_NUMERIC);
                foreach ($cols as $c) {
                    $lbl = strtoupper(preg_replace('/\s+/', ' ', trim((string) ($cells[$c] ?? ''))));
                    $lblClean = rtrim($lbl, ': ');
                    if ($lblClean === '' || ($lblClean !== $n && strpos($lblClean, $n) === false)) {
                        continue;
                    }
                    $hasColon = isset($cells[$c + 1]) && trim((string) $cells[$c + 1]) === ':';
                    $maxCol = $hasColon ? ($c + 2) : ($c + 2);
                    foreach ($cols as $c2) {
                        if ($c2 <= $c) {
                            continue;
                        }
                        if ($c2 > $maxCol) {
                            break;
                        }
                        $v = trim((string) ($cells[$c2] ?? ''));
                        if ($v === '' || $v === ':' || $v === '-' || $v === '0' || preg_match('/^(#|Err:|#VALUE!|#REF!|#N\/A)/i', $v)) {
                            continue;
                        }
                        return $v;
                    }
                }
            }
        }
        return '';
    }

    private function extractMasterNasabah(array $raw): array
    {
        if (empty($raw)) {
            return [];
        }
        $nik = preg_replace('/[^\d]/', '', $this->extractTextByLabels($raw, ['NO KTP', 'NIK', 'KTP']));
        return [
            'id_nasabah' => $this->extractTextByLabels($raw, ['NASABAH ID', 'ID NASABAH', 'NO PENGAJUAN']),
            'cif' => $this->extractTextByLabels($raw, ['NO CIF', 'CIF']),
            'nama' => $this->extractTextByLabels($raw, ['NAMA LENGKAP', 'NAMA DEBITUR', 'NAMA']),
            'nik' => $nik,
            'npwp' => $this->extractTextByLabels($raw, ['NPWP']),
            'tempat_lahir' => $this->extractTextByLabels($raw, ['TEMPAT LAHIR']),
            'tanggal_lahir' => SimpleXlsxReader::parseDateValue($this->extractTextByLabels($raw, ['TANGGAL LAHIR', 'TGL LAHIR'])) ?: '',
            'ibu_kandung' => $this->extractTextByLabels($raw, ['IBU KANDUNG', 'NAMA IBU']),
            'no_hp' => $this->extractTextByLabels($raw, ['NO HP', 'HP', 'TELEPON', 'NO TELP']),
            'alamat' => $this->extractTextByLabels($raw, ['ALAMAT']),
            'kelurahan' => $this->extractTextByLabels($raw, ['DESA', 'KELURAHAN']),
            'kecamatan' => $this->extractTextByLabels($raw, ['KECAMATAN']),
            'kabupaten' => $this->extractTextByLabels($raw, ['KABUPATEN', 'KOTA']),
            'kode_pos' => $this->extractTextByLabels($raw, ['KODE POS']),
            'pekerjaan' => $this->extractTextByLabels($raw, ['PEKERJAAN']),
            'penghasilan_per_bulan' => SimpleXlsxReader::parseCurrencyValue($this->extractTextByLabels($raw, ['PENGHASILAN', 'GAJI'])),
        ];
    }

    private function extractDataAwalNasabah(array $raw): array
    {
        if (empty($raw)) {
            return [];
        }

        // Pada sheet DATA AWAL NASABAH template Perangkat Desa/PPPK,
        // data pemohon & pinjaman baru berada di Kolom A (label) -> Kolom B (nilai).
        // Kolom D-H berisi PINJAMAN LAMA FASILITAS 1 & 2, sehingga tidak boleh tercampur.
        $colAB = [];
        foreach ($raw as $rowIdx => $cells) {
            if (!is_array($cells)) {
                continue;
            }
            $label = strtoupper(preg_replace('/\s+/', ' ', trim((string) ($cells[1] ?? ''))));
            if ($label === '') {
                continue;
            }
            $val = trim((string) ($cells[2] ?? ''));
            if ($val === '0' || $val === '-' || preg_match('/^(#|Err:|#VALUE!|#REF!|#N\/A)/i', $val)) {
                $val = '';
            }
            $colAB[$label] = $val;
        }

        $getAB = static function (array $keys) use ($colAB): string {
            foreach ($keys as $k) {
                $ku = strtoupper(preg_replace('/\s+/', ' ', trim($k)));
                if (isset($colAB[$ku]) && $colAB[$ku] !== '') {
                    return $colAB[$ku];
                }
            }
            foreach ($keys as $k) {
                $ku = strtoupper(preg_replace('/\s+/', ' ', trim($k)));
                foreach ($colAB as $lbl => $val) {
                    if ($val !== '' && strpos($lbl, $ku) !== false) {
                        return $val;
                    }
                }
            }
            return '';
        };

        $nik = preg_replace('/[^\d]/', '', $getAB(['NO KTP', 'NIK', 'KTP']));
        $plafon = SimpleXlsxReader::parseCurrencyValue($getAB(['PLAFON', 'PLAFOND', 'JUMLAH KREDIT', 'PERMOHONAN KREDIT']));
        $jwText = $getAB(['JANGKA WAKTU', 'TENOR']);
        $jw = (int) preg_replace('/[^\d]/', '', $jwText);
        $bunga = SimpleXlsxReader::parseCurrencyValue($getAB(['BUNGA', 'SUKU BUNGA']));
        if ($bunga > 0 && $bunga <= 1) {
            $bunga *= 100;
        }
        $tanggungan = (int) preg_replace('/[^\d]/', '', $getAB(['JML TANGGUNGAN', 'JUMLAH TANGGUNGAN', 'TANGGUNGAN']));
        $pinjamanKe = (int) preg_replace('/[^\d]/', '', $getAB(['PENGAMBILAN KE', 'PINJAMAN KE']));

        // TTL format "TEMPAT, DD/MM/YYYY" atau terpisah di kolom H/I baris 3
        $ttlRaw = $getAB(['TTL']);
        $tempatLahir = $getAB(['TEMPAT LAHIR']);
        $tglLahirRaw = $getAB(['TANGGAL LAHIR', 'TGL LAHIR']);
        if ($ttlRaw !== '' && strpos($ttlRaw, ',') !== false) {
            $parts = explode(',', $ttlRaw, 2);
            if ($tempatLahir === '') {
                $tempatLahir = trim($parts[0]);
            }
            if ($tglLahirRaw === '') {
                $tglLahirRaw = trim($parts[1]);
            }
        }
        if ($tglLahirRaw === '' && !empty($raw[3][8])) {
            $tglLahirRaw = trim((string) $raw[3][8]);
        }
        if ($tempatLahir === '' && !empty($raw[4][9])) {
            $tempatLahir = trim((string) $raw[4][9]);
        }

        $tglAnalisaRaw = $getAB(['TANGGAL ANALISA', 'TGL ANALISA']);
        $tglLahirParsed = SimpleXlsxReader::parseDateValue($tglLahirRaw) ?: '';
        if ($tglLahirParsed === '1899-12-30' || $tglLahirParsed === '1900-01-00') {
            $tglLahirParsed = '';
        }

        return [
            'id_pengajuan_awal' => $getAB(['ID PENGAJUAN', 'NASABAH ID', 'ID NASABAH']),
            'tanggal_analisa' => SimpleXlsxReader::parseDateValue($tglAnalisaRaw) ?: '',
            'nama_debitur' => $getAB(['NAMA DEBITUR', 'NAMA PEMOHON', 'NAMA LENGKAP', 'NAMA']),
            'nik' => $nik,
            'tempat_lahir' => $tempatLahir,
            'tanggal_lahir' => $tglLahirParsed,
            'ibu_kandung' => $getAB(['NAMA IBU KANDUNG', 'IBU KANDUNG']),
            'jumlah_tanggungan' => $tanggungan,
            'no_hp' => $getAB(['NO HP', 'NO TELEPON', 'HP']),
            'alamat_ktp' => $getAB(['ALAMAT RUMAH', 'ALAMAT KTP', 'ALAMAT']),
            'alamat_domisili' => $getAB(['ALAMAT DOMISILI', 'ALAMAT SEKARANG', 'ALAMAT RUMAH']),
            'dukuh' => $getAB(['DUKUH', 'DUSUN']),
            'desa' => $getAB(['DESA', 'KELURAHAN']),
            'kecamatan' => $getAB(['KECAMATAN']),
            'kota_kabupaten' => $getAB(['KABUPATEN', 'KOTA']),
            'pekerjaan' => $getAB(['PEKERJAAN', 'JENIS PEKERJAAN']),
            'nama_instansi' => $getAB(['INSTANSI', 'NAMA INSTANSI', 'DESA / INSTANSI', 'NAMA KANTOR']),
            'alamat_pekerjaan' => $getAB(['ALAMAT PEKERJAAN', 'ALAMAT INSTANSI', 'ALAMAT KANTOR']),
            'alamat_instansi' => $getAB(['ALAMAT INSTANSI', 'ALAMAT KANTOR', 'ALAMAT PEKERJAAN']),
            'telepon_kantor' => $getAB(['TELEPON KANTOR', 'TELP KANTOR']),
            'departemen_bagian' => $getAB(['DEPARTEMEN/BAGIAN', 'BAGIAN', 'DEPARTEMEN']),
            'jabatan' => $getAB(['JABATAN']),
            'lama_usaha' => $getAB(['MASA KERJA', 'LAMA BEKERJA', 'LAMA USAHA']),
            'nama_pasangan' => $getAB(['SUAMI/ISTRI', 'NAMA PASANGAN', 'NAMA SUAMI', 'NAMA ISTRI']),
            'tempat_lahir_pasangan' => $getAB(['TEMPAT LAHIR PASANGAN']),
            'tanggal_lahir_pasangan' => SimpleXlsxReader::parseDateValue($getAB(['TANGGAL LAHIR PASANGAN'])) ?: '',
            'pekerjaan_pasangan' => $getAB(['PEKERJAAN PASANGAN']),
            'alamat_pekerjaan_pasangan' => $getAB(['ALAMAT PEKERJAAN PASANGAN']),
            'jenis_pinjaman' => $getAB(['JENIS PINJAMAN', 'JENIS KREDIT']),
            'jenis_penggunaan' => $getAB(['JENIS PENGGUNAAN']),
            'sektor_ekonomi' => $getAB(['SEKTOR EKONOMI']),
            'tujuan_pinjaman' => $getAB(['TUJUAN', 'TUJUAN PINJAMAN', 'TUJUAN PENGGUNAAN']),
            'plafon' => $plafon,
            'jangka_waktu' => $jw,
            'suku_bunga' => $bunga,
            'pinjaman_ke' => $pinjamanKe,
            'nama_analis' => $getAB(['ACCOUNT OFFICER', 'NAMA ANALIS', 'ANALIS', 'AO']),
        ];
    }

    private function extractAnalisisPegawai(array $raw): array
    {
        if (empty($raw)) {
            return [];
        }
        return [
            'nama_debitur' => $this->extractTextByLabels($raw, ['NAMA']),
            'alamat_sekarang' => $this->extractTextByLabels($raw, ['ALAMAT']),
            'no_hp' => $this->extractTextByLabels($raw, ['NO HP', 'HP']),
            'pekerjaan' => $this->extractTextByLabels($raw, ['PEKERJAAN']),
            'nama_pasangan' => $this->extractTextByLabels($raw, ['NAMA PASANGAN']),
            'pekerjaan_pasangan' => $this->extractTextByLabels($raw, ['PEKERJAAN PASANGAN']),
            'alamat_pasangan' => $this->extractTextByLabels($raw, ['ALAMAT PASANGAN']),
            'plafon' => SimpleXlsxReader::parseCurrencyValue($this->extractTextByLabels($raw, ['PLAFON', 'PLAFOND'])),
            'jangka_waktu' => (int) preg_replace('/[^\d]/', '', $this->extractTextByLabels($raw, ['JANGKA WAKTU', 'TENOR'])),
            'suku_bunga' => SimpleXlsxReader::parseCurrencyValue($this->extractTextByLabels($raw, ['SUKU BUNGA', 'BUNGA'])),
            'tujuan_pinjaman' => $this->extractTextByLabels($raw, ['TUJUAN']),
            'gaji_bersih' => SimpleXlsxReader::parseCurrencyValue($this->extractTextByLabels($raw, ['GAJI BERSIH', 'GAJI', 'PENGHASILAN'])),
            'potongan' => SimpleXlsxReader::parseCurrencyValue($this->extractTextByLabels($raw, ['POTONGAN', 'ANGSURAN LAIN'])),
        ];
    }

    private function extract6CAndScore(array $raw6C, array $rawScore): array
    {
        $combined = array_merge($raw6C, $rawScore);
        if (empty($combined)) {
            return [];
        }
        $toScore = static function (string $val, int $default = 4): int {
            $n = (int) preg_replace('/[^\d]/', '', $val);
            return ($n >= 1 && $n <= 5) ? $n : $default;
        };

        // Pada sheet SCORE template Perangkat Desa/PPPK, tabel KESIMPULAN AKHIR
        // berada pada baris 19-23 kolom B (ASPEK) -> kolom E (NILAI).
        $scoreMap = [];
        foreach ($rawScore as $cells) {
            if (!is_array($cells)) {
                continue;
            }
            $aspek = strtoupper(trim((string) ($cells[2] ?? '')));
            $nilai = trim((string) ($cells[5] ?? ''));
            if ($aspek !== '' && $nilai !== '' && !preg_match('/^(#|Err:)/i', $nilai)) {
                $scoreMap[$aspek] = $nilai;
            }
        }

        return [
            'character' => $toScore($scoreMap['CHARACTER'] ?? $this->extractTextByLabels($combined, ['CHARACTER'])),
            'capacity' => $toScore($scoreMap['CAPACITY'] ?? $this->extractTextByLabels($combined, ['CAPACITY'])),
            'capital' => $toScore($scoreMap['CAPITAL'] ?? $this->extractTextByLabels($combined, ['CAPITAL']), 3),
            'condition' => $toScore($scoreMap['CONDITION OF EKONOMI'] ?? $this->extractTextByLabels($combined, ['CONDITION'])),
            'collateral' => $toScore($scoreMap['COLLATERAL'] ?? $this->extractTextByLabels($combined, ['COLLATERAL']), 3),
            'rekomendasi' => $this->extractTextByLabels($combined, ['REKOMENDASI', 'KEPUTUSAN']),
            'catatan' => $this->extractTextByLabels($combined, ['CATATAN', 'KESIMPULAN']),
            'tanggal' => SimpleXlsxReader::parseDateValue($this->extractTextByLabels($combined, ['TANGGAL'])) ?: '',
            'plafon' => SimpleXlsxReader::parseCurrencyValue($this->extractTextByLabels($combined, ['PLAFON', 'PLAFOND'])),
            'jangka_waktu' => (int) preg_replace('/[^\d]/', '', $this->extractTextByLabels($combined, ['JANGKA WAKTU'])),
            'suku_bunga' => SimpleXlsxReader::parseCurrencyValue($this->extractTextByLabels($combined, ['SUKU BUNGA'])),
        ];
    }

    private function extractCddSheet(array $rawTdk, array $rawSdr, array $masterInfo): array
    {
        $raw = !empty($rawTdk) ? $rawTdk : $rawSdr;
        if (empty($raw)) {
            return [];
        }
        return [
            'nik' => preg_replace('/[^\d]/', '', $this->extractTextByLabels($raw, ['NO KTP', 'NIK'])),
            'nama_ahli_waris' => $this->extractTextByLabels($raw, ['AHLI WARIS', 'NAMA PASANGAN']),
            'jenis_kelamin' => $masterInfo['jenis_kelamin'] ?? 'L',
        ];
    }

    private function extractTanahBangunan(array $raw, string $defaultNama, string $defaultAlamat): array
    {
        if (empty($raw)) {
            return [];
        }
        $noSertifikat = $this->extractTextByLabels($raw, ['NO SERTIFIKAT', 'NOMOR SERTIFIKAT', 'NO SHM']);
        $nilaiPasar = SimpleXlsxReader::parseCurrencyValue($this->extractTextByLabels($raw, ['NILAI PASAR', 'HARGA PASAR']));
        $nilaiTaksasi = SimpleXlsxReader::parseCurrencyValue($this->extractTextByLabels($raw, ['NILAI TAKSASI', 'TAKSASI']));
        if ($noSertifikat === '' && $nilaiPasar <= 0 && $nilaiTaksasi <= 0) {
            return [];
        }
        if ($nilaiTaksasi <= 0 && $nilaiPasar > 0) {
            $nilaiTaksasi = $nilaiPasar * 0.7;
        }
        return [[
            'jenis_agunan' => 'tanah_bangunan',
            'jenis_dokumen' => 'SHM',
            'nomor_dokumen' => $noSertifikat,
            'atas_nama' => $this->extractTextByLabels($raw, ['ATAS NAMA']) ?: $defaultNama,
            'alamat_agunan' => $this->extractTextByLabels($raw, ['ALAMAT', 'LOKASI']) ?: $defaultAlamat,
            'luas_tanah' => SimpleXlsxReader::parseCurrencyValue($this->extractTextByLabels($raw, ['LUAS TANAH'])),
            'luas_bangunan' => SimpleXlsxReader::parseCurrencyValue($this->extractTextByLabels($raw, ['LUAS BANGUNAN'])),
            'nilai_pasar' => $nilaiPasar,
            'nilai_taksasi' => $nilaiTaksasi,
            'nilai_likuidasi' => $nilaiPasar * 0.55,
        ]];
    }

    private function extractKendaraan(array $raw, string $defaultNama, string $defaultAlamat): array
    {
        if (empty($raw)) {
            return [];
        }
        require_once __DIR__ . '/AnalisisKreditImporter.php';
        $items = AnalisisKreditImporter::extractKendaraanFromSheet($raw, $defaultNama, $defaultAlamat);
        if (!empty($items)) {
            return $items;
        }

        // Fallback untuk format sederhana 1 blok key-value
        $noBpkb = $this->extractTextByLabels($raw, ['NO BPKB', 'NOMOR BPKB', 'BPKB']);
        $nopol = $this->extractTextByLabels($raw, ['NO POLISI', 'NOPOL', 'PLAT']);
        $nilaiPasar = SimpleXlsxReader::parseCurrencyValue($this->extractTextByLabels($raw, ['NILAI PASAR', 'HARGA PASAR', 'NILAI HARGA WAJAR']));
        $nilaiTaksasi = SimpleXlsxReader::parseCurrencyValue($this->extractTextByLabels($raw, ['NILAI TAKSASI', 'TAKSASI']));
        if ($noBpkb === '' && $nopol === '' && $nilaiPasar <= 0 && $nilaiTaksasi <= 0) {
            return [];
        }
        if ($nilaiTaksasi <= 0 && $nilaiPasar > 0) {
            $nilaiTaksasi = $nilaiPasar * 0.7;
        }
        return [[
            'jenis_agunan' => 'kendaraan',
            'merk_kendaraan' => $this->extractTextByLabels($raw, ['MERK']) ?: 'Kendaraan',
            'tipe_kendaraan' => $this->extractTextByLabels($raw, ['TIPE', 'TYPE']),
            'tahun_pembuatan' => (int) ($this->extractTextByLabels($raw, ['TAHUN']) ?: (date('Y') - 5)),
            'no_polisi' => $nopol,
            'no_bpkb' => $noBpkb,
            'nomor_dokumen' => $noBpkb ?: ($nopol ?: 'BPKB'),
            'no_rangka' => $this->extractTextByLabels($raw, ['NO RANGKA']),
            'no_mesin' => $this->extractTextByLabels($raw, ['NO MESIN']),
            'nama_pemilik' => $this->extractTextByLabels($raw, ['ATAS NAMA', 'NAMA PEMILIK BPKB']) ?: $defaultNama,
            'nilai_pasar' => $nilaiPasar,
            'persen_taksasi' => ($nilaiPasar > 0 && $nilaiTaksasi > 0) ? round(($nilaiTaksasi / $nilaiPasar) * 100, 1) : 70.0,
            'nilai_taksasi' => $nilaiTaksasi,
            'nilai_likuidasi' => $nilaiTaksasi * 0.70,
        ]];
    }

    private function normalizePhone(?string $hp): string
    {
        $s = preg_replace('/[^\d+]/', '', (string) $hp);
        if (strpos($s, '62') === 0) {
            $s = '0' . substr($s, 2);
        }
        return $s;
    }

    private function getTableColumns(PDO $pdo, string $table): array
    {
        try {
            $stmt = $pdo->query("SHOW COLUMNS FROM `{$table}`");
            $cols = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $cols[$row['Field']] = true;
            }
            return $cols;
        } catch (Throwable $e) {
            return [];
        }
    }
}
