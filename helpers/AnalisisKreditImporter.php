<?php
require_once __DIR__ . '/SimpleXlsxReader.php';
require_once __DIR__ . '/SimpleXlsReader.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/credit_helper.php';

/**
 * AnalisisKreditImporter
 *
 * Service untuk memproses import file Excel (.xlsx & .xls) Analisis Kredit PT. BPR Bank Wonosobo (Perseroda).
 * Mendukung pembacaan template resmi 10 sheet serta auto-detection workbook standar Bank Wonosobo.
 */
class AnalisisKreditImporter
{
    private $reader = null;
    private $filePath;
    private $validationErrors = [];
    private $validationWarnings = [];

    public function __construct(?string $filePath = null)
    {
        $this->filePath = $filePath;
        if ($filePath !== null && $filePath !== '') {
            $this->reader = SimpleXlsxReader::openSpreadsheet($filePath);
        }
    }

    /**
     * Membaca dan mem-parsing seluruh data dari file Excel (.xlsx / .xls)
     */
    public function parse(): array
    {
        if (!$this->reader) {
            throw new Exception("Tidak ada file Excel yang dimuat untuk diparse.");
        }

        $this->validationErrors = [];
        $this->validationWarnings = [];

        // Cek apakah format template standar 10 sheet
        if ($this->reader->hasSheet('DATA NASABAH')) {
            return $this->parseStandardTemplate();
        }

        // Cek apakah format workbook standar Bank Wonosobo (DATA AWAL NASABAH / MASTER NASABAH / ANALISIS)
        if (
            $this->reader->hasSheet('DATA AWAL NASABAH')
            || $this->reader->hasSheet('MASTER NASABAH')
            || $this->reader->hasSheet('ANALISIS')
        ) {
            return $this->parseLegacyReference();
        }

        $sheetsFound = implode(', ', array_slice($this->reader->getSheetNames(), 0, 8));
        throw new Exception(
            "Format template Excel tidak dikenali (Sheet ditemukan: " . ($sheetsFound ?: 'kosong') . "). " .
            "Pastikan Anda mengunggah Template Resmi Analisis Kredit Bank Wonosobo atau file Excel analisa kredit Bank Wonosobo (.xls / .xlsx)."
        );
    }

    /**
     * Parsing file template resmi 10 sheet
     */
    private function parseStandardTemplate(): array
    {
        $dataNasabahRows = $this->reader->readSheetTable('DATA NASABAH', 1, 3);
        $dataPekerjaanRows = $this->reader->hasSheet('DATA PEKERJAAN') ? $this->reader->readSheetTable('DATA PEKERJAAN', 1, 3) : [];
        $dataPinjamanRows = $this->reader->hasSheet('DATA PINJAMAN') ? $this->reader->readSheetTable('DATA PINJAMAN', 1, 3) : [];
        $dataUsahaRows = $this->reader->hasSheet('DATA USAHA') ? $this->reader->readSheetTable('DATA USAHA', 1, 3) : [];
        $dataKeuanganRows = $this->reader->hasSheet('DATA KEUANGAN') ? $this->reader->readSheetTable('DATA KEUANGAN', 1, 3) : [];
        $dataAgunanRows = $this->reader->hasSheet('DATA AGUNAN') ? $this->reader->readSheetTable('DATA AGUNAN', 1, 3) : [];
        $data6cRows = $this->reader->hasSheet('ANALISIS 6C') ? $this->reader->readSheetTable('ANALISIS 6C', 1, 3) : [];
        $dataCddRows = $this->reader->hasSheet('DATA CDD') ? $this->reader->readSheetTable('DATA CDD', 1, 3) : [];
        $dataCatatanRows = $this->reader->hasSheet('CATATAN ANALIS') ? $this->reader->readSheetTable('CATATAN ANALIS', 1, 3) : [];

        $nasabah = $dataNasabahRows[0] ?? [];
        $pekerjaan = $dataPekerjaanRows[0] ?? [];
        $pinjaman = $dataPinjamanRows[0] ?? [];
        $usaha = $dataUsahaRows[0] ?? [];
        $keuangan = $dataKeuanganRows[0] ?? [];
        $c6 = $data6cRows[0] ?? [];
        $cdd = $dataCddRows[0] ?? [];
        $catatan = $dataCatatanRows[0] ?? [];

        if (!empty($nasabah['no_hp'])) {
            $nasabah['no_hp'] = $this->normalizePhone($nasabah['no_hp']);
        }
        if (!empty($nasabah['nik'])) {
            $nasabah['nik'] = preg_replace('/[^\d]/', '', (string) $nasabah['nik']);
        }

        // Normalisasi bunga jika ditulis sebagai desimal (0.15 -> 15)
        if (isset($pinjaman['suku_bunga_tahunan']) && $pinjaman['suku_bunga_tahunan'] !== '') {
            $bunga = SimpleXlsxReader::parseCurrencyValue($pinjaman['suku_bunga_tahunan']);
            if ($bunga > 0 && $bunga <= 1) {
                $bunga = $bunga * 100;
            }
            $pinjaman['suku_bunga_tahunan'] = $bunga;
        }

        return [
            'format' => 'standard_10_sheets',
            'nasabah' => $nasabah,
            'pekerjaan' => $pekerjaan,
            'pinjaman' => $pinjaman,
            'usaha' => $usaha,
            'keuangan' => $keuangan,
            'agunan' => $dataAgunanRows,
            'analisis_6c' => $c6,
            'cdd' => $cdd,
            'catatan_analis' => $catatan
        ];
    }

    /**
     * Dynamic parsing untuk workbook analisa kredit Bank Wonosobo (.xls / .xlsx)
     * (sheet: MASTER NASABAH, DATA AWAL NASABAH, ANALISIS, TANAH BANGUNAN, KENDARAAN, DEPOSITO, NERACA, 6 C, SCORE, CDD)
     */
    private function parseLegacyReference(): array
    {
        $rawAwal = $this->reader->hasSheet('DATA AWAL NASABAH') ? $this->reader->readSheetRaw('DATA AWAL NASABAH') : [];
        $rawMaster = $this->reader->hasSheet('MASTER NASABAH') ? $this->reader->readSheetRaw('MASTER NASABAH') : [];
        $rawAnalisis = $this->reader->hasSheet('ANALISIS') ? $this->reader->readSheetRaw('ANALISIS') : [];
        $rawTanah = ($this->reader->hasSheet('TANAH BANGUNAN') && !$this->reader->isSheetHidden('TANAH BANGUNAN'))
            ? $this->reader->readSheetRaw('TANAH BANGUNAN') : [];
        $kendaraanSheets = [];
        foreach ($this->reader->getSheetNames() as $shName) {
            if (preg_match('/^KENDARAAN(\s*\(?\d+\)?)?$/i', trim($shName)) && !$this->reader->isSheetHidden($shName)) {
                $kendaraanSheets[] = $shName;
            }
        }
        $rawKendaraan = !empty($kendaraanSheets) ? $this->reader->readSheetRaw($kendaraanSheets[0]) : [];
        $rawDeposito2 = ($this->reader->hasSheet('DEPOSITO (2)') && !$this->reader->isSheetHidden('DEPOSITO (2)'))
            ? $this->reader->readSheetRaw('DEPOSITO (2)') : [];
        $rawDeposito1 = ($this->reader->hasSheet('DEPOSITO') && !$this->reader->isSheetHidden('DEPOSITO'))
            ? $this->reader->readSheetRaw('DEPOSITO') : [];
        $rawNeraca = $this->reader->hasSheet('NERACA') ? $this->reader->readSheetRaw('NERACA') : [];
        $raw6C = $this->reader->hasSheet('6 C') ? $this->reader->readSheetRaw('6 C') : [];
        $rawScore = $this->reader->hasSheet('SCORE') ? $this->reader->readSheetRaw('SCORE') : [];
        $rawCddTdk = $this->reader->hasSheet('CDD TDK SDRHN') ? $this->reader->readSheetRaw('CDD TDK SDRHN') : [];
        $rawCddSdr = $this->reader->hasSheet('CDD SDHRN') ? $this->reader->readSheetRaw('CDD SDHRN') : [];

        // Catat sheet agunan hidden yang diabaikan & #REF! errors pada workbook
        $auditWarnings = [];
        foreach (['KENDARAAN', 'DEPOSITO (2)', 'KIOS', 'DENAH RUMAH'] as $sh) {
            if ($this->reader->hasSheet($sh) && $this->reader->isSheetHidden($sh)) {
                $auditWarnings[] = ['sheet' => $sh, 'kolom' => 'Visibility', 'pesan' => "Sheet '$sh' berstatus tersembunyi (hidden) di Excel dan diabaikan agar data agunan/nasabah lain tidak ikut terimport."];
            }
        }
        foreach ($this->reader->getSheetNames() as $shName) {
            $refs = $this->reader->getRefErrors($shName);
            if (!empty($refs)) {
                $auditWarnings[] = ['sheet' => $shName, 'kolom' => implode(', ', array_slice($refs, 0, 6)), 'pesan' => "Ditemukan error formula #REF! pada sheet '$shName' (sel: " . implode(', ', array_slice($refs, 0, 8)) . ")."];
            }
        }

        // -----------------------------------------------------------------
        // 1. MASTER NASABAH (opsional, untuk pelengkap CIF, JK, NPWP, wilayah)
        // -----------------------------------------------------------------
        $masterInfo = $this->extractMasterNasabah($rawMaster);

        // -----------------------------------------------------------------
        // 2. DATA AWAL NASABAH (pemohon, pasangan, pekerjaan, pinjaman)
        // -----------------------------------------------------------------
        $awal = $this->extractDataAwalNasabah($rawAwal);

        // -----------------------------------------------------------------
        // 3. ANALISIS (kondisi keuangan, usaha, pengeluaran, RPC)
        // -----------------------------------------------------------------
        $analisis = $this->extractAnalisisSheet($rawAnalisis);

        // -----------------------------------------------------------------
        // 4. NERACA (sebelum & sesudah kredit + detail analisa usaha)
        // -----------------------------------------------------------------
        $neraca = $this->extractNeracaSheet($rawNeraca);

        // -----------------------------------------------------------------
        // 5. AGUNAN: TANAH BANGUNAN, KENDARAAN, DEPOSITO
        // -----------------------------------------------------------------
        $alamatDefault = $awal['alamat_ktp'] ?: ($analisis['alamat_sekarang'] ?? '');
        $namaDebitur = $awal['nama_debitur'] ?: ($masterInfo['nama'] ?? ($analisis['nama_debitur'] ?? ''));

        $agunanList = [];
        foreach ($this->extractTanahBangunan($rawTanah, $namaDebitur, $alamatDefault) as $agTanah) {
            $agunanList[] = $agTanah;
        }
        $seenKendKeys = [];
        foreach ($kendaraanSheets as $kSheet) {
            $kRaw = $this->reader->readSheetRaw($kSheet);
            foreach ($this->extractKendaraan($kRaw, $namaDebitur, $alamatDefault) as $agKend) {
                $dedupKey = strtoupper(trim(($agKend['no_bpkb'] ?? '') . '|' . ($agKend['no_polisi'] ?? '') . '|' . ($agKend['no_rangka'] ?? '')));
                if ($dedupKey !== '||' && isset($seenKendKeys[$dedupKey])) {
                    continue;
                }
                if ($dedupKey !== '||') {
                    $seenKendKeys[$dedupKey] = true;
                }
                $agunanList[] = $agKend;
            }
        }
        $depositoRows = !empty($rawDeposito2) ? $rawDeposito2 : $rawDeposito1;
        foreach ($this->extractDeposito($depositoRows, $namaDebitur, $alamatDefault) as $agDep) {
            $agunanList[] = $agDep;
        }
        if (!empty($rawDeposito2) && !empty($rawDeposito1)) {
            $existingBilyet = array_column($agunanList, 'nomor_dokumen');
            foreach ($this->extractDeposito($rawDeposito1, $namaDebitur, $alamatDefault) as $agDep2) {
                if (!in_array($agDep2['nomor_dokumen'], $existingBilyet, true)) {
                    $agunanList[] = $agDep2;
                }
            }
        }

        // -----------------------------------------------------------------
        // 6. ANALISIS 6C & SCORE
        // -----------------------------------------------------------------
        $score6C = $this->extract6CAndScore($raw6C, $rawScore);

        // -----------------------------------------------------------------
        // 7. CDD
        // -----------------------------------------------------------------
        $cdd = $this->extractCddSheet($rawCddTdk, $rawCddSdr, $masterInfo);

        // Gabungkan & sinkronkan nilai antar-sheet
        $tglAnalisa = $awal['tanggal_analisa'] ?: ($score6C['tanggal'] ?? date('Y-m-d'));
        $tglLahir = $awal['tanggal_lahir'] ?: ($masterInfo['tanggal_lahir'] ?? '');
        $nik = preg_replace('/[^\d]/', '', (string) ($awal['nik'] ?: ($masterInfo['nik'] ?? '') ?: ($cdd['nik'] ?? '')));
        $noHp = $this->normalizePhone($awal['no_hp'] ?: ($masterInfo['no_hp'] ?? '') ?: ($analisis['no_hp'] ?? ''));
        $pekerjaanText = $awal['pekerjaan'] ?: ($masterInfo['pekerjaan'] ?? '') ?: ($analisis['pekerjaan'] ?? 'WIRASWASTA');

        $namaPasangan = $awal['nama_pasangan'] ?: ($analisis['nama_pasangan'] ?? '') ?: ($cdd['nama_ahli_waris'] ?? '');
        $statusKawin = $masterInfo['status_perkawinan'] ?? ($namaPasangan !== '' ? 'menikah' : 'lajang');
        $jk = $masterInfo['jenis_kelamin'] ?? ($cdd['jenis_kelamin'] ?? 'L');

        $plafon = $awal['plafon'] ?: ($analisis['plafon'] ?? 0) ?: ($score6C['plafon'] ?? 0);
        $jw = $awal['jangka_waktu'] ?: ($analisis['jangka_waktu'] ?? 0) ?: ($score6C['jangka_waktu'] ?? 12);
        $sukuBunga = $awal['suku_bunga'] ?: ($analisis['suku_bunga'] ?? 0) ?: ($score6C['suku_bunga'] ?? 15.0);

        $tujuan = $awal['tujuan_pinjaman'] ?: ($analisis['tujuan_pinjaman'] ?? 'Modal Usaha / Konsumtif');
        $jenisPinjaman = $awal['jenis_pinjaman'] ?: 'KREDIT UMUM BULANAN';
        $jenisPenggunaan = $awal['jenis_penggunaan'] ?: '';
        $komiteSkema = $this->detectSistemFromWorkbook($jenisPinjaman, $tujuan);
        $sistemAngsuran = normalizeSistemAngsuran(
            (string) ($komiteSkema['sistem'] ?? ''),
            $jenisPinjaman,
            $tujuan
        );

        $angsuranHitung = hitungAngsuranKredit((float) $plafon, (float) $sukuBunga, (int) ($jw ?: 12), $sistemAngsuran);
        // Acuan angsuran: CATATAN KOMITE / sheet komite. Jangan pakai PMT DATA AWAL jika skemanya bukan ANUITAS.
        $angsuranEst = (float) ($komiteSkema['angsuran'] ?? 0);
        if ($angsuranEst <= 0 && $sistemAngsuran === 'ANUITAS') {
            $angsuranEst = $awal['angsuran_estimasi'] ?: ($analisis['angsuran_estimasi'] ?? 0);
            if ($angsuranEst <= 0 && !empty($score6C['angsuran_6c'])) {
                $angsuranEst = $score6C['angsuran_6c'];
            }
        }
        if ($angsuranEst <= 0) {
            $angsuranEst = $angsuranHitung['angsuran_bulanan'] ?? 0;
        }

        $namaUsaha = $awal['nama_instansi'] ?: ($analisis['nama_usaha'] ?? '') ?: ($pekerjaanText ?: 'Usaha Debitur');
        $bidangUsaha = $analisis['bidang_usaha'] ?: ($awal['departemen_bagian'] ?: 'PERDAGANGAN');
        $alamatUsaha = $analisis['alamat_usaha'] ?: ($awal['alamat_instansi'] ?: $awal['alamat_pekerjaan']);
        $lamaUsaha = $awal['lama_usaha'] ?: ($analisis['lama_usaha'] ?? '');

        // PRIORITAS SUMBER USAHA: sheet NERACA (perhitungan utama & tidak kena #REF!/mislink D29), fallback ke ANALISIS
        $omzet = ($neraca['omzet_per_bulan'] ?? 0) > 0 ? $neraca['omzet_per_bulan'] : ($analisis['omzet_per_bulan'] ?? 0);
        $hpp = ($neraca['hpp'] ?? 0) > 0 ? $neraca['hpp'] : ($analisis['hpp'] ?? 0);
        $biayaTk = ($neraca['biaya_tenaga_kerja'] ?? 0) > 0 ? $neraca['biaya_tenaga_kerja'] : ($analisis['biaya_tenaga_kerja'] ?? 0);
        $biayaOps = ($neraca['biaya_operasional'] ?? 0) > 0 ? $neraca['biaya_operasional'] : ($analisis['biaya_operasional'] ?? 0);
        $biayaSewa = $neraca['biaya_sewa'] ?? 0;
        $biayaLain = ($neraca['biaya_lainnya'] ?? 0) > 0 ? $neraca['biaya_lainnya'] : ($analisis['biaya_lainnya'] ?? 0);
        $pendapatanLain = ($analisis['pendapatan_lain'] ?? 0) + ($analisis['pendapatan_pasangan'] ?? 0);

        // Untuk usaha musiman/pertanian (tidak memakai label OMSET/HPP di NERACA/ANALISIS),
        // gunakan keuntungan bersih usaha per bulan dari sheet ANALISIS/NERACA sebagai dasar omset bersih.
        $labaUsahaSheet = ($analisis['pendapatan_bersih_usaha'] ?? 0) > 0
            ? (float) $analisis['pendapatan_bersih_usaha']
            : (float) ($neraca['keuntungan_usaha_bulanan'] ?? 0);
        if ($omzet <= 0 && $hpp <= 0 && $biayaTk <= 0 && $biayaOps <= 0 && $biayaLain <= 0 && $labaUsahaSheet > 0) {
            $omzet = $labaUsahaSheet;
        }

        if (($neraca['biaya_tenaga_kerja'] ?? 0) > 0 && ($analisis['biaya_tenaga_kerja'] ?? 0) > 0
            && abs($neraca['biaya_tenaga_kerja'] - $analisis['biaya_tenaga_kerja']) > 1) {
            $auditWarnings[] = [
                'sheet' => 'ANALISIS vs NERACA',
                'kolom' => 'Biaya Tenaga Kerja',
                'pesan' => 'Ditemukan selisih referensi pada sheet ANALISIS (Rp ' . number_format($analisis['biaya_tenaga_kerja'], 0, ',', '.') . ') vs sheet NERACA (Rp ' . number_format($neraca['biaya_tenaga_kerja'], 0, ',', '.') . '). Sistem memakai sumber utama sheet NERACA.'
            ];
        }

        $pengRumahTangga = ($neraca['pengeluaran_rumah_tangga'] ?? 0) > 0 ? $neraca['pengeluaran_rumah_tangga'] : ($analisis['pengeluaran_rumah_tangga'] ?? 0);
        $pengListrikAir = ($neraca['pengeluaran_listrik_air'] ?? 0) > 0 ? $neraca['pengeluaran_listrik_air'] : ($analisis['pengeluaran_listrik_air'] ?? 0);
        $pengAngsuranBank = ($neraca['pengeluaran_angsuran_bank'] ?? 0) > 0 ? $neraca['pengeluaran_angsuran_bank'] : ($analisis['pengeluaran_angsuran_bank'] ?? 0);
        $pengAngsuranBawon = ($neraca['pengeluaran_angsuran_bawon'] ?? 0) > 0 ? $neraca['pengeluaran_angsuran_bawon'] : ($analisis['pengeluaran_angsuran_bawon'] ?? 0);
        $pengSosial = ($neraca['pengeluaran_sosial_lain'] ?? 0) > 0 ? $neraca['pengeluaran_sosial_lain'] : ($analisis['pengeluaran_sosial_lain'] ?? 0);

        $usahaCalc = hitungAnalisisUsahaDanRepayment([
            'omset_per_bulan' => $omzet,
            'pendapatan_lain' => $pendapatanLain,
            'biaya_bahan_baku' => $hpp,
            'biaya_gaji' => $biayaTk,
            'biaya_operasional_usaha' => $biayaOps,
            'biaya_sewa' => $biayaSewa,
            'biaya_lainnya' => $biayaLain,
            'pengeluaran_rumah_tangga' => $pengRumahTangga,
            'pengeluaran_listrik_air' => $pengListrikAir,
            'pengeluaran_sosial_lain' => $pengSosial,
            'cicilan_lain' => $pengAngsuranBank,
            'angsuran_bank_wonosobo_existing' => $pengAngsuranBawon,
            'penghasilan_profil' => $masterInfo['penghasilan_per_bulan'] ?? 0,
            'jumlah_kredit' => $plafon,
            'suku_bunga' => $sukuBunga,
            'jangka_waktu' => $jw ?: 12,
            'sistem_angsuran' => $sistemAngsuran,
            'angsuran_diajukan' => $angsuranEst,
        ]);

        $labaBersihUsaha = $usahaCalc['keuntungan_bersih_usaha'];
        if ($labaBersihUsaha <= 0 && $labaUsahaSheet > 0) {
            $labaBersihUsaha = $labaUsahaSheet;
        }
        $totalPengeluaran = $usahaCalc['total_pengeluaran_rutin'];
        $pendapatanBersih = $usahaCalc['pendapatan_bersih'];
        $pendapatanBersihSheet = ($analisis['pendapatan_bersih'] ?? 0) > 0
            ? (float) $analisis['pendapatan_bersih']
            : (float) ($neraca['pendapatan_bersih'] ?? 0);
        if ($pendapatanBersih <= 0 && $pendapatanBersihSheet > 0) {
            $pendapatanBersih = $pendapatanBersihSheet;
        }
        $repaymentCapacity = $usahaCalc['repayment_capacity'];
        $rcSheet = ($analisis['repayment_capacity'] ?? 0) > 0
            ? (float) $analisis['repayment_capacity']
            : (float) ($neraca['repayment_capacity'] ?? 0);
        if ($rcSheet > 0) {
            $repaymentCapacity = $rcSheet;
        }

        $penghasilanProfil = (float) ($masterInfo['penghasilan_per_bulan'] ?? 0);
        if ($penghasilanProfil > 0 && $pendapatanBersih > 0 && abs($penghasilanProfil - $pendapatanBersih) > 50000) {
            $auditWarnings[] = [
                'sheet' => 'MASTER NASABAH vs NERACA',
                'kolom' => 'Penghasilan Profil vs Pendapatan Bersih',
                'pesan' => 'Penghasilan profil MASTER NASABAH (Rp ' . number_format($penghasilanProfil, 0, ',', '.') . ') berbeda dengan hasil analisis usaha/pendapatan bersih (Rp ' . number_format($pendapatanBersih, 0, ',', '.') . '). Keduanya tetap ditampilkan sesuai sumber masing-masing.'
            ];
        }

        // Validasi CIF vs Nasabah ID
        $cif = trim((string) ($masterInfo['cif'] ?? ''));
        if ($cif === '') {
            $auditWarnings[] = [
                'sheet' => 'MASTER NASABAH',
                'kolom' => 'cif',
                'pesan' => "Nomor CIF belum tersedia pada workbook (Nasabah ID '" . ($masterInfo['id_nasabah'] ?? '-') . "' tidak disamakan dengan CIF). Aplikasi akan menampilkan '-' sampai petugas melengkapi CIF."
            ];
        }

        // Rekonstruksi logika akuntansi Neraca Sebelum & Sesudah Kredit (tanpa modal plug!)
        $aktTanah = $neraca['aktiva_tanah'] ?? 0;
        $aktKend = $neraca['aktiva_kendaraan'] ?? 0;
        $pasBank = $neraca['pasiva_hutang_bank'] ?? 0;
        $pasBawon = $neraca['pasiva_hutang_bawon'] ?? 0;
        $pasLain = $neraca['pasiva_hutang_lain'] ?? 0;
        $pasModal = $neraca['pasiva_modal'] ?? 0;

        $neracaEval = hitungNeracaSebelumDanSesudah([
            'aktiva_kas' => $neraca['aktiva_kas'] ?? 0,
            'aktiva_tabungan' => $neraca['aktiva_tabungan'] ?? 0,
            'aktiva_tanah' => $aktTanah,
            'aktiva_kendaraan' => $aktKend,
            'aktiva_stok' => $neraca['aktiva_stok'] ?? 0,
            'aktiva_lainnya' => $neraca['aktiva_lainnya'] ?? 0,
            'pasiva_hutang_lain' => $pasLain,
            'pasiva_hutang_bank' => $pasBank,
            'pasiva_hutang_bawon' => $pasBawon,
            'modal_sebelum_input' => $pasModal,
            'aktiva_kas_sesudah' => $neraca['aktiva_kas_sesudah'] ?? null,
            'aktiva_tabungan_sesudah' => $neraca['aktiva_tabungan_sesudah'] ?? null,
            'aktiva_tanah_sesudah' => $neraca['aktiva_tanah_sesudah'] ?? null,
            'aktiva_kendaraan_sesudah' => $neraca['aktiva_kendaraan_sesudah'] ?? null,
            'aktiva_stok_sesudah' => $neraca['aktiva_stok_sesudah'] ?? null,
            'aktiva_lainnya_sesudah' => $neraca['aktiva_lainnya_sesudah'] ?? null,
            'pasiva_hutang_lain_sesudah' => $neraca['pasiva_hutang_lain_sesudah'] ?? null,
            'pasiva_hutang_bank_sesudah' => $neraca['pasiva_hutang_bank_sesudah'] ?? null,
            'pasiva_pinjaman_bawon_sesudah' => $neraca['pasiva_pinjaman_bawon_sesudah'] ?? null,
            'pencairan_kredit' => $plafon,
            'penggunaan_dana_kredit' => (stripos($tujuan, 'TANAH') !== false ? 'pembelian_tanah' : (stripos($tujuan, 'KENDARAAN') !== false ? 'pembelian_kendaraan' : 'modal_kerja')),
            'harga_aset_dibeli' => 0,
            'bukti_transaksi_ada' => 0,
            'perubahan_modal_sesudah' => 0,
        ], (float) $plafon, (string) $tujuan);

        $totAkt = $neracaEval['sebelum']['total_aktiva'];
        $totPas = $neracaEval['sebelum']['total_pasiva'];

        $catatanNeracaSesText = implode(' ', (array) ($neracaEval['sesudah']['catatan'] ?? []));
        if ($neracaEval['sesudah']['status'] !== 'SEIMBANG' && $catatanNeracaSesText !== '') {
            $auditWarnings[] = [
                'sheet' => 'NERACA SESUDAH KREDIT',
                'kolom' => 'status_neraca_sesudah',
                'pesan' => $catatanNeracaSesText
            ];
        }

        // Hitung 5C & Scoring terbobot resmi Bank Wonosobo
        $totalTaksasiAgunan = 0.0;
        foreach ($agunanList as $agItem) {
            $totalTaksasiAgunan += (float) ($agItem['nilai_taksasi'] ?? 0);
        }
        $totalKewajibanAwal = $pasLain + $pasBank + $pasBawon;
        $scoringEval = hitungScoring5CBankWonosobo([
            'character_score' => $score6C['character'],
            'capacity_score' => $score6C['capacity'],
            'capital_score' => $score6C['capital'],
            'condition_score' => $score6C['condition'],
            'collateral_score' => $score6C['collateral'],
            'repayment_capacity' => $repaymentCapacity,
            'angsuran' => $angsuranEst,
            'total_aktiva' => $totAkt,
            'total_hutang' => $totalKewajibanAwal,
            'nilai_taksasi_jaminan' => $totalTaksasiAgunan,
            'plafon' => $plafon,
        ]);

        $catatanAnalisText = $neraca['catatan_text'] ?: ($score6C['catatan'] ?? '');
        $usiaInfo = hitungUsiaPadaTanggal($tglLahir, $tglAnalisa);

        return [
            'format' => 'legacy_reference',
            'audit_warnings' => $auditWarnings,
            'nasabah' => [
                'tanggal_analisa' => $tglAnalisa,
                'id_nasabah' => !empty($awal['id_pengajuan_awal']) ? $awal['id_pengajuan_awal'] : ($masterInfo['id_nasabah'] ?? ''),
                'cif' => $cif,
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
                'jumlah_tanggungan' => $awal['jumlah_tanggungan'],
                'no_hp' => $noHp,
                'alamat_ktp' => $awal['alamat_ktp'] ?: ($masterInfo['alamat'] ?? ''),
                'alamat_domisili' => $awal['alamat_domisili'] ?: $awal['alamat_ktp'] ?: ($masterInfo['alamat'] ?? ''),
                'dukuh' => $awal['dukuh'] ?? '',
                'desa' => $awal['desa'] ?: ($masterInfo['kelurahan'] ?? ''),
                'kecamatan' => $awal['kecamatan'] ?: ($masterInfo['kecamatan'] ?? ''),
                'kota_kabupaten' => $awal['kota_kabupaten'] ?: ($masterInfo['kabupaten'] ?? 'WONOSOBO'),
                'kode_pos' => $masterInfo['kode_pos'] ?? '',
                'profil_risiko' => $masterInfo['profil_risiko'] ?? '',
                'penghasilan_profil' => $penghasilanProfil,
                'nama_analis' => $awal['nama_analis'] ?? '',
            ],
            'pekerjaan' => [
                'jenis_pekerjaan' => $pekerjaanText,
                'nama_instansi_usaha' => $awal['nama_instansi'] ?: $namaUsaha,
                'alamat_pekerjaan' => $awal['alamat_pekerjaan'] ?: $alamatUsaha,
                'alamat_instansi' => $awal['alamat_instansi'] ?: $alamatUsaha,
                'telepon_kantor' => $awal['telepon_kantor'] ?: ($analisis['telp_usaha'] ?? ''),
                'departemen_bagian' => $awal['departemen_bagian'] ?: $bidangUsaha,
                'jabatan' => $awal['jabatan'] ?: '',
                'penghasilan_per_bulan' => $penghasilanProfil,
                'nama_pasangan' => $namaPasangan,
                'tempat_lahir_pasangan' => $awal['tempat_lahir_pasangan'] ?? '',
                'tanggal_lahir_pasangan' => $awal['tanggal_lahir_pasangan'] ?? '',
                'pekerjaan_pasangan' => $awal['pekerjaan_pasangan'] ?: ($analisis['pekerjaan_pasangan'] ?? ''),
                'alamat_pekerjaan_pasangan' => $awal['alamat_pekerjaan_pasangan'] ?: ($analisis['alamat_pasangan'] ?? ''),
            ],
            'pinjaman' => [
                'jenis_pinjaman' => $jenisPinjaman,
                'jenis_penggunaan' => $jenisPenggunaan,
                'jenis_pengguna' => $jenisPenggunaan,
                'sektor_ekonomi' => $awal['sektor_ekonomi'] ?? '',
                'tujuan_pinjaman' => $tujuan,
                'plafon_pengajuan' => $plafon,
                'jangka_waktu_bulan' => $jw ?: 12,
                'suku_bunga_tahunan' => $sukuBunga ?: 15.0,
                'sistem_angsuran' => $sistemAngsuran,
                'pinjaman_ke' => $awal['pinjaman_ke'] ?: 1,
                'angsuran_total_estimasi' => $angsuranEst,
            ],
            'usaha' => [
                'nama_usaha' => $namaUsaha,
                'jenis_usaha' => $bidangUsaha,
                'alamat_usaha' => $alamatUsaha,
                'bidang_usaha' => $bidangUsaha,
                'lama_usaha' => $lamaUsaha,
                'status_kepemilikan_usaha' => $analisis['status_usaha'] ?? '',
                'omzet_per_bulan' => $omzet,
                'pendapatan_lain' => $pendapatanLain,
                'harga_pokok_penjualan' => $hpp,
                'biaya_tenaga_kerja' => $biayaTk,
                'biaya_operasional' => $biayaOps,
                'biaya_operasional_usaha' => $biayaOps,
                'biaya_sewa' => $biayaSewa,
                'biaya_transportasi' => 0,
                'biaya_listrik_air' => 0,
                'biaya_lainnya' => $biayaLain,
                'pendapatan_bersih_usaha' => $labaBersihUsaha,
            ],
            'keuangan' => [
                'aktiva_kas' => $neraca['aktiva_kas'] ?? 0,
                'aktiva_tabungan' => $neraca['aktiva_tabungan'] ?? 0,
                'aktiva_tanah' => $aktTanah,
                'aktiva_kendaraan' => $aktKend,
                'aktiva_stok' => $neraca['aktiva_stok'] ?? 0,
                'aktiva_lainnya' => $neraca['aktiva_lainnya'] ?? 0,
                'rincian_tanah' => $neraca['rincian_tanah'] ?? [],
                'rincian_kendaraan' => $neraca['rincian_kendaraan'] ?? [],
                'total_aktiva' => $totAkt,
                'pasiva_hutang_bank' => $pasBank,
                'pasiva_hutang_bawon' => $pasBawon,
                'pasiva_hutang_lain' => $pasLain,
                'pasiva_modal' => $pasModal,
                'modal_sebelum_input' => $pasModal,
                'selisih_sebelum' => $neracaEval['sebelum']['selisih'],
                'status_neraca_sebelum' => $neracaEval['sebelum']['status'],
                'total_pasiva' => $totPas,
                // Sesudah kredit (rekonstruksi akuntansi tanpa modal plug)
                'aktiva_kas_sesudah' => $neracaEval['sesudah']['kas'],
                'aktiva_tabungan_sesudah' => $neracaEval['sesudah']['tabungan'],
                'aktiva_tanah_sesudah' => $neracaEval['sesudah']['tanah'],
                'aktiva_kendaraan_sesudah' => $neracaEval['sesudah']['kendaraan'],
                'aktiva_stok_sesudah' => $neracaEval['sesudah']['stok'],
                'aktiva_lainnya_sesudah' => $neracaEval['sesudah']['lainnya'],
                'pasiva_hutang_bank_sesudah' => $neracaEval['sesudah']['pinjaman_bank_lain'],
                'pasiva_hutang_lain_sesudah' => $neracaEval['sesudah']['pajak_pbb'],
                'pasiva_pinjaman_bawon_sesudah' => $neracaEval['sesudah']['pinjaman_bawon'],
                'pasiva_modal_sesudah' => $neracaEval['sesudah']['modal'],
                'total_aktiva_sesudah' => $neracaEval['sesudah']['total_aktiva'],
                'total_pasiva_sesudah' => $neracaEval['sesudah']['total_pasiva'],
                'pencairan_kredit' => $neracaEval['sesudah']['pencairan_kredit'],
                'penggunaan_dana_kredit' => $neracaEval['sesudah']['penggunaan_dana_kredit'],
                'harga_aset_dibeli' => $neracaEval['sesudah']['harga_aset_dibeli'],
                'bukti_transaksi_ada' => $neracaEval['sesudah']['bukti_transaksi_ada'] ? 1 : 0,
                'selisih_sesudah' => $neracaEval['sesudah']['selisih'],
                'status_neraca_sesudah' => $neracaEval['sesudah']['status'],
                'catatan_neraca_sesudah' => $catatanNeracaSesText,
                // Cashflow pengeluaran
                'pengeluaran_rumah_tangga' => $pengRumahTangga,
                'pengeluaran_listrik_air' => $pengListrikAir,
                'pengeluaran_angsuran_bank' => $pengAngsuranBank,
                'pengeluaran_angsuran_bawon' => $pengAngsuranBawon,
                'pengeluaran_sosial_lain' => $pengSosial,
                'total_pengeluaran' => $totalPengeluaran,
                'pendapatan_bersih' => $pendapatanBersih,
                'repayment_capacity' => $repaymentCapacity,
            ],
            'agunan' => $agunanList,
            'analisis_6c' => [
                'score_character' => $score6C['character'],
                'score_capacity' => $score6C['capacity'],
                'score_capital' => $score6C['capital'],
                'score_collateral' => $score6C['collateral'],
                'score_condition' => $score6C['condition'],
                'score_constraint' => $score6C['constraint'],
                'total_score_excel' => $score6C['total_score'],
                'weighted_score' => $scoringEval['weighted_score'],
                'keputusan_score' => $scoringEval['keputusan'],
                'capacity_ratio' => $scoringEval['capacity_ratio'],
                'capital_ratio' => $scoringEval['capital_ratio'],
                'collateral_ratio' => $scoringEval['collateral_ratio'],
                'kesimpulan_6c' => $catatanAnalisText ?: 'Memenuhi syarat kelayakan kredit.',
                'rekomendasi_6c' => $scoringEval['keputusan'],
                'catatan_character' => $analisis['indikasi_karakter'] ? ('Karakter ' . $analisis['indikasi_karakter'] . ', gaya hidup ' . ($analisis['gaya_hidup'] ?: '-')) : '',
                'catatan_capacity' => 'RPC Rp ' . number_format($repaymentCapacity, 0, ',', '.') . ' vs Angsuran Rp ' . number_format($angsuranEst, 0, ',', '.') . ' (' . $scoringEval['capacity_ratio'] . '%)',
                'catatan_capital' => 'Aktiva Rp ' . number_format($totAkt, 0, ',', '.') . ' vs Hutang Rp ' . number_format($totalKewajibanAwal, 0, ',', '.'),
                'catatan_collateral' => 'Taksasi Agunan Rp ' . number_format($totalTaksasiAgunan, 0, ',', '.') . ' vs Plafon Rp ' . number_format($plafon, 0, ',', '.') . ' (' . $scoringEval['collateral_ratio'] . '%)',
                'catatan_condition' => '',
                'catatan_constraint' => '',
            ],
            'cdd' => $cdd,
            'catatan_analis' => [
                'hasil_survei' => $catatanAnalisText ?: 'Peninjauan objek dan usaha telah dilaksanakan.',
                'rekomendasi_analis' => $scoringEval['keputusan'],
                'keterangan_tambahan' => $catatanAnalisText,
            ]
        ];
    }

    // =========================================================================
    // EXTRACTORS UNTUK WORKBOOK STANDAR BANK WONOSOBO
    // =========================================================================

    private function extractMasterNasabah(array $raw): array
    {
        $res = [
            'id_nasabah' => '', 'cif' => '', 'nama' => '', 'status_perkawinan' => null,
            'jenis_kelamin' => null, 'tempat_lahir' => '', 'tanggal_lahir' => '',
            'nik' => '', 'npwp' => '', 'ibu_kandung' => '', 'alamat' => '',
            'kelurahan' => '', 'kecamatan' => '', 'kabupaten' => '',
            'kode_pos' => '', 'no_hp' => '', 'pekerjaan' => '',
            'penghasilan_per_bulan' => 0, 'profil_risiko' => '',
        ];
        if (empty($raw)) {
            return $res;
        }
        foreach ($raw as $rNum => $cells) {
            foreach ($cells as $cIdx => $val) {
                $lbl = trim((string) $val);
                if ($lbl === '') {
                    continue;
                }
                $next = trim((string) ($cells[$cIdx + 1] ?? ''));
                $next2 = trim((string) ($cells[$cIdx + 2] ?? ''));
                $valAfter = ($next !== '' && $next !== ':') ? $next : $next2;

                if (stripos($lbl, 'Nasabah ID') !== false && $valAfter !== '') {
                    $res['id_nasabah'] = $valAfter;
                } elseif (preg_match('/^No\.?\s*CIF|^CIF\s*:/i', $lbl) && $valAfter !== '' && $valAfter !== '-') {
                    $res['cif'] = $valAfter;
                } elseif (preg_match('/^Nama\s*:/i', $lbl) && $valAfter !== '') {
                    $res['nama'] = $valAfter;
                } elseif (preg_match('/^Status\s*:/i', $lbl) && $valAfter !== '') {
                    $st = strtoupper($valAfter);
                    if ($st === 'K' || stripos($st, 'KAWIN') !== false || stripos($st, 'MENIKAH') !== false) {
                        $res['status_perkawinan'] = 'menikah';
                    } elseif ($st === 'B' || stripos($st, 'BELUM') !== false || stripos($st, 'LAJANG') !== false) {
                        $res['status_perkawinan'] = 'lajang';
                    } elseif ($st === 'D' || stripos($st, 'DUDA') !== false) {
                        $res['status_perkawinan'] = 'duda';
                    } elseif ($st === 'J' || stripos($st, 'JANDA') !== false) {
                        $res['status_perkawinan'] = 'janda';
                    }
                } elseif (preg_match('/^JK\s*:/i', $lbl) && $valAfter !== '') {
                    $jk = strtoupper(substr($valAfter, 0, 1));
                    if ($jk === 'L' || $jk === 'P') {
                        $res['jenis_kelamin'] = $jk;
                    }
                } elseif (stripos($lbl, 'Tmp Lahir') !== false && $valAfter !== '') {
                    $res['tempat_lahir'] = $valAfter;
                } elseif (stripos($lbl, 'Tgl Lahir') !== false) {
                    $dt = SimpleXlsxReader::parseDateValue($valAfter ?: ($cells[$cIdx + 2] ?? ''));
                    if ($dt) {
                        $res['tanggal_lahir'] = $dt;
                    }
                } elseif (stripos($lbl, 'No Identitas') !== false && $valAfter !== '') {
                    $res['nik'] = preg_replace('/[^\d]/', '', $valAfter);
                } elseif (stripos($lbl, 'NPWP') !== false && $valAfter !== '' && $valAfter !== '-') {
                    $res['npwp'] = $valAfter;
                } elseif (stripos($lbl, 'Ibu Kandung') !== false && $valAfter !== '') {
                    $res['ibu_kandung'] = $valAfter;
                } elseif (preg_match('/^Alamat\s*:/i', $lbl) && $valAfter !== '') {
                    $res['alamat'] = $valAfter;
                } elseif (stripos($lbl, 'Kelurahan') !== false && $valAfter !== '') {
                    $res['kelurahan'] = $valAfter;
                } elseif (stripos($lbl, 'Kecamatan') !== false && $valAfter !== '') {
                    $res['kecamatan'] = $valAfter;
                } elseif (stripos($lbl, 'Kabupaten') !== false && $valAfter !== '') {
                    $res['kabupaten'] = $valAfter;
                } elseif (stripos($lbl, 'Kode Pos') !== false && $valAfter !== '') {
                    $res['kode_pos'] = $valAfter;
                } elseif (stripos($lbl, 'Phone') !== false && $valAfter !== '' && $valAfter !== '/') {
                    $res['no_hp'] = $valAfter;
                } elseif (preg_match('/^Pekerjaan\s*:/i', $lbl) && $valAfter !== '') {
                    $res['pekerjaan'] = $valAfter;
                } elseif (stripos($lbl, 'Penghasilan / Bulan') !== false) {
                    $res['penghasilan_per_bulan'] = SimpleXlsxReader::parseCurrencyValue($valAfter);
                } elseif (stripos($lbl, 'Profil Resiko') !== false || stripos($lbl, 'Profil Risiko') !== false) {
                    $res['profil_risiko'] = strtoupper($valAfter);
                }
            }
        }
        return $res;
    }

    private function extractDataAwalNasabah(array $raw): array
    {
        $out = [
            'tanggal_analisa' => '', 'nama_debitur' => '', 'tempat_lahir' => '', 'tanggal_lahir' => '',
            'pekerjaan' => '', 'alamat_pekerjaan' => '',
            'nama_pasangan' => '', 'tempat_lahir_pasangan' => '', 'tanggal_lahir_pasangan' => '',
            'pekerjaan_pasangan' => '', 'alamat_pekerjaan_pasangan' => '',
            'alamat_ktp' => '', 'dukuh' => '', 'desa' => '', 'kecamatan' => '', 'kota_kabupaten' => '',
            'no_hp' => '', 'nik' => '', 'jumlah_tanggungan' => 0,
            'plafon' => 0.0, 'jangka_waktu' => 0, 'suku_bunga' => 0.0, 'angsuran_estimasi' => 0.0,
            'alamat_domisili' => '', 'ibu_kandung' => '', 'nama_instansi' => '', 'alamat_instansi' => '',
            'telepon_kantor' => '', 'departemen_bagian' => '', 'jabatan' => '', 'lama_usaha' => '',
            'tujuan_pinjaman' => '', 'nama_analis' => '', 'pinjaman_ke' => 1, 'jenis_pinjaman' => '', 'jenis_penggunaan' => '',
            'sektor_ekonomi' => '',
        ];
        if (empty($raw)) {
            return $out;
        }

        $inSpouse = false;
        foreach ($raw as $rNum => $cells) {
            $lbl = strtoupper(trim((string) ($cells[1] ?? '')));
            $val = trim((string) ($cells[2] ?? ''));
            if ($lbl === '') {
                continue;
            }

            if (strpos($lbl, 'TANGGAL ANALISA') !== false) {
                $out['tanggal_analisa'] = SimpleXlsxReader::parseDateValue($val) ?: '';
            } elseif (preg_match('/^(ID\s*PENGAJUAN|NO\.?\s*PENGAJUAN|NOMOR\s*PENGAJUAN|NASABAH\s*ID|ID\s*NASABAH)$/i', $lbl)) {
                $out['id_pengajuan_awal'] = $val;
            } elseif (strpos($lbl, 'NAMA DEBITUR') !== false) {
                $inSpouse = false;
                $out['nama_debitur'] = $val;
            } elseif (strpos($lbl, 'SUAMI/ISTRI') !== false) {
                $inSpouse = true;
                $out['nama_pasangan'] = $val;
            } elseif ($lbl === 'TTL') {
                $tempat = '';
                $tgl = '';
                if ($val !== '' && strpos($val, ',') !== false) {
                    $parts = explode(',', $val, 2);
                    $tempat = trim($parts[0]);
                    $tgl = SimpleXlsxReader::parseDateValue(trim($parts[1])) ?: '';
                }
                if ($tgl === '' && !empty($cells[3])) {
                    $tgl = SimpleXlsxReader::parseDateValue($cells[3]) ?: '';
                }
                if ($tgl === '' && !empty($cells[8])) {
                    $tgl = SimpleXlsxReader::parseDateValue($cells[8]) ?: '';
                }
                if ($inSpouse) {
                    $out['tempat_lahir_pasangan'] = $tempat;
                    $out['tanggal_lahir_pasangan'] = $tgl;
                } else {
                    $out['tempat_lahir'] = $tempat ?: 'WONOSOBO';
                    $out['tanggal_lahir'] = $tgl;
                }
            } elseif ($lbl === 'PEKERJAAN') {
                if ($inSpouse) {
                    $out['pekerjaan_pasangan'] = $val;
                } else {
                    $out['pekerjaan'] = $val;
                }
            } elseif (strpos($lbl, 'ALAMAT PEKERJAAN') !== false) {
                if ($inSpouse) {
                    $out['alamat_pekerjaan_pasangan'] = $val;
                } else {
                    $out['alamat_pekerjaan'] = $val;
                }
            } elseif (strpos($lbl, 'ALAMAT SESUAI KTP') !== false) {
                $inSpouse = false;
                $out['alamat_ktp'] = $val;
            } elseif ($lbl === 'DUKUH') {
                $out['dukuh'] = $val;
            } elseif ($lbl === 'DESA') {
                $out['desa'] = $val;
            } elseif ($lbl === 'KECAMATAN') {
                $out['kecamatan'] = $val;
            } elseif (strpos($lbl, 'KOTA/KABUPATEN') !== false || $lbl === 'KABUPATEN') {
                $out['kota_kabupaten'] = $val;
            } elseif (strpos($lbl, 'NO HP') !== false) {
                $out['no_hp'] = $val;
            } elseif (strpos($lbl, 'NO KTP') !== false) {
                $out['nik'] = preg_replace('/[^\d]/', '', $val);
            } elseif (strpos($lbl, 'JML TANGGUNGAN') !== false) {
                $out['jumlah_tanggungan'] = (int) preg_replace('/[^\d]/', '', $val);
            } elseif ($lbl === 'PLAFON') {
                $out['plafon'] = SimpleXlsxReader::parseCurrencyValue($val);
            } elseif (strpos($lbl, 'JANGKA WAKTU') !== false) {
                $out['jangka_waktu'] = (int) preg_replace('/[^\d]/', '', $val);
            } elseif ($lbl === 'BUNGA') {
                $b = SimpleXlsxReader::parseCurrencyValue($val);
                if ($b > 0 && $b <= 1) {
                    $b = $b * 100;
                }
                $out['suku_bunga'] = $b;
                if (!empty($cells[4])) {
                    $out['angsuran_estimasi'] = SimpleXlsxReader::parseCurrencyValue($cells[4]);
                }
            } elseif (strpos($lbl, 'ALAMAT') !== false && strpos($lbl, 'RUMAH') !== false) {
                $out['alamat_domisili'] = $val;
            } elseif (strpos($lbl, 'IBU KANDUNG') !== false) {
                $out['ibu_kandung'] = $val;
            } elseif (strpos($lbl, 'NAMA INSTANSI') !== false) {
                $out['nama_instansi'] = $val;
            } elseif (strpos($lbl, 'ALAMAT INSTANSI') !== false) {
                $out['alamat_instansi'] = $val;
            } elseif (strpos($lbl, 'TELP KANTOR') !== false) {
                $out['telepon_kantor'] = $val;
            } elseif (strpos($lbl, 'DEPARTEMEN') !== false) {
                $out['departemen_bagian'] = $val;
            } elseif ($lbl === 'JABATAN') {
                $out['jabatan'] = $val;
            } elseif (strpos($lbl, 'LAMA USAHA') !== false) {
                $out['lama_usaha'] = $val;
            } elseif (strpos($lbl, 'TUJUAN PINJAMAN') !== false) {
                $out['tujuan_pinjaman'] = $val;
            } elseif ($lbl === 'ANALIS' || strpos($lbl, 'NAMA ANALIS') !== false) {
                $out['nama_analis'] = $val;
            } elseif (strpos($lbl, 'PINJAMAN KE') !== false) {
                $out['pinjaman_ke'] = (int) preg_replace('/[^\d]/', '', $val) ?: 1;
            } elseif (strpos($lbl, 'JENIS PINJAMAN') !== false) {
                $out['jenis_pinjaman'] = $val;
            } elseif (strpos($lbl, 'JENIS PENGGUNAAN') !== false) {
                $out['jenis_penggunaan'] = $val;
            } elseif (strpos($lbl, 'SEKTOR EKONOMI') !== false) {
                $out['sektor_ekonomi'] = $val;
            }
        }
        return $out;
    }

    private function extractAnalisisSheet(array $raw): array
    {
        $out = [
            'nama_debitur' => '', 'pekerjaan' => '', 'no_hp' => '', 'alamat_sekarang' => '',
            'plafon' => 0.0, 'jangka_waktu' => 0, 'tujuan_pinjaman' => '', 'suku_bunga' => 0.0,
            'gaya_hidup' => '', 'indikasi_karakter' => '',
            'nama_pasangan' => '', 'pekerjaan_pasangan' => '', 'alamat_pasangan' => '',
            'nama_usaha' => '', 'bidang_usaha' => '', 'alamat_usaha' => '',
            'telp_usaha' => '', 'lama_usaha' => '', 'status_usaha' => '',
            'omzet_per_bulan' => 0.0, 'hpp' => 0.0, 'biaya_tenaga_kerja' => 0.0,
            'biaya_operasional' => 0.0, 'biaya_lainnya' => 0.0, 'pendapatan_bersih_usaha' => 0.0,
            'pendapatan_lain' => 0.0, 'pendapatan_pasangan' => 0.0,
            'pengeluaran_rumah_tangga' => 0.0, 'pengeluaran_listrik_air' => 0.0,
            'pengeluaran_angsuran_bank' => 0.0, 'pengeluaran_angsuran_bawon' => 0.0,
            'pengeluaran_sosial_lain' => 0.0, 'total_pengeluaran' => 0.0,
            'pendapatan_bersih' => 0.0, 'repayment_capacity' => 0.0, 'angsuran_estimasi' => 0.0,
        ];
        if (empty($raw)) {
            return $out;
        }

        foreach ($raw as $rNum => $cells) {
            // Left column pair: label in col 2, ':' in col 3, value in col 4
            $lblL = strtolower(trim((string) ($cells[2] ?? '')));
            $valL = trim((string) ($cells[4] ?? ''));
            // Right column pair: label in col 6, ':' in col 7, value in col 8
            $lblR = strtolower(trim((string) ($cells[6] ?? '')));
            $valR = trim((string) ($cells[8] ?? ''));

            if ($lblL !== '') {
                if (strpos($lblL, 'nama debitur') !== false) {
                    $out['nama_debitur'] = $valL;
                } elseif ($lblL === 'pekerjaan') {
                    $out['pekerjaan'] = $valL;
                } elseif ($lblL === 'no hp') {
                    $out['no_hp'] = $valL;
                } elseif (strpos($lblL, 'alamat sekarang') !== false) {
                    $out['alamat_sekarang'] = $valL;
                } elseif (strpos($lblL, 'gaya hidup') !== false) {
                    $out['gaya_hidup'] = $valL;
                } elseif (strpos($lblL, 'indikasi karakter') !== false) {
                    $out['indikasi_karakter'] = $valL;
                } elseif (strpos($lblL, 'nama perusahaan') !== false) {
                    $out['nama_usaha'] = $valL;
                } elseif (strpos($lblL, 'bidang usaha') !== false) {
                    $out['bidang_usaha'] = $valL;
                } elseif (strpos($lblL, 'alamat usaha') !== false) {
                    $out['alamat_usaha'] = $valL;
                } elseif (strpos($lblL, 'omset penjualan') !== false) {
                    $out['omzet_per_bulan'] = SimpleXlsxReader::parseCurrencyValue($valL);
                } elseif (strpos($lblL, 'hpp') !== false) {
                    $out['hpp'] = SimpleXlsxReader::parseCurrencyValue($valL);
                } elseif (strpos($lblL, 'biaya tenaga kerja') !== false) {
                    $out['biaya_tenaga_kerja'] = SimpleXlsxReader::parseCurrencyValue($valL);
                } elseif (strpos($lblL, 'biaya operasional') !== false) {
                    $out['biaya_operasional'] = SimpleXlsxReader::parseCurrencyValue($valL);
                } elseif (strpos($lblL, 'biaya lain') !== false) {
                    $out['biaya_lainnya'] = SimpleXlsxReader::parseCurrencyValue($valL);
                } elseif (strpos($lblL, 'pendapatan bersih usaha') !== false) {
                    if (strpos($lblL, 'bulan') === false && strpos($lblL, 'musim') === false && strpos($lblL, 'periode') === false) {
                        $out['pendapatan_bersih_usaha'] = SimpleXlsxReader::parseCurrencyValue($valL);
                    } elseif ($out['pendapatan_bersih_usaha'] <= 0) {
                        $out['pendapatan_bersih_usaha'] = SimpleXlsxReader::parseCurrencyValue($valL);
                    }
                } elseif (strpos($lblL, 'pendapatan lain') !== false) {
                    $out['pendapatan_lain'] = SimpleXlsxReader::parseCurrencyValue($valL);
                } elseif (strpos($lblL, 'pendapatan pasangan') !== false) {
                    $out['pendapatan_pasangan'] = SimpleXlsxReader::parseCurrencyValue($valL);
                } elseif (strpos($lblL, 'total pengeluaran') !== false) {
                    $out['total_pengeluaran'] = SimpleXlsxReader::parseCurrencyValue($valL);
                } elseif (strpos($lblL, 'pendapatan bersih') !== false && strpos($lblL, 'usaha') === false) {
                    $out['pendapatan_bersih'] = SimpleXlsxReader::parseCurrencyValue($valL);
                } elseif (strpos($lblL, 'repayment capacity') !== false) {
                    $out['repayment_capacity'] = SimpleXlsxReader::parseCurrencyValue($valL);
                }
            }

            if ($lblR !== '') {
                if ($lblR === 'plafon') {
                    $out['plafon'] = SimpleXlsxReader::parseCurrencyValue($valR);
                } elseif ($lblR === 'jangka waktu') {
                    $out['jangka_waktu'] = (int) preg_replace('/[^\d]/', '', $valR);
                } elseif (strpos($lblR, 'tujuan penggunaan') !== false) {
                    $out['tujuan_pinjaman'] = $valR;
                } elseif ($lblR === 'bunga') {
                    $b = SimpleXlsxReader::parseCurrencyValue($valR);
                    if ($b > 0 && $b <= 1) {
                        $b *= 100;
                    }
                    $out['suku_bunga'] = $b;
                } elseif (strpos($lblR, 'nama istri/suami') !== false) {
                    $out['nama_pasangan'] = $valR;
                } elseif (strpos($lblR, 'pekerjaan istri/suami') !== false) {
                    $out['pekerjaan_pasangan'] = $valR;
                } elseif (strpos($lblR, 'alamat tempat kerja') !== false) {
                    $out['alamat_pasangan'] = $valR;
                } elseif (strpos($lblR, 'telp/fax') !== false) {
                    $out['telp_usaha'] = $valR;
                } elseif (strpos($lblR, 'lama usaha') !== false) {
                    $out['lama_usaha'] = $valR;
                } elseif (strpos($lblR, 'status usaha') !== false) {
                    $out['status_usaha'] = $valR;
                } elseif (strpos($lblR, 'rumah tangga') !== false) {
                    $out['pengeluaran_rumah_tangga'] = SimpleXlsxReader::parseCurrencyValue($valR);
                } elseif (strpos($lblR, 'listrik') !== false) {
                    $out['pengeluaran_listrik_air'] = SimpleXlsxReader::parseCurrencyValue($valR);
                } elseif (strpos($lblR, 'angsuran bank wonosobo') !== false) {
                    $out['pengeluaran_angsuran_bawon'] = SimpleXlsxReader::parseCurrencyValue($valR);
                } elseif (strpos($lblR, 'angsuran') !== false) {
                    $out['pengeluaran_angsuran_bank'] += SimpleXlsxReader::parseCurrencyValue($valR);
                } elseif (strpos($lblR, 'sosial') !== false) {
                    $out['pengeluaran_sosial_lain'] = SimpleXlsxReader::parseCurrencyValue($valR);
                } elseif (strpos($lblR, 'total pengeluaran') !== false) {
                    $out['total_pengeluaran'] = SimpleXlsxReader::parseCurrencyValue($valR);
                }
            }
        }
        return $out;
    }

    private function extractNeracaSheet(array $raw): array
    {
        $out = [
            'aktiva_kas' => 0.0, 'aktiva_tabungan' => 0.0, 'aktiva_tanah' => 0.0,
            'aktiva_kendaraan' => 0.0, 'aktiva_stok' => 0.0, 'aktiva_lainnya' => 0.0,
            'rincian_tanah' => [], 'rincian_kendaraan' => [],
            'total_aktiva' => 0.0, 'pasiva_hutang_bank' => 0.0, 'pasiva_hutang_bawon' => 0.0,
            'pasiva_hutang_lain' => 0.0, 'pasiva_modal' => 0.0, 'total_pasiva' => 0.0,
            'aktiva_kas_sesudah' => null, 'aktiva_tabungan_sesudah' => null,
            'aktiva_tanah_sesudah' => null, 'aktiva_kendaraan_sesudah' => null,
            'aktiva_stok_sesudah' => null, 'aktiva_lainnya_sesudah' => null,
            'pasiva_hutang_bank_sesudah' => null, 'pasiva_hutang_lain_sesudah' => null,
            'pasiva_pinjaman_bawon_sesudah' => null, 'pasiva_modal_sesudah' => null,
            'total_aktiva_sesudah' => null, 'total_pasiva_sesudah' => null,
            'omzet_per_bulan' => 0.0, 'hpp' => 0.0, 'biaya_tenaga_kerja' => 0.0,
            'biaya_operasional' => 0.0, 'biaya_sewa' => 0.0, 'biaya_lainnya' => 0.0,
            'keuntungan_bersih' => 0.0, 'keuntungan_usaha_bulanan' => 0.0, 'pendapatan_bersih' => 0.0,
            'pengeluaran_rumah_tangga' => 0.0,
            'pengeluaran_listrik_air' => 0.0, 'pengeluaran_angsuran_bank' => 0.0,
            'pengeluaran_angsuran_bawon' => 0.0, 'pengeluaran_sosial_lain' => 0.0,
            'total_pengeluaran' => 0.0, 'repayment_capacity' => 0.0, 'catatan_text' => '',
        ];
        if (empty($raw)) {
            return $out;
        }

        $phase = 'sebelum';
        $aktSection = '';
        $inCatatan = false;
        $catatanLines = [];

        foreach ($raw as $rNum => $cells) {
            $col1 = strtoupper(trim((string) ($cells[1] ?? '')));
            if (strpos($col1, 'SESUDAH KREDIT') !== false) {
                $phase = 'sesudah';
                $aktSection = '';
                if ($out['aktiva_tanah_sesudah'] === null) {
                    $out['aktiva_tanah_sesudah'] = 0.0;
                    $out['aktiva_kendaraan_sesudah'] = 0.0;
                    $out['aktiva_kas_sesudah'] = 0.0;
                    $out['aktiva_tabungan_sesudah'] = 0.0;
                    $out['aktiva_stok_sesudah'] = 0.0;
                    $out['aktiva_lainnya_sesudah'] = 0.0;
                    $out['pasiva_hutang_bank_sesudah'] = 0.0;
                    $out['pasiva_hutang_lain_sesudah'] = 0.0;
                    $out['pasiva_pinjaman_bawon_sesudah'] = 0.0;
                    $out['pasiva_modal_sesudah'] = 0.0;
                }
                continue;
            }

            // Left side (Aktiva col 1-3, Pasiva col 5-6)
            $lblAkt = $col1;
            $valAkt = SimpleXlsxReader::parseCurrencyValue($cells[3] ?? 0);
            $lblPas = strtoupper(trim((string) ($cells[5] ?? '')));
            $valPas = SimpleXlsxReader::parseCurrencyValue($cells[6] ?? 0);

            if ($lblAkt === 'KAS') {
                $aktSection = '';
                if ($phase === 'sebelum') $out['aktiva_kas'] = $valAkt;
                else $out['aktiva_kas_sesudah'] = $valAkt;
            } elseif ($lblAkt === 'TABUNGAN') {
                $aktSection = '';
                if ($phase === 'sebelum') $out['aktiva_tabungan'] = $valAkt;
                else $out['aktiva_tabungan_sesudah'] = $valAkt;
            } elseif (strpos($lblAkt, 'TANAH & BANGUNAN') !== false || strpos($lblAkt, 'TANAH DAN BANGUNAN') !== false) {
                $aktSection = 'tanah';
            } elseif ($lblAkt === 'KENDARAAN') {
                $aktSection = 'kendaraan';
            } elseif (strpos($lblAkt, 'STOK BARANG') !== false) {
                $aktSection = '';
                if ($phase === 'sebelum') $out['aktiva_stok'] = $valAkt;
                else $out['aktiva_stok_sesudah'] = $valAkt;
            } elseif ($lblAkt === 'JUMLAH') {
                $aktSection = '';
                $totA = SimpleXlsxReader::parseCurrencyValue($cells[2] ?? ($cells[3] ?? 0));
                if ($phase === 'sebelum') {
                    $out['total_aktiva'] = $totA;
                    $out['total_pasiva'] = $valPas ?: $totA;
                } else {
                    $out['total_aktiva_sesudah'] = $totA;
                    $out['total_pasiva_sesudah'] = $valPas ?: $totA;
                }
            } elseif ($lblAkt !== '' && !in_array($lblAkt, ['SEBELUM KREDIT', 'NERACA', 'AKTIVA'], true) && $valAkt > 0) {
                if ($aktSection === 'tanah') {
                    if ($phase === 'sebelum') {
                        $out['aktiva_tanah'] += $valAkt;
                        $out['rincian_tanah'][] = ['nama' => trim((string) ($cells[1] ?? '')), 'nilai' => $valAkt];
                    } else {
                        $out['aktiva_tanah_sesudah'] += $valAkt;
                    }
                } elseif ($aktSection === 'kendaraan') {
                    if ($phase === 'sebelum') {
                        $out['aktiva_kendaraan'] += $valAkt;
                        $out['rincian_kendaraan'][] = ['nama' => trim((string) ($cells[1] ?? '')), 'nilai' => $valAkt];
                    } else {
                        $out['aktiva_kendaraan_sesudah'] += $valAkt;
                    }
                }
            }

            if (strpos($lblPas, 'PAJAK') !== false) {
                if ($phase === 'sebelum') $out['pasiva_hutang_lain'] = $valPas;
                else $out['pasiva_hutang_lain_sesudah'] = $valPas;
            } elseif (strpos($lblPas, 'PINJAMAN BANK LAIN') !== false) {
                if ($phase === 'sebelum') $out['pasiva_hutang_bank'] = $valPas;
                else $out['pasiva_hutang_bank_sesudah'] = $valPas;
            } elseif (strpos($lblPas, 'PINJAMAN BANK WONOSOBO') !== false) {
                if ($phase === 'sebelum') $out['pasiva_hutang_bawon'] = $valPas;
                else $out['pasiva_pinjaman_bawon_sesudah'] = $valPas;
            } elseif ($lblPas === 'MODAL') {
                if ($phase === 'sebelum') $out['pasiva_modal'] = $valPas;
                else $out['pasiva_modal_sesudah'] = $valPas;
            }

            // Right side (Analisa Usaha col 9/10 -> AA=27 or P=16)
            $col9 = strtoupper(trim((string) ($cells[9] ?? '')));
            $col10 = strtoupper(trim((string) ($cells[10] ?? '')));
            if (strpos($col9, 'CATATAN') !== false) {
                $inCatatan = true;
                continue;
            }
            if ($inCatatan && !empty($cells[9])) {
                $line = trim((string) $cells[9]);
                if ($line !== '') {
                    $catatanLines[] = $line;
                }
            }

            $aaVal = SimpleXlsxReader::parseCurrencyValue($cells[27] ?? 0);
            $pVal = SimpleXlsxReader::parseCurrencyValue($cells[16] ?? 0);

            if (strpos($col10, 'OMSET') !== false && $aaVal > 0) {
                $out['omzet_per_bulan'] = $aaVal;
            } elseif (strpos($col10, 'HPP') !== false && $aaVal > 0) {
                $out['hpp'] = $aaVal;
            } elseif (strpos($col10, 'BIAYA TENAGA KERJA') !== false && $aaVal > 0) {
                $out['biaya_tenaga_kerja'] = $aaVal;
            } elseif (strpos($col10, 'BIAYA OPERASIONAL') !== false && $aaVal > 0) {
                $out['biaya_operasional'] = $aaVal;
            } elseif (strpos($col10, 'BIAYA SEWA') !== false && $aaVal > 0) {
                $out['biaya_sewa'] = $aaVal;
            } elseif (strpos($col10, 'BIAYA LAIN') !== false && $aaVal > 0) {
                $out['biaya_lainnya'] = $aaVal;
            } elseif (strpos($col10, 'KEUNTUNGAN / BULAN') !== false && $aaVal > 0) {
                $out['keuntungan_usaha_bulanan'] = $aaVal;
            } elseif ((strpos($col10, 'KEUNTUNGAN BERSIH') !== false || strpos($col9, 'KEUNTUNGAN BERSIH') !== false) && $aaVal > 0) {
                $out['keuntungan_bersih'] = $aaVal;
            } elseif ((strpos($col9, 'PENDAPATAN BERSIH') !== false || strpos($col10, 'PENDAPATAN BERSIH') !== false) && $phase === 'sebelum' && $aaVal > 0) {
                $out['pendapatan_bersih'] = $aaVal;
            } elseif (strpos($col9, 'REPAYMENT CAPACITY') !== false && $aaVal > 0) {
                $out['repayment_capacity'] = $aaVal;
            } elseif ($phase === 'sebelum') {
                if (strpos($col10, 'RUMAH TANGGA') !== false) $out['pengeluaran_rumah_tangga'] = $pVal;
                elseif (strpos($col10, 'LISTRIK') !== false) $out['pengeluaran_listrik_air'] = $pVal;
                elseif (strpos($col10, 'ANGSURAN BANK WONOSOBO') !== false) $out['pengeluaran_angsuran_bawon'] = $pVal;
                elseif (strpos($col10, 'ANGSURAN') !== false) $out['pengeluaran_angsuran_bank'] += $pVal;
                elseif (strpos($col10, 'SOSIAL') !== false) $out['pengeluaran_sosial_lain'] = $pVal;
                elseif ($col10 === 'TOTAL') $out['total_pengeluaran'] = $pVal;
            }
        }

        if (!empty($catatanLines)) {
            $out['catatan_text'] = implode("\n", $catatanLines);
        }

        return $out;
    }

    private function extractTanahBangunan(array $raw, string $defaultNama, string $defaultAlamat): array
    {
        if (empty($raw)) {
            return [];
        }
        $blocks = [
            ['lbl1' => 2, 'val1' => 4, 'lbl2' => 6, 'val2' => 8],   // Kiri: B..H
            ['lbl1' => 11, 'val1' => 13, 'lbl2' => 15, 'val2' => 17] // Kanan: K..Q
        ];
        $items = [];

        foreach ($blocks as $b) {
            $d = [
                'alamat_agunan' => '', 'kelurahan' => '', 'kecamatan' => '', 'kabupaten' => '',
                'jenis_surat_raw' => '', 'atas_nama' => '', 'kategori_raw' => '',
                'luas_tanah_sppt' => 0.0, 'harga_tanah_sppt' => 0.0, 'nilai_wajar_sppt' => 0.0,
                'nilai_taksasi_sppt' => 0.0, 'nilai_likuidasi_sppt' => 0.0,
                'luas_tanah_pasar' => 0.0, 'harga_tanah_pasar' => 0.0,
                'luas_bangunan_1' => 0.0, 'luas_bangunan_2' => 0.0, 'harga_bangunan_m2' => 0.0,
                'nilai_pasar' => 0.0, 'nilai_taksasi' => 0.0, 'nilai_likuidasi' => 0.0,
                'persen_taksasi' => 70.0,
            ];

            foreach ($raw as $rNum => $cells) {
                $l1 = strtolower(trim((string) ($cells[$b['lbl1']] ?? '')));
                $v1 = trim((string) ($cells[$b['val1']] ?? ''));
                $l2 = strtolower(trim((string) ($cells[$b['lbl2']] ?? '')));
                $v2 = trim((string) ($cells[$b['val2']] ?? ''));

                if ($l1 === 'alamat agunan' && $v1 !== '') $d['alamat_agunan'] = $v1;
                elseif ($l1 === 'kelurahan' && $v1 !== '') $d['kelurahan'] = $v1;
                elseif ($l1 === 'kecamatan' && $v1 !== '') $d['kecamatan'] = $v1;
                elseif ($l1 === 'kabupaten' && $v1 !== '') $d['kabupaten'] = $v1;
                elseif (strpos($l1, 'jenis surat') !== false && $v1 !== '') $d['jenis_surat_raw'] = $v1;
                elseif ($l1 === 'atas nama' && $v1 !== '') $d['atas_nama'] = $v1;
                elseif (strpos($l1, 'luas tanah') !== false) $d['luas_tanah_sppt'] = SimpleXlsxReader::parseCurrencyValue($v1);
                elseif (strpos($l1, 'harga tanah') !== false) $d['harga_tanah_sppt'] = SimpleXlsxReader::parseCurrencyValue($v1);
                elseif (strpos($l1, 'luas bangunan') !== false) $d['luas_bangunan_1'] = $d['luas_bangunan_1'] ?: SimpleXlsxReader::parseCurrencyValue($v1);
                elseif ($l1 === 'total nilai wajar') $d['nilai_wajar_sppt'] = SimpleXlsxReader::parseCurrencyValue($v1);
                elseif (strpos($l1, 'nilai taksasi') !== false) $d['nilai_taksasi_sppt'] = SimpleXlsxReader::parseCurrencyValue($v1);
                elseif (strpos($l1, 'nilai likuidasi') !== false) $d['nilai_likuidasi_sppt'] = SimpleXlsxReader::parseCurrencyValue($v1);

                if (strpos($l2, 'penggunaan saat ini') !== false && $v2 !== '') $d['kategori_raw'] = $v2;
                elseif (strpos($l2, 'luas tanah') !== false) $d['luas_tanah_pasar'] = SimpleXlsxReader::parseCurrencyValue($v2);
                elseif (strpos($l2, 'harga tanah') !== false) $d['harga_tanah_pasar'] = SimpleXlsxReader::parseCurrencyValue($v2);
                elseif (strpos($l2, 'luas bangunan 1') !== false) $d['luas_bangunan_1'] = SimpleXlsxReader::parseCurrencyValue($v2);
                elseif (strpos($l2, 'luas bangunan 2') !== false) $d['luas_bangunan_2'] = SimpleXlsxReader::parseCurrencyValue($v2);
                elseif (strpos($l2, 'harga bangunan') !== false) $d['harga_bangunan_m2'] = SimpleXlsxReader::parseCurrencyValue($v2);
                elseif ($l2 === 'total nilai wajar') $d['nilai_pasar'] = SimpleXlsxReader::parseCurrencyValue($v2);
                elseif (strpos($l2, 'nilai taksasi') !== false) {
                    $d['nilai_taksasi'] = SimpleXlsxReader::parseCurrencyValue($v2);
                    if (preg_match('/(\d+)\s*%/', $l2, $pm)) {
                        $d['persen_taksasi'] = (float) $pm[1];
                    }
                } elseif (strpos($l2, 'nilai likuidasi') !== false) {
                    $d['nilai_likuidasi'] = SimpleXlsxReader::parseCurrencyValue($v2);
                }
            }

            // Skip blok kosong/template
            $hasNomor = ($d['jenis_surat_raw'] !== '' && strtoupper($d['jenis_surat_raw']) !== 'SHM/NO.');
            if ($d['nilai_taksasi'] <= 0 && $d['nilai_pasar'] <= 0 && !$hasNomor) {
                continue;
            }

            $jenisSurat = 'SHM';
            $rawSuratUpper = strtoupper($d['jenis_surat_raw']);
            if (strpos($rawSuratUpper, 'SHGB') !== false || strpos($rawSuratUpper, 'HGB') !== false) $jenisSurat = 'SHGB';
            elseif (strpos($rawSuratUpper, 'AJB') !== false) $jenisSurat = 'AJB';
            elseif (strpos($rawSuratUpper, 'LETTER') !== false || strpos($rawSuratUpper, 'PETOK') !== false) $jenisSurat = 'Letter C';
            elseif (strpos($rawSuratUpper, 'COVERNOTE') !== false) $jenisSurat = 'Covernote';

            $katAgunan = 'rumah_tinggal';
            $katU = strtoupper($d['kategori_raw']);
            if (strpos($katU, 'SAWAH') !== false || strpos($katU, 'TEGAL') !== false || strpos($katU, 'KEBUN') !== false) {
                $katAgunan = 'sawah_tegal';
            } elseif (strpos($katU, 'RUKO') !== false || strpos($katU, 'TOKO') !== false) {
                $katAgunan = 'ruko';
            } elseif (strpos($katU, 'KOSONG') !== false || strpos($katU, 'PEKARANGAN') !== false && $d['luas_bangunan_1'] <= 0) {
                $katAgunan = 'tanah_kosong';
            }

            $alamatObj = $d['alamat_agunan'];
            if ($alamatObj === '') {
                $parts = array_filter([$d['kelurahan'], $d['kecamatan'], $d['kabupaten']]);
                $alamatObj = !empty($parts) ? implode(' ', $parts) : $defaultAlamat;
            }

            $luasTanah = $d['luas_tanah_pasar'] ?: $d['luas_tanah_sppt'];
            $nilaiPasar = $d['nilai_pasar'] ?: $d['nilai_wajar_sppt'] ?: $d['nilai_taksasi'];
            $nilaiTaksasi = $d['nilai_taksasi'] ?: $d['nilai_taksasi_sppt'];
            $nilaiLik = $d['nilai_likuidasi'] ?: ($nilaiPasar * 0.55);

            $items[] = [
                'jenis_agunan' => 'tanah_bangunan',
                'nama_pemilik' => $d['atas_nama'] ?: $defaultNama,
                'hubungan_debitur' => 'SENDIRI',
                'alamat_agunan' => $alamatObj,
                'nomor_dokumen' => $d['jenis_surat_raw'] ?: $jenisSurat,
                'jenis_surat' => $jenisSurat,
                'kategori_agunan' => $katAgunan,
                'luas_tanah' => $luasTanah,
                'luas_tanah_sppt' => $d['luas_tanah_sppt'],
                'harga_tanah_sppt' => $d['harga_tanah_sppt'],
                'nilai_wajar_sppt' => $d['nilai_wajar_sppt'],
                'nilai_taksasi_sppt' => $d['nilai_taksasi_sppt'],
                'nilai_likuidasi_sppt' => $d['nilai_likuidasi_sppt'],
                'harga_tanah_m2' => $d['harga_tanah_pasar'],
                'harga_tanah_pasar' => $d['harga_tanah_pasar'],
                'luas_bangunan' => $d['luas_bangunan_1'],
                'luas_bangunan_2' => $d['luas_bangunan_2'],
                'harga_bangunan_m2' => $d['harga_bangunan_m2'],
                'nilai_pasar' => $nilaiPasar,
                'persen_taksasi' => $d['persen_taksasi'],
                'nilai_taksasi' => $nilaiTaksasi,
                'nilai_likuidasi' => $nilaiLik,
                'keterangan_agunan' => 'Agunan tanah & bangunan.'
            ];
        }

        return $items;
    }

    private function extractKendaraan(array $raw, string $defaultNama, string $defaultAlamat): array
    {
        return self::extractKendaraanFromSheet($raw, $defaultNama, $defaultAlamat);
    }

    /**
     * Ekstrak seluruh objek kendaraan dari sheet KENDARAAN (mendukung 2+ blok kolom horizontal
     * maupun pengulangan blok laporan secara vertikal untuk kendaraan ke-3, ke-4, dst.).
     */
    public static function extractKendaraanFromSheet(array $raw, string $defaultNama, string $defaultAlamat): array
    {
        if (empty($raw)) {
            return [];
        }

        // Deteksi dinamis kolom awal tiap blok berdasarkan header "LAPORAN HASIL PENILAIAN KENDARAAN" atau "Nama Pemilik BPKB"
        $detectedCols = [];
        foreach ($raw as $cells) {
            foreach ($cells as $cIdx => $cVal) {
                $txt = strtolower(trim((string) $cVal));
                if (strpos($txt, 'laporan hasil penilaian kendaraan') !== false || strpos($txt, 'nama pemilik bpkb') !== false) {
                    $detectedCols[(int) $cIdx] = true;
                }
            }
        }
        ksort($detectedCols);

        $blocks = [];
        if (!empty($detectedCols)) {
            foreach (array_keys($detectedCols) as $startCol) {
                $blocks[] = [
                    'lbl1' => $startCol,
                    'val1' => $startCol + 2,
                    'lbl2' => $startCol + 4,
                    'val2' => $startCol + 6,
                ];
            }
        } else {
            $blocks = [
                ['lbl1' => 2, 'val1' => 4, 'lbl2' => 6, 'val2' => 8],   // Kiri: B..H
                ['lbl1' => 11, 'val1' => 13, 'lbl2' => 15, 'val2' => 17] // Kanan: K..Q
            ];
        }

        $newBlank = static function (): array {
            return [
                'nama_pemilik_bpkb' => '', 'nama_pemilik_skrg' => '',
                'alamat_bpkb' => '', 'alamat_pemilik' => '',
                'dusun' => '', 'kelurahan' => '', 'kecamatan' => '', 'kabupaten' => '',
                'jenis' => '', 'merk_type' => '', 'tahun_warna' => '',
                'nopol' => '', 'atas_nama' => '', 'no_bpkb' => '',
                'no_rangka' => '', 'no_mesin' => '', 'stnk' => '',
                'nilai_pasar' => 0.0, 'nilai_taksasi' => 0.0,
            ];
        };

        $isCleanText = static function (string $val): bool {
            $t = trim($val);
            return $t !== '' && $t !== '0' && $t !== '-' && stripos($t, '#REF!') === false && stripos($t, '#VALUE!') === false;
        };

        $finalize = static function (array $d) use ($defaultNama, $defaultAlamat): ?array {
            if ($d['merk_type'] === '' && $d['nopol'] === '' && $d['no_bpkb'] === '' && $d['no_rangka'] === '' && $d['no_mesin'] === '') {
                return null;
            }

            $merk = $d['merk_type'];
            $tipe = '';
            if (strpos($d['merk_type'], '/') !== false) {
                $p = explode('/', $d['merk_type'], 2);
                $merk = trim($p[0]);
                $tipe = trim($p[1]);
            }

            $tahun = (int) date('Y') - 5;
            $warna = '';
            if ($d['tahun_warna'] !== '') {
                if (preg_match('/(\d{4})/', $d['tahun_warna'], $ym)) {
                    $tahun = (int) $ym[1];
                }
                if (strpos($d['tahun_warna'], '/') !== false) {
                    $wp = explode('/', $d['tahun_warna'], 2);
                    $warna = trim($wp[1]);
                }
            }

            $nilaiPasar = $d['nilai_pasar'] ?: ($d['nilai_taksasi'] > 0 ? round($d['nilai_taksasi'] / 0.7) : 0);
            $nilaiTaksasi = $d['nilai_taksasi'] ?: ($nilaiPasar * 0.70);
            $persen = ($nilaiPasar > 0 && $nilaiTaksasi > 0) ? round(($nilaiTaksasi / $nilaiPasar) * 100, 1) : 70.0;

            $alamatParts = array_filter([
                $d['alamat_bpkb'] ?: $d['alamat_pemilik'],
                $d['dusun'],
                $d['kelurahan'],
                $d['kecamatan'],
                $d['kabupaten'],
            ], static fn($x) => trim((string) $x) !== '');
            $alamatObj = !empty($alamatParts) ? implode(', ', array_unique($alamatParts)) : $defaultAlamat;

            return [
                'jenis_agunan' => 'kendaraan',
                'jenis_kendaraan' => $d['jenis'],
                'nama_pemilik' => $d['nama_pemilik_bpkb'] ?: ($d['atas_nama'] ?: ($d['nama_pemilik_skrg'] ?: $defaultNama)),
                'hubungan_debitur' => 'SENDIRI',
                'alamat_agunan' => $alamatObj,
                'nomor_dokumen' => $d['no_bpkb'] ?: ($d['nopol'] ?: 'BPKB'),
                'jenis_surat' => 'BPKB',
                'merk_kendaraan' => $merk ?: 'Kendaraan',
                'tipe_kendaraan' => $tipe,
                'tahun_pembuatan' => $tahun,
                'warna' => $warna,
                'no_polisi' => $d['nopol'],
                'no_bpkb' => $d['no_bpkb'],
                'no_rangka' => $d['no_rangka'],
                'no_mesin' => $d['no_mesin'],
                'masa_berlaku_stnk' => $d['stnk'],
                'nilai_pasar' => $nilaiPasar,
                'persen_taksasi' => $persen,
                'nilai_taksasi' => $nilaiTaksasi,
                'nilai_likuidasi' => $nilaiTaksasi * 0.70,
                'keterangan_agunan' => 'Agunan kendaraan bermotor.'
            ];
        };

        $items = [];
        ksort($raw);

        foreach ($blocks as $b) {
            $cur = $newBlank();
            $hasHeaderInCol = false;

            foreach ($raw as $rNum => $cells) {
                $l1 = strtolower(trim((string) ($cells[$b['lbl1']] ?? '')));
                $v1 = trim((string) ($cells[$b['val1']] ?? ''));
                $l2 = strtolower(trim((string) ($cells[$b['lbl2']] ?? '')));
                $v2 = trim((string) ($cells[$b['val2']] ?? ''));

                if (strpos($l1, 'laporan hasil penilaian kendaraan') !== false) {
                    $hasHeaderInCol = true;
                    $done = $finalize($cur);
                    if ($done !== null) {
                        $items[] = $done;
                    }
                    $cur = $newBlank();
                    continue;
                }

                // Fallback jika blok ke-2+ disusun vertikal tanpa mengulang judul "LAPORAN HASIL PENILAIAN KENDARAAN"
                if (!$hasHeaderInCol && strpos($l1, 'nama pemilik bpkb') !== false && ($cur['merk_type'] !== '' || $cur['nopol'] !== '' || $cur['no_bpkb'] !== '')) {
                    $done = $finalize($cur);
                    if ($done !== null) {
                        $items[] = $done;
                    }
                    $cur = $newBlank();
                }

                if (strpos($l1, 'nama pemilik bpkb') !== false && $isCleanText($v1)) $cur['nama_pemilik_bpkb'] = $v1;
                elseif (strpos($l1, 'alamat bpkb') !== false && $isCleanText($v1)) $cur['alamat_bpkb'] = $v1;
                elseif ($l1 === 'dusun' && $isCleanText($v1)) $cur['dusun'] = $v1;
                elseif ($l1 === 'kelurahan' && $isCleanText($v1)) $cur['kelurahan'] = $v1;
                elseif ($l1 === 'kecamatan' && $isCleanText($v1)) $cur['kecamatan'] = $v1;
                elseif ($l1 === 'kabupaten' && $isCleanText($v1)) $cur['kabupaten'] = $v1;
                elseif ($l1 === 'jenis' && $isCleanText($v1)) $cur['jenis'] = $v1;
                elseif ((strpos($l1, 'merk/type') !== false || $l1 === 'merk' || $l1 === 'merk/tipe') && $isCleanText($v1)) $cur['merk_type'] = $v1;
                elseif ((strpos($l1, 'tahun/warna') !== false || $l1 === 'tahun') && $isCleanText($v1)) $cur['tahun_warna'] = $v1;
                elseif ((strpos($l1, 'no polisi') !== false || $l1 === 'nopol') && $isCleanText($v1)) $cur['nopol'] = $v1;
                elseif ($l1 === 'atas nama' && $isCleanText($v1)) $cur['atas_nama'] = $v1;
                elseif ((strpos($l1, 'nilai harga wajar') !== false || strpos($l1, 'nilai pasar') !== false || strpos($l1, 'harga pasar') !== false)) $cur['nilai_pasar'] = SimpleXlsxReader::parseCurrencyValue($v1);
                elseif ((strpos($l1, 'nilai taksasi bank') !== false || strpos($l1, 'nilai taksasi') !== false)) $cur['nilai_taksasi'] = SimpleXlsxReader::parseCurrencyValue($v1);

                if (strpos($l2, 'nama pemilik saat ini') !== false && $isCleanText($v2)) $cur['nama_pemilik_skrg'] = $v2;
                elseif (strpos($l2, 'alamat pemilik') !== false && $isCleanText($v2)) $cur['alamat_pemilik'] = $v2;
                elseif (strpos($l2, 'no bpkb') !== false && $isCleanText($v2)) $cur['no_bpkb'] = $v2;
                elseif (strpos($l2, 'no rangka') !== false && $isCleanText($v2)) $cur['no_rangka'] = $v2;
                elseif (strpos($l2, 'no mesin') !== false && $isCleanText($v2)) $cur['no_mesin'] = $v2;
                elseif (strpos($l2, 'masa berlaku stnk') !== false && $isCleanText($v2)) $cur['stnk'] = SimpleXlsxReader::parseDateValue($v2) ?: '';
            }

            $done = $finalize($cur);
            if ($done !== null) {
                $items[] = $done;
            }
        }

        return $items;
    }

    private function extractDeposito(array $raw, string $defaultNama, string $defaultAlamat): array
    {
        if (empty($raw)) {
            return [];
        }
        // Sheet DEPOSITO (2) punya 2 kolom blok (kiri B..H, kanan L..R) dan bisa berulang vertikal
        $blocks = [
            ['lbl1' => 2, 'val1' => 4, 'lbl2' => 6, 'val2' => 8],
            ['lbl1' => 12, 'val1' => 14, 'lbl2' => 16, 'val2' => 18]
        ];
        $items = [];

        foreach ($blocks as $b) {
            $cur = null;
            foreach ($raw as $rNum => $cells) {
                $l1 = strtolower(trim((string) ($cells[$b['lbl1']] ?? '')));
                $v1 = trim((string) ($cells[$b['val1']] ?? ''));
                $l2 = strtolower(trim((string) ($cells[$b['lbl2']] ?? '')));
                $v2 = trim((string) ($cells[$b['val2']] ?? ''));

                if (strpos($l1, 'laporan hasil penilaian deposito') !== false) {
                    if ($cur !== null && ($cur['nomor_dokumen'] !== '' && $cur['nilai_pasar'] > 0)) {
                        $items[] = $cur;
                    }
                    $cur = [
                        'jenis_agunan' => 'cashcolateral',
                        'nama_pemilik' => $defaultNama,
                        'hubungan_debitur' => 'PEMILIK',
                        'alamat_agunan' => $defaultAlamat,
                        'nomor_dokumen' => '',
                        'no_rekening_bilyet' => '',
                        'jenis_surat' => 'Bilyet Deposito',
                        'bank_penerbit' => 'PT. BPR BANK WONOSOBO',
                        'nilai_pasar' => 0.0,
                        'persen_taksasi' => 95.0,
                        'nilai_taksasi' => 0.0,
                        'nilai_likuidasi' => 0.0,
                        'keterangan_agunan' => 'Deposito Bank Wonosobo'
                    ];
                    continue;
                }
                if ($cur === null) {
                    continue;
                }

                if (strpos($l1, 'nama pemilik agunan') !== false && $v1 !== '') $cur['nama_pemilik'] = $v1;
                elseif (strpos($l1, 'alamat pemilik') !== false && $v1 !== '') $cur['alamat_agunan'] = $v1;
                elseif (strpos($l1, 'hubungan dengan debitur') !== false && $v1 !== '') $cur['hubungan_debitur'] = $v1;
                elseif (strpos($l1, 'bank penerbit') !== false && $v1 !== '') $cur['bank_penerbit'] = $v1;
                elseif (strpos($l1, 'nilai nom') !== false) $cur['nilai_pasar'] = SimpleXlsxReader::parseCurrencyValue($v1);

                if ((strpos($l2, 'nomor deposito') !== false || strpos($l2, 'nomor bilyet') !== false) && $v2 !== '') {
                    $cur['nomor_dokumen'] = $v2;
                    $cur['no_rekening_bilyet'] = $v2;
                } elseif (strpos($l2, 'nilai likuidasi') !== false) {
                    $cur['nilai_taksasi'] = SimpleXlsxReader::parseCurrencyValue($v2);
                    $cur['nilai_likuidasi'] = $cur['nilai_taksasi'];
                }
            }
            if ($cur !== null && ($cur['nomor_dokumen'] !== '' && $cur['nilai_pasar'] > 0)) {
                if ($cur['nilai_taksasi'] <= 0) {
                    $cur['nilai_taksasi'] = $cur['nilai_pasar'] * 0.95;
                    $cur['nilai_likuidasi'] = $cur['nilai_taksasi'];
                }
                $items[] = $cur;
            }
        }

        return $items;
    }

    private function extract6CAndScore(array $raw6C, array $rawScore): array
    {
        $res = [
            'character' => 4, 'capacity' => 4, 'capital' => 4,
            'collateral' => 4, 'condition' => 4, 'constraint' => 5,
            'total_score' => 0.0, 'rekomendasi' => 'LAYAK', 'catatan' => '',
            'tanggal' => '', 'plafon' => 0.0, 'jangka_waktu' => 0, 'suku_bunga' => 0.0,
            'angsuran_6c' => 0.0,
        ];

        // Ambil angka skor dari sheet SCORE terlebih dahulu (lebih terstruktur)
        if (!empty($rawScore)) {
            foreach ($rawScore as $rNum => $cells) {
                $c1 = strtoupper(trim((string) ($cells[1] ?? '')));
                $eVal = SimpleXlsxReader::parseCurrencyValue($cells[5] ?? 0);
                if ($c1 === 'TANGGAL' && !empty($cells[4])) {
                    $res['tanggal'] = SimpleXlsxReader::parseDateValue($cells[4]) ?: '';
                } elseif ($c1 === 'CHARACTER' && $eVal >= 1 && $eVal <= 5) {
                    $res['character'] = (int) round($eVal);
                } elseif ($c1 === 'CAPACITY' && $eVal >= 1 && $eVal <= 5) {
                    $res['capacity'] = (int) round($eVal);
                } elseif ($c1 === 'CAPITAL' && $eVal >= 1 && $eVal <= 5) {
                    $res['capital'] = (int) round($eVal);
                } elseif (strpos($c1, 'CONDITION') !== false && $eVal >= 1 && $eVal <= 5) {
                    $res['condition'] = (int) round($eVal);
                } elseif ((strpos($c1, 'COLLATERAL') !== false || strpos($c1, 'COLATERAL') !== false) && $eVal >= 1 && $eVal <= 5) {
                    $res['collateral'] = (int) round($eVal);
                } elseif ($c1 === 'JUMLAH' && !empty($cells[9])) {
                    $res['total_score'] = round(SimpleXlsxReader::parseCurrencyValue($cells[9]), 2);
                } elseif ($c1 === 'SCORE' && !empty($cells[8])) {
                    $res['total_score'] = round(SimpleXlsxReader::parseCurrencyValue($cells[8]), 2);
                } elseif (strpos($c1, 'PINJAMAN SEBESAR') !== false && !empty($cells[8])) {
                    $res['plafon'] = SimpleXlsxReader::parseCurrencyValue($cells[8]);
                } elseif ($c1 === 'JANGKA WAKTU' && !empty($cells[8])) {
                    $res['jangka_waktu'] = (int) preg_replace('/[^\d]/', '', (string) $cells[8]);
                } elseif ($c1 === 'BUNGA' && !empty($cells[8])) {
                    $b = SimpleXlsxReader::parseCurrencyValue($cells[8]);
                    if ($b > 0 && $b <= 1) $b *= 100;
                    $res['suku_bunga'] = $b;
                }
                if (strtoupper(trim((string) ($cells[11] ?? ''))) === 'CATATAN' && isset($rawScore[$rNum + 1][11])) {
                    $res['catatan'] = trim((string) $rawScore[$rNum + 1][11]);
                }
            }
        }

        // Pelengkap dari sheet 6 C (termasuk angsuran & fallback skor)
        if (!empty($raw6C)) {
            $prevLabel = '';
            foreach ($raw6C as $rNum => $cells) {
                $col2 = strtoupper(trim((string) ($cells[2] ?? '')));
                if ($prevLabel === 'CAPACITY' && is_numeric($col2)) $res['capacity'] = $res['capacity'] ?: (int) $col2;
                elseif ($prevLabel === 'CAPITAL' && is_numeric($col2)) $res['capital'] = $res['capital'] ?: (int) $col2;
                elseif ($prevLabel === 'COLATERAL' && is_numeric($col2)) $res['collateral'] = $res['collateral'] ?: (int) $col2;
                elseif ($prevLabel === 'CHARACTER' && is_numeric($col2)) $res['character'] = $res['character'] ?: (int) $col2;
                elseif (strpos($prevLabel, 'CONDITION') !== false && is_numeric($col2)) $res['condition'] = $res['condition'] ?: (int) $col2;
                $prevLabel = $col2;

                if (isset($cells[10]) && $rNum === 10) {
                    $ang = SimpleXlsxReader::parseCurrencyValue($cells[10]);
                    if ($ang > 0) {
                        $res['angsuran_6c'] = $ang;
                    }
                }
            }
        }

        if ($res['total_score'] > 0) {
            if ($res['total_score'] >= 4.0) {
                $res['rekomendasi'] = 'LAYAK';
            } elseif ($res['total_score'] >= 3.0) {
                $res['rekomendasi'] = 'LAYAK DENGAN SYARAT';
            } else {
                $res['rekomendasi'] = 'TIDAK LAYAK';
            }
        }

        return $res;
    }

    private function extractCddSheet(array $rawTdk, array $rawSdr, array $masterInfo): array
    {
        $raw = !empty($rawTdk) ? $rawTdk : $rawSdr;
        $out = [
            'jenis_cdd' => !empty($rawTdk) ? 'TIDAK SEDERHANA' : 'SEDERHANA',
            'kewarganegaraan' => 'WNI',
            'pendidikan_terakhir' => '',
            'tujuan_transaksi' => 'KREDIT',
            'sumber_dana' => 'USAHA PRIBADI',
            'nama_ahli_waris' => '',
            'hubungan_ahli_waris' => 'Suami/Istri',
            'alamat_ahli_waris' => '',
            'no_hp_ahli_waris' => '',
            'rekening_bank_wonosobo' => '',
            'rekening_bank_lain' => '',
            'catatan_cdd' => '',
            'nik' => '',
            'jenis_kelamin' => null,
        ];
        if (empty($raw)) {
            return $out;
        }

        $inAhliWaris = false;
        $rekenings = [];
        foreach ($raw as $rNum => $cells) {
            $lbl = strtolower(trim((string) ($cells[1] ?? '')));
            $val = trim((string) ($cells[5] ?? ($cells[4] ?? '')));
            if ($lbl === 'ahli waris') {
                $inAhliWaris = true;
                continue;
            }
            if (strpos($lbl, 'data pekerjaan') !== false || strpos($lbl, 'data referensi') !== false) {
                $inAhliWaris = false;
            }

            if ($inAhliWaris) {
                if ($lbl === 'nama' && $val !== '') $out['nama_ahli_waris'] = $val;
                elseif ($lbl === 'alamat' && $val !== '') $out['alamat_ahli_waris'] = $val;
                elseif (strpos($lbl, 'no telp') !== false && $val !== '') $out['no_hp_ahli_waris'] = $val;
            } else {
                if (strpos($lbl, 'nomor identitas') !== false && $val !== '') {
                    $out['nik'] = preg_replace('/[^\d]/', '', $val);
                }
            }

            // Tabel rekening di BPR (biasanya nomor 1, 2 di col 1, jenis di col 2, norek di col 4)
            if (is_numeric(trim((string) ($cells[1] ?? ''))) && !empty($cells[4]) && preg_match('/\d{2}\.\d{2}\.\d{2}/', (string) $cells[4])) {
                $rekenings[] = trim((string) $cells[4]);
            }
        }
        if (!empty($rekenings)) {
            $out['rekening_bank_wonosobo'] = implode(', ', $rekenings);
        }

        return $out;
    }

    private function normalizePhone(?string $hp): string
    {
        $hp = trim((string) $hp);
        if ($hp === '' || $hp === '-') {
            return '';
        }
        // Excel numeric sering memangkas nol di depan: 81227990141 -> 081227990141
        if (preg_match('/^8\d{8,12}$/', $hp)) {
            return '0' . $hp;
        }
        return $hp;
    }

    private function detectSistemAngsuran(string $jenisPinjaman, string $tujuan): string
    {
        $txt = strtoupper($jenisPinjaman . ' ' . $tujuan);
        if (strpos($txt, 'TEMPO MENURUN') !== false) return 'TEMPO MENURUN';
        if (strpos($txt, 'TEMPO') !== false) return 'TEMPO';
        if (strpos($txt, 'FLAT') !== false) return 'FLAT';
        return 'ANUITAS';
    }

    /**
     * Deteksi skema angsuran dari workbook: prioritas CATATAN KOMITE, lalu RINGKASAN,
     * lalu sheet komite yang tampil (bukan hidden), baru fallback jenis pinjaman.
     *
     * @return array{sistem:string,angsuran:float,sumber:string}
     */
    public function detectSistemFromWorkbook(string $jenisPinjaman = '', string $tujuan = ''): array
    {
        $empty = ['sistem' => '', 'angsuran' => 0.0, 'sumber' => ''];
        if (!$this->reader) {
            $empty['sistem'] = $this->detectSistemAngsuran($jenisPinjaman, $tujuan);
            $empty['sumber'] = 'JENIS PINJAMAN';
            return $empty;
        }

        $trySheets = [
            ['needles' => ['CATATAN KOMITE'], 'sumber' => 'CATATAN KOMITE'],
            ['needles' => ['RINGKASAN'], 'sumber' => 'RINGKASAN'],
        ];
        foreach ($trySheets as $try) {
            $name = $this->findSheetNameContaining($try['needles']);
            if ($name === null) {
                continue;
            }
            $raw = $this->reader->readSheetRaw($name);
            $sistem = $this->normalizeKnownSistemAngsuran($this->extractLabeledValue($raw, ['SISTEM ANGSURAN']));
            if ($sistem === '') {
                continue;
            }
            return [
                'sistem' => $sistem,
                'angsuran' => $this->extractAngsuranKomiteValue($raw, $sistem),
                'sumber' => $try['sumber'],
            ];
        }

        foreach ($this->reader->getSheetNames() as $name) {
            if ($this->reader->isSheetHidden($name)) {
                continue;
            }
            $u = strtoupper(trim($name));
            if (strpos($u, 'CATATAN') !== false || strpos($u, 'RINGKASAN') !== false) {
                continue;
            }
            $hint = '';
            if (strpos($u, 'TEMPO MENURUN') !== false) {
                $hint = 'TEMPO MENURUN';
            } elseif (strpos($u, 'KOMITE TEMPO') !== false || $u === 'TEMPO') {
                $hint = 'TEMPO';
            } elseif (strpos($u, 'KOMITE FLAT') !== false || $u === 'FLAT') {
                $hint = 'FLAT';
            } elseif (strpos($u, 'KOMITE ANUITAS') !== false || strpos($u, 'ANUITAS') !== false) {
                $hint = 'ANUITAS';
            }
            if ($hint === '') {
                continue;
            }
            $raw = $this->reader->readSheetRaw($name);
            $fromLabel = $this->normalizeKnownSistemAngsuran($this->extractLabeledValue($raw, ['SISTEM ANGSURAN']));
            $sistem = $fromLabel !== '' ? $fromLabel : $hint;
            $angsuran = $this->extractAngsuranKomiteValue($raw, $sistem);
            return [
                'sistem' => $sistem,
                'angsuran' => $angsuran,
                'sumber' => 'SHEET ' . $name,
            ];
        }

        return [
            'sistem' => $this->detectSistemAngsuran($jenisPinjaman, $tujuan),
            'angsuran' => 0.0,
            'sumber' => 'JENIS PINJAMAN',
        ];
    }

    /**
     * Baca skema CATATAN KOMITE dari file MASTER Excel (untuk sinkron cetak/form).
     *
     * @return array{sistem:string,angsuran:float,sumber:string}
     */
    public static function detectKomiteSistemFromFile(string $filePath): array
    {
        if ($filePath === '' || !is_file($filePath)) {
            return ['sistem' => '', 'angsuran' => 0.0, 'sumber' => ''];
        }
        try {
            $imp = new self($filePath);
            return $imp->detectSistemFromWorkbook();
        } catch (Throwable $e) {
            return ['sistem' => '', 'angsuran' => 0.0, 'sumber' => ''];
        }
    }

    /**
     * Baca ringkasan Repayment Capacity (dari sheet ANALISIS/RINGKASAN/NERACA)
     * dan skema/angsuran (dari sheet CATATAN KOMITE / KOMITE ...) pada file MASTER Excel UMUM.
     *
     * @return array{sistem:string,angsuran:float,sumber:string,repayment_capacity:float,pendapatan_bersih:float,keuntungan_bersih_usaha:float,pendapatan_lain:float,total_pengeluaran:float}
     */
    public static function extractRingkasanAndKomiteFromFile(string $filePath): array
    {
        $empty = [
            'sistem' => '',
            'angsuran' => 0.0,
            'sumber' => '',
            'repayment_capacity' => 0.0,
            'pendapatan_bersih' => 0.0,
            'keuntungan_bersih_usaha' => 0.0,
            'pendapatan_lain' => 0.0,
            'total_pengeluaran' => 0.0,
            'profil_risiko' => '',
        ];
        if ($filePath === '' || !is_file($filePath)) {
            return $empty;
        }
        try {
            $imp = new self($filePath);
            $komite = $imp->detectSistemFromWorkbook();
            $rawMaster = $imp->reader->hasSheet('MASTER NASABAH') ? $imp->reader->readSheetRaw('MASTER NASABAH') : [];
            $masterInfo = !empty($rawMaster) ? $imp->extractMasterNasabah($rawMaster) : [];
            $rawAnalisis = $imp->reader->hasSheet('ANALISIS') ? $imp->reader->readSheetRaw('ANALISIS') : [];
            $ringkasanName = $imp->findSheetNameContaining(['RINGKASAN']);
            $rawRingkasan = ($ringkasanName !== null && $ringkasanName !== 'ANALISIS')
                ? $imp->reader->readSheetRaw($ringkasanName)
                : [];
            $rawNeraca = $imp->reader->hasSheet('NERACA') ? $imp->reader->readSheetRaw('NERACA') : [];

            $analisis = $imp->extractAnalisisSheet($rawAnalisis);
            $ringkasan = !empty($rawRingkasan) ? $imp->extractAnalisisSheet($rawRingkasan) : [];
            $neraca = $imp->extractNeracaSheet($rawNeraca);

            $rc = 0.0;
            foreach ([$ringkasan['repayment_capacity'] ?? 0, $analisis['repayment_capacity'] ?? 0, $neraca['repayment_capacity'] ?? 0] as $candRc) {
                if ((float) $candRc > 0) {
                    $rc = (float) $candRc;
                    break;
                }
            }
            $pb = 0.0;
            foreach ([$ringkasan['pendapatan_bersih'] ?? 0, $analisis['pendapatan_bersih'] ?? 0, $neraca['pendapatan_bersih'] ?? 0] as $candPb) {
                if ((float) $candPb > 0) {
                    $pb = (float) $candPb;
                    break;
                }
            }
            $labaUsaha = 0.0;
            foreach ([$ringkasan['pendapatan_bersih_usaha'] ?? 0, $analisis['pendapatan_bersih_usaha'] ?? 0, $neraca['keuntungan_usaha_bulanan'] ?? 0] as $candLu) {
                if ((float) $candLu > 0) {
                    $labaUsaha = (float) $candLu;
                    break;
                }
            }
            $pendLain = (float) (($analisis['pendapatan_lain'] ?? 0) + ($analisis['pendapatan_pasangan'] ?? 0));
            $totPeng = (float) (($neraca['total_pengeluaran'] ?? 0) > 0 ? $neraca['total_pengeluaran'] : ($analisis['total_pengeluaran'] ?? 0));

            return [
                'sistem' => (string) ($komite['sistem'] ?? ''),
                'angsuran' => (float) ($komite['angsuran'] ?? 0.0),
                'sumber' => (string) ($komite['sumber'] ?? ''),
                'repayment_capacity' => $rc,
                'pendapatan_bersih' => $pb,
                'keuntungan_bersih_usaha' => $labaUsaha,
                'pendapatan_lain' => $pendLain,
                'total_pengeluaran' => $totPeng,
                'profil_risiko' => strtoupper(trim((string) ($masterInfo['profil_risiko'] ?? ''))),
            ];
        } catch (Throwable $e) {
            return $empty;
        }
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

    private function extractLabeledValue(array $raw, array $labelNeedles): string
    {
        foreach ($raw as $cells) {
            if (!is_array($cells)) {
                continue;
            }
            $cols = array_keys($cells);
            sort($cols, SORT_NUMERIC);
            foreach ($cols as $c) {
                $lbl = strtoupper(trim((string) ($cells[$c] ?? '')));
                if ($lbl === '') {
                    continue;
                }
                $matched = false;
                foreach ($labelNeedles as $needle) {
                    $n = strtoupper((string) $needle);
                    if ($lbl === $n || strpos($lbl, $n) !== false) {
                        $matched = true;
                        break;
                    }
                }
                if (!$matched) {
                    continue;
                }
                foreach ($cols as $c2) {
                    if ($c2 <= $c) {
                        continue;
                    }
                    $v = trim((string) ($cells[$c2] ?? ''));
                    if ($v === '' || $v === ':' || $v === '-') {
                        continue;
                    }
                    return $v;
                }
            }
        }
        return '';
    }

    private function extractAngsuranKomiteValue(array $raw, string $sistem = ''): float
    {
        $isTempo = in_array(strtoupper(trim($sistem)), ['TEMPO', 'TEMPO MENURUN'], true);
        $labelGroups = $isTempo
            ? [
                ['ANGSURAN', 'ANGSURAN PERBULAN', 'ANGSURAN PER BULAN', 'ANGSURAN BULANAN', 'ANGSURAN/BULAN', 'ANGSURAN / BULAN'],
                ['ANGSURAN BUNGA 1', 'ANGSURAN BUNGA / BULAN', 'ANGSURAN BUNGA/BULAN', 'ANGSURAN BUNGA'],
            ]
            : [
                ['ANGSURAN', 'ANGSURAN PERBULAN', 'ANGSURAN PER BULAN', 'ANGSURAN BULANAN', 'JML ANGSURAN', 'JUMLAH ANGSURAN'],
            ];

        foreach ($labelGroups as $allowedLabels) {
            foreach ($raw as $cells) {
                if (!is_array($cells)) {
                    continue;
                }
                $cols = array_keys($cells);
                sort($cols, SORT_NUMERIC);
                foreach ($cols as $c) {
                    $lbl = strtoupper(preg_replace('/\s+/', ' ', trim((string) ($cells[$c] ?? ''))));
                    if (!in_array($lbl, $allowedLabels, true)) {
                        continue;
                    }
                    foreach ($cols as $c2) {
                        if ($c2 <= $c) {
                            continue;
                        }
                        $v = trim((string) ($cells[$c2] ?? ''));
                        if ($v === '' || $v === ':' || $v === '-') {
                            continue;
                        }
                        $num = SimpleXlsxReader::parseCurrencyValue($v);
                        if ($num > 0) {
                            return $num;
                        }
                    }
                }
            }
        }
        return 0.0;
    }

    private function normalizeKnownSistemAngsuran(string $raw): string
    {
        $s = strtoupper(trim($raw));
        if ($s === '' || $s === '0' || $s === '-' || $s === 'FALSE') {
            return '';
        }
        if (strpos($s, 'TEMPO MENURUN') !== false) {
            return 'TEMPO MENURUN';
        }
        if (strpos($s, 'TEMPO') !== false) {
            return 'TEMPO';
        }
        if (strpos($s, 'FLAT') !== false) {
            return 'FLAT';
        }
        if (strpos($s, 'ANUITAS') !== false || strpos($s, 'EFEKTIF') !== false) {
            return 'ANUITAS';
        }
        return '';
    }

    private function mapJenisKreditForm(string $rawJenis, string $rawPenggunaan = '', string $rawTujuan = ''): string
    {
        $u = strtoupper(trim($rawJenis));
        if (in_array($u, ['KMK', 'KI', 'KK'], true)) {
            return $u;
        }
        $combined = strtoupper($rawJenis . ' ' . $rawPenggunaan . ' ' . $rawTujuan);
        if (strpos($combined, 'KONSUM') !== false) {
            return 'KK';
        }
        if (strpos($combined, 'INVESTASI') !== false) {
            return 'KI';
        }
        return 'KMK';
    }

    /**
     * Sinkronkan ulang data jaminan_kendaraan untuk suatu id_pengajuan dari daftar agunan hasil parse Excel
     * (digunakan saat re-upload MASTER Excel pada pengajuan yang sudah ada).
     */
    public static function syncKendaraanForPengajuan(PDO $pdo, int $idPengajuan, array $agunanList, string $namaDebitur): void
    {
        $kendaraanItems = array_values(array_filter(
            $agunanList,
            static fn($ag) => strtolower(trim((string) ($ag['jenis_agunan'] ?? ''))) === 'kendaraan'
        ));
        if (empty($kendaraanItems)) {
            return;
        }
        $colsKendaraan = [];
        try {
            $stmtCols = $pdo->query("SHOW COLUMNS FROM `jaminan_kendaraan`");
            foreach ($stmtCols->fetchAll(PDO::FETCH_ASSOC) as $c) {
                $colsKendaraan[$c['Field']] = true;
            }
        } catch (Throwable $e) {
            return;
        }
        if (empty($colsKendaraan)) {
            return;
        }

        $pdo->prepare("DELETE FROM jaminan_kendaraan WHERE id_pengajuan = ?")->execute([$idPengajuan]);
        foreach ($kendaraanItems as $ag) {
            $nilaiPasar = SimpleXlsxReader::parseCurrencyValue($ag['nilai_pasar'] ?? 0);
            $persenTaksasi = (float) ($ag['persen_taksasi'] ?? 70.0) ?: 70.0;
            $nilaiTaksasi = SimpleXlsxReader::parseCurrencyValue($ag['nilai_taksasi'] ?? 0);
            if ($nilaiTaksasi <= 0 && $nilaiPasar > 0) {
                $nilaiTaksasi = round($nilaiPasar * ($persenTaksasi / 100), 2);
            }
            $nilaiLikuidasi = SimpleXlsxReader::parseCurrencyValue($ag['nilai_likuidasi'] ?? 0);
            if ($nilaiLikuidasi <= 0 && $nilaiTaksasi > 0) {
                $nilaiLikuidasi = round($nilaiTaksasi * 0.70, 2);
            }
            $stnkDate = SimpleXlsxReader::parseDateValue($ag['masa_berlaku_stnk'] ?? '');
            $noBpkb = trim((string) ($ag['no_bpkb'] ?? $ag['nomor_dokumen'] ?? ''));
            $kendData = [
                'id_pengajuan' => $idPengajuan,
                'merk' => trim((string) ($ag['merk_kendaraan'] ?? $ag['merk'] ?? 'Kendaraan')),
                'tipe' => trim((string) ($ag['tipe_kendaraan'] ?? $ag['tipe'] ?? '')),
                'tahun_pembuatan' => (int) ($ag['tahun_pembuatan'] ?? $ag['tahun'] ?? (date('Y') - 5)),
                'warna' => trim((string) ($ag['warna'] ?? '')),
                'no_polisi' => trim((string) ($ag['no_polisi'] ?? $ag['nopol'] ?? $ag['nomor_dokumen'] ?? '')),
                'no_rangka' => trim((string) ($ag['no_rangka'] ?? '')),
                'no_mesin' => trim((string) ($ag['no_mesin'] ?? '')),
                'nama_pemilik' => trim((string) ($ag['nama_pemilik'] ?? $ag['atas_nama'] ?? $namaDebitur)),
                'nilai_pasar' => $nilaiPasar,
                'persentase_taksasi' => $persenTaksasi,
                'nilai_taksasi' => $nilaiTaksasi,
                'tipe_valuasi' => 'manual',
                'nilai_taksasi_manual' => $nilaiTaksasi,
                'nilai_likuidasi' => $nilaiLikuidasi,
                'no_bpkb' => $noBpkb ?: null,
                'no_stnk' => $noBpkb ?: null,
                'masa_berlaku_stnk' => $stnkDate ?: null,
            ];
            $kendData = array_filter($kendData, static fn($k) => isset($colsKendaraan[$k]), ARRAY_FILTER_USE_KEY);
            if (!empty($kendData)) {
                $kCols = implode(', ', array_map(static fn($c) => "`$c`", array_keys($kendData)));
                $kPh = implode(', ', array_fill(0, count($kendData), '?'));
                $pdo->prepare("INSERT INTO jaminan_kendaraan ({$kCols}) VALUES ({$kPh})")->execute(array_values($kendData));
            }
        }
    }

    private function mapJenisPekerjaanForm(string $rawJenisPekerjaan): string
    {
        $norm = function_exists('normalizeJenisPekerjaan')
            ? normalizeJenisPekerjaan($rawJenisPekerjaan)
            : strtolower(trim($rawJenisPekerjaan));

        $allowed = ['umum', 'pppk', 'perangkat_desa', 'kpr', 'kretamas', 'cashcolateral'];
        if (in_array($norm, $allowed, true)) {
            return $norm;
        }
        return 'umum';
    }

    private function mapRekomendasiForm(string $rawRek): string
    {
        $u = strtoupper(trim($rawRek));
        if (strpos($u, 'TIDAK') !== false || strpos($u, 'TOLAK') !== false) {
            return 'TIDAK LAYAK';
        }
        if (strpos($u, 'SYARAT') !== false || strpos($u, 'CATATAN') !== false) {
            return 'LAYAK DENGAN SYARAT';
        }
        return 'LAYAK';
    }

    // =========================================================================
    // VALIDASI DATA HASIL PARSING
    // =========================================================================

    public function validate(array $data, ?PDO $pdo = null): array
    {
        $errors = [];
        $warnings = [];

        $nasabah = $data['nasabah'] ?? [];
        $pinjaman = $data['pinjaman'] ?? [];
        $usaha = $data['usaha'] ?? [];
        $agunan = $data['agunan'] ?? [];
        $c6 = $data['analisis_6c'] ?? [];

        // 1. Data Nasabah
        if (empty(trim((string) ($nasabah['nama_debitur'] ?? '')))) {
            $errors[] = ['sheet' => 'DATA NASABAH', 'kolom' => 'nama_debitur', 'pesan' => 'Nama debitur wajib diisi.'];
        }

        $nik = preg_replace('/[^\d]/', '', (string) ($nasabah['nik'] ?? ''));
        if (empty($nik)) {
            $errors[] = ['sheet' => 'DATA NASABAH', 'kolom' => 'nik', 'pesan' => 'Nomor KTP / NIK wajib diisi.'];
        } elseif (strlen($nik) !== 16) {
            $errors[] = ['sheet' => 'DATA NASABAH', 'kolom' => 'nik', 'pesan' => "NIK harus tepat 16 digit angka (ditemukan: " . strlen($nik) . " digit)."];
        }

        if (empty(trim((string) ($nasabah['tempat_lahir'] ?? '')))) {
            $errors[] = ['sheet' => 'DATA NASABAH', 'kolom' => 'tempat_lahir', 'pesan' => 'Tempat lahir debitur wajib diisi.'];
        }

        $tglLahir = SimpleXlsxReader::parseDateValue($nasabah['tanggal_lahir'] ?? '');
        if (!$tglLahir) {
            $errors[] = ['sheet' => 'DATA NASABAH', 'kolom' => 'tanggal_lahir', 'pesan' => 'Tanggal lahir tidak valid (format harus YYYY-MM-DD).'];
        }

        if (empty(trim((string) ($nasabah['nama_ibu_kandung'] ?? '')))) {
            $errors[] = ['sheet' => 'DATA NASABAH', 'kolom' => 'nama_ibu_kandung', 'pesan' => 'Nama ibu kandung wajib diisi.'];
        }

        if (empty(trim((string) ($nasabah['no_hp'] ?? '')))) {
            $errors[] = ['sheet' => 'DATA NASABAH', 'kolom' => 'no_hp', 'pesan' => 'Nomor HP wajib diisi.'];
        }

        if (empty(trim((string) ($nasabah['alamat_ktp'] ?? '')))) {
            $errors[] = ['sheet' => 'DATA NASABAH', 'kolom' => 'alamat_ktp', 'pesan' => 'Alamat KTP wajib diisi.'];
        }

        // Cek duplicate NIK di database
        if ($pdo && !empty($nik)) {
            $stmt = $pdo->prepare("SELECT id_pengajuan, nama_debitur, status_pengajuan, jumlah_kredit FROM pengajuan_kredit WHERE nik = ? ORDER BY id_pengajuan DESC");
            $stmt->execute([$nik]);
            $existing = $stmt->fetchAll(PDO::FETCH_ASSOC);

            if (!empty($existing)) {
                $activePengajuan = array_filter($existing, function ($r) {
                    return !in_array($r['status_pengajuan'], ['selesai', 'ditolak', 'batal'], true);
                });

                if (!empty($activePengajuan)) {
                    $activeInfo = reset($activePengajuan);
                    $warnings[] = [
                        'sheet' => 'DATA NASABAH',
                        'kolom' => 'nik',
                        'pesan' => "Pemberitahuan: NIK ini memiliki pengajuan aktif sebelumnya (ID #{$activeInfo['id_pengajuan']}, status: '{$activeInfo['status_pengajuan']}'). Pastikan pengajuan baru ini adalah fasilitas lanjutan / top-up."
                    ];
                } else {
                    $warnings[] = [
                        'sheet' => 'DATA NASABAH',
                        'kolom' => 'nik',
                        'pesan' => "Informasi: NIK ini pernah terdaftar sebagai nasabah sebelumnya (Repeat Customer)."
                    ];
                }
            }
        }

        // 2. Data Pinjaman
        $plafon = SimpleXlsxReader::parseCurrencyValue($pinjaman['plafon_pengajuan'] ?? 0);
        if ($plafon <= 0) {
            $errors[] = ['sheet' => 'DATA PINJAMAN', 'kolom' => 'plafon_pengajuan', 'pesan' => 'Plafon pinjaman harus lebih dari 0.'];
        }

        $jw = (int) ($pinjaman['jangka_waktu_bulan'] ?? 0);
        if ($jw <= 0) {
            $errors[] = ['sheet' => 'DATA PINJAMAN', 'kolom' => 'jangka_waktu_bulan', 'pesan' => 'Jangka waktu pinjaman (bulan) harus lebih dari 0.'];
        }

        $bunga = SimpleXlsxReader::parseCurrencyValue($pinjaman['suku_bunga_tahunan'] ?? 0);
        if ($bunga <= 0) {
            $warnings[] = ['sheet' => 'DATA PINJAMAN', 'kolom' => 'suku_bunga_tahunan', 'pesan' => 'Suku bunga tahunan 0% atau belum diisi.'];
        }

        if (empty(trim((string) ($pinjaman['tujuan_pinjaman'] ?? '')))) {
            $errors[] = ['sheet' => 'DATA PINJAMAN', 'kolom' => 'tujuan_pinjaman', 'pesan' => 'Tujuan pinjaman wajib diisi.'];
        }

        // 3. Data Usaha
        if (empty(trim((string) ($usaha['nama_usaha'] ?? '')))) {
            $errors[] = ['sheet' => 'DATA USAHA', 'kolom' => 'nama_usaha', 'pesan' => 'Nama usaha wajib diisi.'];
        }

        $omzet = SimpleXlsxReader::parseCurrencyValue($usaha['omzet_per_bulan'] ?? 0);
        if ($omzet <= 0) {
            $warnings[] = ['sheet' => 'DATA USAHA', 'kolom' => 'omzet_per_bulan', 'pesan' => 'Omzet per bulan belum terisi atau 0.'];
        }

        // 4. Data Agunan
        if (empty($agunan)) {
            $warnings[] = ['sheet' => 'DATA AGUNAN', 'kolom' => 'jenis_agunan', 'pesan' => 'Tidak ada data agunan yang terdaftar. Analis disarankan melengkapi agunan sebelum submit.'];
        } else {
            foreach ($agunan as $idx => $ag) {
                $rowNum = $ag['_row_num'] ?? ($idx + 1);
                if (empty($ag['jenis_agunan'])) {
                    $errors[] = ['sheet' => 'DATA AGUNAN', 'kolom' => "Baris $rowNum", 'pesan' => "Jenis agunan pada baris $rowNum wajib ditentukan (tanah_bangunan/kendaraan/cashcolateral)."];
                }
                $taksasi = SimpleXlsxReader::parseCurrencyValue($ag['nilai_taksasi'] ?? 0);
                if ($taksasi <= 0) {
                    $warnings[] = ['sheet' => 'DATA AGUNAN', 'kolom' => "Baris $rowNum", 'pesan' => "Nilai taksasi objek agunan ke-" . ($idx + 1) . " masih 0."];
                }
            }
        }

        // 5. Analisis 6C
        $scores = ['score_character', 'score_capacity', 'score_capital', 'score_collateral', 'score_condition'];
        foreach ($scores as $sc) {
            $val = (int) ($c6[$sc] ?? 0);
            if ($val < 1 || $val > 5) {
                $warnings[] = ['sheet' => 'ANALISIS 6C', 'kolom' => $sc, 'pesan' => "Skor $sc sebaiknya berada di rentang 1 s/d 5 (ditemukan: $val)."];
            }
        }

        // 6. Audit Warnings (hidden sheets, #REF!, CIF kosong, perbedaan profil penghasilan, neraca sesudah)
        foreach (($data['audit_warnings'] ?? []) as $aw) {
            if (!empty($aw['pesan'])) {
                $warnings[] = $aw;
            }
        }

        return [
            'is_valid' => empty($errors),
            'errors' => $errors,
            'warnings' => $warnings,
            'error_count' => count($errors),
            'warning_count' => count($warnings)
        ];
    }

    // =========================================================================
    // PENYIMPANAN KE DATABASE (TERSINKRON DENGAN FORM & SCHEMA)
    // =========================================================================

    private function getTableColumns(PDO $pdo, string $table): array
    {
        try {
            $cols = [];
            foreach ($pdo->query("SHOW COLUMNS FROM `{$table}`") as $row) {
                $cols[$row['Field']] = true;
            }
            return $cols;
        } catch (Throwable $e) {
            return [];
        }
    }

    /**
     * Menyimpan seluruh data hasil import ke dalam database secara transaksional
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

        // Normalisasi format data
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
        $jw = (int) ($pinjaman['jangka_waktu_bulan'] ?? 12);
        if ($jw <= 0) {
            $jw = 12;
        }
        $sukuBunga = SimpleXlsxReader::parseCurrencyValue($pinjaman['suku_bunga_tahunan'] ?? 15.0);
        if ($sukuBunga > 0 && $sukuBunga <= 1) {
            $sukuBunga = $sukuBunga * 100;
        }

        $pinjamanKe = (int) ($pinjaman['pinjaman_ke'] ?? 1) ?: 1;
        $jenisPinjaman = trim((string) ($pinjaman['jenis_pinjaman'] ?? ''));
        $jenisPenggunaan = trim((string) ($pinjaman['jenis_penggunaan'] ?? $pinjaman['jenis_pengguna'] ?? ''));
        $sektorEkonomi = trim((string) ($pinjaman['sektor_ekonomi'] ?? ''));
        $jenisKredit = $this->mapJenisKreditForm($jenisPinjaman, $jenisPenggunaan, (string) ($pinjaman['tujuan_pinjaman'] ?? ''));
        $sistemAngsuran = normalizeSistemAngsuran(
            (string) ($pinjaman['sistem_angsuran'] ?? 'ANUITAS'),
            $jenisPinjaman,
            (string) ($pinjaman['tujuan_pinjaman'] ?? '')
        );
        $jangkaTempo = (strpos($sistemAngsuran, 'TEMPO') !== false) ? 12 : 1;
        $tujuanKredit = strtoupper(trim((string) ($pinjaman['tujuan_pinjaman'] ?? 'MODAL USAHA / KONSUMTIF')));

        $pekerjaanText = strtoupper(trim((string) ($pekerjaan['jenis_pekerjaan'] ?? 'WIRASWASTA')));
        // Identitas kategori mengikuti data jenis pinjaman / template MASTER PINJAMAN Excel, bukan asumsi nama pekerjaan
        $jenisPinjamanUpper = strtoupper($jenisPinjaman);
        if (strpos($jenisPinjamanUpper, 'PPPK') !== false || strpos($jenisPinjamanUpper, 'P3K') !== false) {
            $jenisPekerjaanForm = 'pppk';
        } elseif (strpos($jenisPinjamanUpper, 'PERANGKAT DESA') !== false) {
            $jenisPekerjaanForm = 'perangkat_desa';
        } else {
            $jenisPekerjaanForm = 'umum';
        }

        // Hitung estimasi angsuran menggunakan engine resmi 4 sistem
        $angsuranHitung = hitungAngsuranKredit($plafon, $sukuBunga, $jw, $sistemAngsuran, $jangkaTempo);
        $angsuranDiajukan = SimpleXlsxReader::parseCurrencyValue($pinjaman['angsuran_total_estimasi'] ?? 0);
        $formulaAmt = (float) ($angsuranHitung['angsuran_bulanan'] ?? 0);
        if ($sistemAngsuran !== 'ANUITAS') {
            $anuAmt = (float) (hitungAngsuranKredit($plafon, $sukuBunga, $jw, 'ANUITAS', $jangkaTempo)['angsuran_bulanan'] ?? 0);
            if ($angsuranDiajukan <= 0 || ($anuAmt > 0 && abs($angsuranDiajukan - $anuAmt) <= abs($angsuranDiajukan - $formulaAmt))) {
                $angsuranDiajukan = $formulaAmt;
            }
        } elseif ($angsuranDiajukan <= 0) {
            $angsuranDiajukan = $formulaAmt;
        }

        // Data Usaha & Cashflow (sinkron 1 sumber kebenaran dengan NERACA & credit_helper.php)
        $omzetBulan = SimpleXlsxReader::parseCurrencyValue($usaha['omzet_per_bulan'] ?? 0);
        $pendapatanLain = SimpleXlsxReader::parseCurrencyValue($usaha['pendapatan_lain'] ?? 0);
        $biayaBahanBaku = SimpleXlsxReader::parseCurrencyValue($usaha['harga_pokok_penjualan'] ?? 0);
        $biayaGaji = SimpleXlsxReader::parseCurrencyValue($usaha['biaya_tenaga_kerja'] ?? 0);
        $biayaSewa = SimpleXlsxReader::parseCurrencyValue($usaha['biaya_sewa'] ?? 0);
        $biayaTransport = SimpleXlsxReader::parseCurrencyValue($usaha['biaya_transportasi'] ?? 0);
        $biayaListrikAir = SimpleXlsxReader::parseCurrencyValue($usaha['biaya_listrik_air'] ?? 0);
        $biayaLainnya = SimpleXlsxReader::parseCurrencyValue($usaha['biaya_lainnya'] ?? 0);
        $biayaOpsUsaha = SimpleXlsxReader::parseCurrencyValue($usaha['biaya_operasional_usaha'] ?? $usaha['biaya_operasional'] ?? 0);

        $pengRt = SimpleXlsxReader::parseCurrencyValue($keuangan['pengeluaran_rumah_tangga'] ?? 0);
        $pengListrik = SimpleXlsxReader::parseCurrencyValue($keuangan['pengeluaran_listrik_air'] ?? 0);
        $pengSosial = SimpleXlsxReader::parseCurrencyValue($keuangan['pengeluaran_sosial_lain'] ?? 0);
        $cicilanBankLain = SimpleXlsxReader::parseCurrencyValue($keuangan['pengeluaran_angsuran_bank'] ?? 0);
        $angsuranBawonExisting = SimpleXlsxReader::parseCurrencyValue($keuangan['pengeluaran_angsuran_bawon'] ?? 0);

        $usahaEval = hitungAnalisisUsahaDanRepayment([
            'omset_per_bulan' => $omzetBulan,
            'pendapatan_lain' => $pendapatanLain,
            'biaya_bahan_baku' => $biayaBahanBaku,
            'biaya_gaji' => $biayaGaji,
            'biaya_operasional_usaha' => $biayaOpsUsaha,
            'biaya_sewa' => $biayaSewa,
            'biaya_transportasi' => $biayaTransport,
            'biaya_listrik' => $biayaListrikAir,
            'biaya_lainnya' => $biayaLainnya,
            'pengeluaran_rumah_tangga' => $pengRt,
            'pengeluaran_listrik_air' => $pengListrik,
            'pengeluaran_sosial_lain' => $pengSosial,
            'cicilan_lain' => $cicilanBankLain,
            'angsuran_bank_wonosobo_existing' => $angsuranBawonExisting,
            'jumlah_kredit' => $plafon,
            'suku_bunga' => $sukuBunga,
            'jangka_waktu' => $jw,
            'sistem_angsuran' => $sistemAngsuran,
            'angsuran_diajukan' => $angsuranDiajukan,
        ]);

        $biayaOperasional = $usahaEval['total_biaya_usaha'];
        $labaBersih = $usahaEval['keuntungan_bersih_usaha'];
        $biayaHidup = $pengRt + $pengListrik + $pengSosial;
        $cicilanLain = $cicilanBankLain;
        $totalPengeluaranTetap = $usahaEval['total_pengeluaran_rutin'];
        $netCashflow = $usahaEval['pendapatan_bersih'];
        $repaymentCapacity = $usahaEval['repayment_capacity'];

        $statusKelayakan = 'LAYAK';
        if ($angsuranDiajukan > 0) {
            $statusKelayakan = ($repaymentCapacity >= $angsuranDiajukan) ? 'LAYAK' : 'TIDAK LAYAK';
        } elseif ($repaymentCapacity <= 0) {
            $statusKelayakan = 'TIDAK LAYAK';
        }

        // Tentukan jenis_jaminan utama
        $jenisJaminanUtama = 'tanah_bangunan';
        if (!empty($agunanList)) {
            $firstType = strtolower(trim((string) ($agunanList[0]['jenis_agunan'] ?? '')));
            if (in_array($firstType, ['tanah_bangunan', 'kendaraan', 'cashcolateral', 'emas'], true)) {
                $jenisJaminanUtama = $firstType;
            }
        }

        // Note Analis (Tab Kesimpulan)
        $noteLines = array_filter([
            trim((string) ($catatan['hasil_survei'] ?? '')),
            trim((string) ($catatan['keterangan_tambahan'] ?? '')),
            trim((string) ($c6['kesimpulan_6c'] ?? '')),
        ]);
        $noteAnalis = implode("\n", array_unique($noteLines));

        $colsPengajuan = $this->getTableColumns($pdo, 'pengajuan_kredit');
        $colsNeraca = $this->getTableColumns($pdo, 'analisa_neraca');
        $colsKendaraan = $this->getTableColumns($pdo, 'jaminan_kendaraan');
        $colsTanah = $this->getTableColumns($pdo, 'jaminan_tanah_bangunan');
        $colsCash = $this->getTableColumns($pdo, 'jaminan_cashcolateral');

        $pdo->beginTransaction();

        try {
            // 1. INSERT KE pengajuan_kredit (kolom dinamis sesuai schema aktif)
            $pkData = [
                'nama_debitur' => $namaDebitur,
                'nik' => $nik,
                'npwp' => trim((string) ($nasabah['npwp'] ?? '')),
                'nib' => trim((string) ($nasabah['nib'] ?? '')),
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
                'id_nasabah' => trim((string) ($nasabah['id_nasabah'] ?? '')),
                'cif' => trim((string) ($nasabah['cif'] ?? '')),
                'jenis_kelamin' => strtoupper(trim((string) ($nasabah['jenis_kelamin'] ?? ''))),
                'kode_pos' => trim((string) ($nasabah['kode_pos'] ?? '')),
                'profil_risiko' => strtoupper(trim((string) ($nasabah['profil_risiko'] ?? ''))),
                'penghasilan_profil' => SimpleXlsxReader::parseCurrencyValue($nasabah['penghasilan_profil'] ?? ($pekerjaan['penghasilan_per_bulan'] ?? 0)),
                'nama_analis' => trim((string) ($nasabah['nama_analis'] ?? '')),
                'alamat_pekerjaan' => strtoupper(trim((string) ($pekerjaan['alamat_pekerjaan'] ?? ''))),
                'nama_instansi' => strtoupper(trim((string) ($pekerjaan['nama_instansi_usaha'] ?? ''))),
                'alamat_instansi' => strtoupper(trim((string) ($pekerjaan['alamat_instansi'] ?? $pekerjaan['alamat_pekerjaan'] ?? ''))),
                'telepon_kantor' => trim((string) ($pekerjaan['telepon_kantor'] ?? '')),
                'departemen_bagian' => strtoupper(trim((string) ($pekerjaan['departemen_bagian'] ?? ''))),
                'jabatan' => strtoupper(trim((string) ($pekerjaan['jabatan'] ?? ''))),
                'nama_usaha' => strtoupper(trim((string) ($usaha['nama_usaha'] ?? ''))),
                'alamat_usaha' => strtoupper(trim((string) ($usaha['alamat_usaha'] ?? ''))),
                'bidang_usaha' => strtoupper(trim((string) ($usaha['bidang_usaha'] ?? ''))),
                'lama_usaha' => strtoupper(trim((string) ($usaha['lama_usaha'] ?? ''))),
                'status_kepemilikan_usaha' => strtoupper(trim((string) ($usaha['status_kepemilikan_usaha'] ?? ''))),
                'omset_per_bulan' => $omzetBulan,
                'pendapatan_lain' => $pendapatanLain,
                'biaya_bahan_baku' => $biayaBahanBaku,
                'biaya_gaji' => $biayaGaji,
                'biaya_listrik' => $biayaListrikAir,
                'biaya_air' => 0,
                'biaya_sewa' => $biayaSewa,
                'biaya_transportasi' => $biayaTransport,
                'biaya_lainnya' => $biayaLainnya,
                'biaya_operasional_usaha' => $biayaOpsUsaha,
                'biaya_operasional' => $biayaOperasional,
                'laba_bersih' => $labaBersih,
                'cashflow_usaha' => $labaBersih,
                'repayment_capacity' => $repaymentCapacity,
                'repayment_capacity_dihitung' => $repaymentCapacity,
                'pengeluaran_rumah_tangga' => $pengRt,
                'pengeluaran_listrik_air' => $pengListrik,
                'pengeluaran_sosial_lain' => $pengSosial,
                'angsuran_bank_wonosobo_existing' => $angsuranBawonExisting,
                'biaya_hidup' => $biayaHidup,
                'cicilan_lain' => $cicilanLain,
                'total_pengeluaran_tetap' => $totalPengeluaranTetap,
                'net_cashflow' => $netCashflow,
                'jumlah_kredit' => $plafon,
                'jangka_waktu' => $jw,
                'jangka_tempo' => $jangkaTempo,
                'suku_bunga' => $sukuBunga,
                'tujuan_kredit' => $tujuanKredit,
                'pinjaman_ke' => $pinjamanKe,
                'angsuran_diajukan' => $angsuranDiajukan,
                'jenis_kredit' => $jenisKredit,
                'jenis_pinjaman' => strtoupper($jenisPinjaman),
                'jenis_penggunaan' => strtoupper($jenisPenggunaan),
                'sektor_ekonomi' => strtoupper($sektorEkonomi),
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
                throw new Exception("Gagal membuat data pengajuan kredit baru.");
            }

            // 2. INSERT KE analisa_neraca (sebelum + sesudah kredit, tanpa modal auto-plug)
            $aktKas = SimpleXlsxReader::parseCurrencyValue($keuangan['aktiva_kas'] ?? 0);
            $aktTab = SimpleXlsxReader::parseCurrencyValue($keuangan['aktiva_tabungan'] ?? 0);
            $aktTan = SimpleXlsxReader::parseCurrencyValue($keuangan['aktiva_tanah'] ?? 0);
            $aktKen = SimpleXlsxReader::parseCurrencyValue($keuangan['aktiva_kendaraan'] ?? 0);
            $aktStk = SimpleXlsxReader::parseCurrencyValue($keuangan['aktiva_stok'] ?? 0);
            $aktLain = SimpleXlsxReader::parseCurrencyValue($keuangan['aktiva_lainnya'] ?? 0);

            $pasBank = SimpleXlsxReader::parseCurrencyValue($keuangan['pasiva_hutang_bank'] ?? 0);
            $pasBawon = SimpleXlsxReader::parseCurrencyValue($keuangan['pasiva_hutang_bawon'] ?? 0);
            $pasLain = SimpleXlsxReader::parseCurrencyValue($keuangan['pasiva_hutang_lain'] ?? 0);
            $modalInput = SimpleXlsxReader::parseCurrencyValue($keuangan['modal_sebelum_input'] ?? ($keuangan['pasiva_modal'] ?? 0));

            $neracaEval = hitungNeracaSebelumDanSesudah([
                'aktiva_kas' => $aktKas,
                'aktiva_tabungan' => $aktTab,
                'aktiva_tanah' => $aktTan,
                'aktiva_kendaraan' => $aktKen,
                'aktiva_stok' => $aktStk,
                'aktiva_lainnya' => $aktLain,
                'pasiva_hutang_bank' => $pasBank,
                'pasiva_hutang_bawon' => $pasBawon,
                'pasiva_hutang_lain' => $pasLain,
                'modal_sebelum_input' => $modalInput,
                'aktiva_kas_sesudah' => $keuangan['aktiva_kas_sesudah'] ?? null,
                'aktiva_tabungan_sesudah' => $keuangan['aktiva_tabungan_sesudah'] ?? null,
                'aktiva_tanah_sesudah' => $keuangan['aktiva_tanah_sesudah'] ?? null,
                'aktiva_kendaraan_sesudah' => $keuangan['aktiva_kendaraan_sesudah'] ?? null,
                'aktiva_stok_sesudah' => $keuangan['aktiva_stok_sesudah'] ?? null,
                'aktiva_lainnya_sesudah' => $keuangan['aktiva_lainnya_sesudah'] ?? null,
                'pasiva_hutang_bank_sesudah' => $keuangan['pasiva_hutang_bank_sesudah'] ?? null,
                'pasiva_hutang_lain_sesudah' => $keuangan['pasiva_hutang_lain_sesudah'] ?? null,
                'pasiva_pinjaman_bawon_sesudah' => $keuangan['pasiva_pinjaman_bawon_sesudah'] ?? null,
                'pencairan_kredit' => $keuangan['pencairan_kredit'] ?? $plafon,
                'penggunaan_dana_kredit' => $keuangan['penggunaan_dana_kredit'] ?? '',
                'harga_aset_dibeli' => $keuangan['harga_aset_dibeli'] ?? 0,
                'bukti_transaksi_ada' => $keuangan['bukti_transaksi_ada'] ?? 0,
            ], $plafon, $tujuanKredit);

            $neracaData = [
                'id_pengajuan' => $idPengajuan,
                'aktiva_kas' => $neracaEval['sebelum']['kas'],
                'aktiva_tabungan' => $neracaEval['sebelum']['tabungan'],
                'aktiva_tanah' => $neracaEval['sebelum']['tanah'],
                'aktiva_kendaraan' => $neracaEval['sebelum']['kendaraan'],
                'aktiva_stok' => $neracaEval['sebelum']['stok'],
                'aktiva_lainnya' => $neracaEval['sebelum']['lainnya'],
                'rincian_tanah_json' => !empty($keuangan['rincian_tanah']) ? json_encode($keuangan['rincian_tanah'], JSON_UNESCAPED_UNICODE) : null,
                'rincian_kendaraan_json' => !empty($keuangan['rincian_kendaraan']) ? json_encode($keuangan['rincian_kendaraan'], JSON_UNESCAPED_UNICODE) : null,
                'pasiva_hutang_bank' => $neracaEval['sebelum']['pinjaman_bank_lain'],
                'pasiva_hutang_bawon' => $neracaEval['sebelum']['pinjaman_bawon'],
                'pasiva_hutang_lain' => $neracaEval['sebelum']['pajak_pbb'],
                'pasiva_modal' => $neracaEval['sebelum']['modal'] ?? 0,
                'modal_sebelum_input' => $neracaEval['sebelum']['modal'] ?? 0,
                'selisih_sebelum' => $neracaEval['sebelum']['selisih'],
                'status_neraca_sebelum' => $neracaEval['sebelum']['status'],
                'total_aktiva' => $neracaEval['sebelum']['total_aktiva'],
                'total_pasiva' => $neracaEval['sebelum']['total_pasiva'],
                'aktiva_kas_sesudah' => $neracaEval['sesudah']['kas'],
                'aktiva_tabungan_sesudah' => $neracaEval['sesudah']['tabungan'],
                'aktiva_tanah_sesudah' => $neracaEval['sesudah']['tanah'],
                'aktiva_kendaraan_sesudah' => $neracaEval['sesudah']['kendaraan'],
                'aktiva_stok_sesudah' => $neracaEval['sesudah']['stok'],
                'aktiva_lainnya_sesudah' => $neracaEval['sesudah']['lainnya'],
                'pasiva_hutang_bank_sesudah' => $neracaEval['sesudah']['pinjaman_bank_lain'],
                'pasiva_hutang_lain_sesudah' => $neracaEval['sesudah']['pajak_pbb'],
                'pasiva_pinjaman_bawon_sesudah' => $neracaEval['sesudah']['pinjaman_bawon'],
                'pasiva_modal_sesudah' => $neracaEval['sesudah']['modal'],
                'total_aktiva_sesudah' => $neracaEval['sesudah']['total_aktiva'],
                'total_pasiva_sesudah' => $neracaEval['sesudah']['total_pasiva'],
                'pencairan_kredit' => $neracaEval['sesudah']['pencairan_kredit'],
                'penggunaan_dana_kredit' => $neracaEval['sesudah']['penggunaan_dana_kredit'],
                'harga_aset_dibeli' => $neracaEval['sesudah']['harga_aset_dibeli'],
                'bukti_transaksi_ada' => $neracaEval['sesudah']['bukti_transaksi_ada'] ? 1 : 0,
                'keterangan_penggunaan_kredit' => $tujuanKredit,
                'perubahan_modal_sesudah' => 0,
                'selisih_sesudah' => $neracaEval['sesudah']['selisih'],
                'status_neraca_sesudah' => $neracaEval['sesudah']['status'],
                'catatan_neraca_sesudah' => implode(' ', (array) ($neracaEval['sesudah']['catatan'] ?? [])),
            ];
            if (!empty($colsNeraca)) {
                $neracaData = array_filter($neracaData, fn($k) => isset($colsNeraca[$k]), ARRAY_FILTER_USE_KEY);
            }
            $nCols = implode(', ', array_map(fn($c) => "`$c`", array_keys($neracaData)));
            $nPh = implode(', ', array_fill(0, count($neracaData), '?'));
            $pdo->prepare("INSERT INTO analisa_neraca ({$nCols}) VALUES ({$nPh})")->execute(array_values($neracaData));

            // 3. INSERT KE analisa_5c (termasuk skor terbobot Bank Wonosobo)
            $cols5c = $this->getTableColumns($pdo, 'analisa_5c');
            $scChar = min(5, max(1, (int) ($c6['score_character'] ?? 4) ?: 4));
            $scCap = min(5, max(1, (int) ($c6['score_capacity'] ?? 4) ?: 4));
            $scCapital = min(5, max(1, (int) ($c6['score_capital'] ?? 4) ?: 4));
            $scCond = min(5, max(1, (int) ($c6['score_condition'] ?? 4) ?: 4));
            $scColl = min(5, max(1, (int) ($c6['score_collateral'] ?? 4) ?: 4));
            $scConst = min(5, max(1, (int) ($c6['score_constraint'] ?? 5) ?: 5));
            $weightedScore = (float) ($c6['weighted_score'] ?? round(($scChar * 0.2) + ($scCap * 0.3) + ($scCapital * 0.2) + ($scCond * 0.1) + ($scColl * 0.2), 2));
            $totalScore = $weightedScore > 0 ? $weightedScore : round(($scChar + $scCap + $scCapital + $scCond + $scColl + $scConst) / 6, 2);

            $rekomendasi6c = $this->mapRekomendasiForm((string) ($c6['rekomendasi_6c'] ?? $catatan['rekomendasi_analis'] ?? 'LAYAK'));
            $keputusanScore = (string) ($c6['keputusan_score'] ?? $rekomendasi6c);

            $data5c = [
                'id_pengajuan' => $idPengajuan,
                'character_score' => $scChar,
                'capacity_score' => $scCap,
                'capital_score' => $scCapital,
                'condition_score' => $scCond,
                'collateral_score' => $scColl,
                'constraint_score' => $scConst,
                'total_score' => $totalScore,
                'weighted_score' => $weightedScore,
                'keputusan_score' => $keputusanScore,
                'capacity_ratio' => (float) ($c6['capacity_ratio'] ?? 0),
                'capital_ratio' => (float) ($c6['capital_ratio'] ?? 0),
                'collateral_ratio' => (float) ($c6['collateral_ratio'] ?? 0),
                'catatan_5c' => trim((string) ($c6['kesimpulan_6c'] ?? $catatan['keterangan_tambahan'] ?? 'Memenuhi syarat kelayakan kredit.')),
                'rekomendasi' => $rekomendasi6c,
                'catatan_character' => trim((string) ($c6['catatan_character'] ?? $catatan['kondisi_karakter'] ?? '')),
                'catatan_capacity' => trim((string) ($c6['catatan_capacity'] ?? '')),
                'catatan_capital' => trim((string) ($c6['catatan_capital'] ?? '')),
                'catatan_collateral' => trim((string) ($c6['catatan_collateral'] ?? $catatan['kondisi_agunan'] ?? '')),
                'catatan_condition' => trim((string) ($c6['catatan_condition'] ?? $catatan['kondisi_usaha'] ?? '')),
                'catatan_constraint_risk' => trim((string) ($c6['catatan_constraint'] ?? $catatan['catatan_risiko'] ?? '')),
            ];
            if (!empty($cols5c)) {
                $data5c = array_filter($data5c, fn($k) => isset($cols5c[$k]), ARRAY_FILTER_USE_KEY);
            }
            $c5Cols = implode(', ', array_map(fn($c) => "`$c`", array_keys($data5c)));
            $c5Ph = implode(', ', array_fill(0, count($data5c), '?'));
            $pdo->prepare("INSERT INTO analisa_5c ({$c5Cols}) VALUES ({$c5Ph})")->execute(array_values($data5c));

            // 4. INSERT DATA AGUNAN
            foreach ($agunanList as $ag) {
                $tipeAg = strtolower(trim((string) ($ag['jenis_agunan'] ?? 'tanah_bangunan')));
                $nilaiPasar = SimpleXlsxReader::parseCurrencyValue($ag['nilai_pasar'] ?? 0);
                $persenTaksasi = (float) ($ag['persen_taksasi'] ?? 70.0) ?: 70.0;
                $nilaiTaksasi = SimpleXlsxReader::parseCurrencyValue($ag['nilai_taksasi'] ?? 0);
                if ($nilaiTaksasi <= 0 && $nilaiPasar > 0) {
                    $nilaiTaksasi = round($nilaiPasar * ($persenTaksasi / 100), 2);
                }
                $nilaiLikuidasi = SimpleXlsxReader::parseCurrencyValue($ag['nilai_likuidasi'] ?? 0);
                if ($nilaiLikuidasi <= 0) {
                    if ($tipeAg === 'tanah_bangunan' && $nilaiPasar > 0) {
                        $nilaiLikuidasi = round($nilaiPasar * 0.55, 2);
                    } elseif ($nilaiTaksasi > 0) {
                        $nilaiLikuidasi = round($nilaiTaksasi * 0.70, 2);
                    }
                }

                if ($tipeAg === 'kendaraan') {
                    $stnkDate = SimpleXlsxReader::parseDateValue($ag['masa_berlaku_stnk'] ?? '');
                    $noBpkb = trim((string) ($ag['no_bpkb'] ?? $ag['nomor_dokumen'] ?? ''));
                    $kendData = [
                        'id_pengajuan' => $idPengajuan,
                        'merk' => trim((string) ($ag['merk_kendaraan'] ?? 'Kendaraan')),
                        'tipe' => trim((string) ($ag['tipe_kendaraan'] ?? '')),
                        'tahun_pembuatan' => (int) ($ag['tahun_pembuatan'] ?? (date('Y') - 5)),
                        'warna' => trim((string) ($ag['warna'] ?? '')),
                        'no_polisi' => trim((string) ($ag['no_polisi'] ?? $ag['nomor_dokumen'] ?? '')),
                        'no_rangka' => trim((string) ($ag['no_rangka'] ?? '')),
                        'no_mesin' => trim((string) ($ag['no_mesin'] ?? '')),
                        'nama_pemilik' => trim((string) ($ag['nama_pemilik'] ?? $namaDebitur)),
                        'nilai_pasar' => $nilaiPasar,
                        'persentase_taksasi' => $persenTaksasi,
                        'nilai_taksasi' => $nilaiTaksasi,
                        'tipe_valuasi' => 'manual',
                        'nilai_taksasi_manual' => $nilaiTaksasi,
                        'nilai_likuidasi' => $nilaiLikuidasi,
                        'no_bpkb' => $noBpkb ?: null,
                        'no_stnk' => $noBpkb ?: null,
                        'masa_berlaku_stnk' => $stnkDate ?: null,
                    ];
                    if (!empty($colsKendaraan)) {
                        $kendData = array_filter($kendData, fn($k) => isset($colsKendaraan[$k]), ARRAY_FILTER_USE_KEY);
                    }
                    $kCols = implode(', ', array_map(fn($c) => "`$c`", array_keys($kendData)));
                    $kPh = implode(', ', array_fill(0, count($kendData), '?'));
                    $pdo->prepare("INSERT INTO jaminan_kendaraan ({$kCols}) VALUES ({$kPh})")->execute(array_values($kendData));
                } elseif ($tipeAg === 'cashcolateral' || $tipeAg === 'deposito') {
                    $ccData = [
                        'id_pengajuan' => $idPengajuan,
                        'jenis_agunan' => 'bilyet_deposito',
                        'nomor_bilyet' => trim((string) ($ag['nomor_dokumen'] ?? $ag['no_rekening_bilyet'] ?? '')),
                        'nomor_rekening' => trim((string) ($ag['no_rekening_bilyet'] ?? '')),
                        'atas_nama' => trim((string) ($ag['nama_pemilik'] ?? $namaDebitur)),
                        'nilai_nominal' => $nilaiPasar,
                        'nilai_taksasi' => $nilaiTaksasi,
                        'keterangan' => trim((string) ($ag['keterangan_agunan'] ?? 'Deposito Bank')),
                    ];
                    if (!empty($colsCash)) {
                        $ccData = array_filter($ccData, fn($k) => isset($colsCash[$k]), ARRAY_FILTER_USE_KEY);
                    }
                    $cCols = implode(', ', array_map(fn($c) => "`$c`", array_keys($ccData)));
                    $cPh = implode(', ', array_fill(0, count($ccData), '?'));
                    $pdo->prepare("INSERT INTO jaminan_cashcolateral ({$cCols}) VALUES ({$cPh})")->execute(array_values($ccData));
                } else {
                    $luasTanah = (float) ($ag['luas_tanah'] ?? 0);
                    $luasBangunan = (float) ($ag['luas_bangunan'] ?? 0);
                    $luasBangunan2 = (float) ($ag['luas_bangunan_2'] ?? 0);
                    $hargaTanahPasar = SimpleXlsxReader::parseCurrencyValue($ag['harga_tanah_pasar'] ?? $ag['harga_tanah_m2'] ?? 0);
                    $hargaBangunanM2 = SimpleXlsxReader::parseCurrencyValue($ag['harga_bangunan_m2'] ?? 0);

                    // Jika template tidak mengisi harga_tanah_pasar / harga_bangunan_m2 secara eksplisit, turunkan dari nilai_pasar agar form edit tidak mereset nilai ke 0
                    if ($hargaTanahPasar <= 0 && $luasTanah > 0 && $nilaiPasar > 0 && $hargaBangunanM2 <= 0) {
                        $hargaTanahPasar = round($nilaiPasar / $luasTanah, 2);
                    }

                    $luasSppt = (float) ($ag['luas_tanah_sppt'] ?? $luasTanah);
                    $hargaSppt = SimpleXlsxReader::parseCurrencyValue($ag['harga_tanah_sppt'] ?? $hargaTanahPasar);
                    $wajarSppt = SimpleXlsxReader::parseCurrencyValue($ag['nilai_wajar_sppt'] ?? ($luasSppt * $hargaSppt));
                    $taksasiSppt = SimpleXlsxReader::parseCurrencyValue($ag['nilai_taksasi_sppt'] ?? ($wajarSppt * ($persenTaksasi / 100)));
                    $likSppt = SimpleXlsxReader::parseCurrencyValue($ag['nilai_likuidasi_sppt'] ?? ($taksasiSppt * 0.7));

                    $tanahData = [
                        'id_pengajuan' => $idPengajuan,
                        'alamat_agunan' => trim((string) ($ag['alamat_agunan'] ?? $nasabah['alamat_ktp'] ?? '')),
                        'jenis_surat' => trim((string) ($ag['jenis_surat'] ?? 'SHM')),
                        'nomor_surat' => trim((string) ($ag['nomor_dokumen'] ?? 'SHM')),
                        'atas_nama' => trim((string) ($ag['nama_pemilik'] ?? $namaDebitur)),
                        'kategori_agunan' => trim((string) ($ag['kategori_agunan'] ?? 'rumah_tinggal')),
                        'luas_tanah' => $luasTanah,
                        'luas_tanah_sppt' => $luasSppt,
                        'harga_tanah_sppt' => $hargaSppt,
                        'nilai_wajar_sppt' => $wajarSppt,
                        'nilai_taksasi_sppt' => $taksasiSppt,
                        'nilai_likuidasi_sppt' => $likSppt,
                        'harga_tanah_pasar' => $hargaTanahPasar,
                        'luas_bangunan' => $luasBangunan,
                        'luas_bangunan_2' => $luasBangunan2,
                        'harga_bangunan_m2' => $hargaBangunanM2,
                        'nilai_pasar' => $nilaiPasar,
                        'persentase_taksasi' => $persenTaksasi,
                        'nilai_taksasi' => $nilaiTaksasi,
                        'tipe_valuasi' => 'manual',
                        'nilai_taksasi_manual' => $nilaiTaksasi,
                        'nilai_likuidasi' => $nilaiLikuidasi,
                    ];
                    if (!empty($colsTanah)) {
                        $tanahData = array_filter($tanahData, fn($k) => isset($colsTanah[$k]), ARRAY_FILTER_USE_KEY);
                    }
                    $tCols = implode(', ', array_map(fn($c) => "`$c`", array_keys($tanahData)));
                    $tPh = implode(', ', array_fill(0, count($tanahData), '?'));
                    $pdo->prepare("INSERT INTO jaminan_tanah_bangunan ({$tCols}) VALUES ({$tPh})")->execute(array_values($tanahData));
                }
            }

            // 5. AUDIT LOGGING
            $logText = "Import Excel Analisis Kredit (ID Pengajuan: #$idPengajuan, Debitur: '$namaDebitur', NIK: '$nik', Plafon: Rp " . number_format($plafon, 0, ',', '.') . ")";
            if (function_exists('auditLog')) {
                auditLog($pdo, $userId, $logText);
            } elseif (function_exists('logActivity')) {
                logActivity($userId, $logText);
            }

            $pdo->commit();

            return $idPengajuan;
        } catch (Exception $e) {
            $pdo->rollBack();
            throw new Exception("Gagal menyimpan data import ke database: " . $e->getMessage());
        }
    }
}
