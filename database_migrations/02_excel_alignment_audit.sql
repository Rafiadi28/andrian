-- ============================================================
-- MIGRATION 02: PENYESUAIAN STRUKTUR DATA EXCEL BANK WONOSOBO
-- Aman & idempoten: hanya menambah kolom baru tanpa menghapus data lama.
-- ============================================================

-- 1. pengajuan_kredit: CIF terpisah, JK, kode pos, profil nasabah, metadata kredit, rincian biaya & pengeluaran
ALTER TABLE pengajuan_kredit
    ADD COLUMN IF NOT EXISTS cif VARCHAR(50) NULL COMMENT 'Nomor CIF sebenarnya (terpisah dari id_nasabah & nik)' AFTER id_nasabah,
    ADD COLUMN IF NOT EXISTS jenis_kelamin VARCHAR(10) NULL COMMENT 'L / P (MASTER NASABAH!D12)' AFTER status_perkawinan,
    ADD COLUMN IF NOT EXISTS kode_pos VARCHAR(20) NULL AFTER kota_kabupaten,
    ADD COLUMN IF NOT EXISTS profil_risiko VARCHAR(50) NULL COMMENT 'MASTER NASABAH!B41' AFTER pekerjaan,
    ADD COLUMN IF NOT EXISTS penghasilan_profil DECIMAL(15,2) NULL DEFAULT NULL COMMENT 'Penghasilan profil nasabah (MASTER NASABAH!B40), terpisah dari omzet & laba' AFTER profil_risiko,
    ADD COLUMN IF NOT EXISTS nama_analis VARCHAR(150) NULL COMMENT 'DATA AWAL NASABAH!B26' AFTER input_by,
    ADD COLUMN IF NOT EXISTS jenis_pinjaman VARCHAR(100) NULL COMMENT 'DATA AWAL NASABAH!B28' AFTER jenis_kredit,
    ADD COLUMN IF NOT EXISTS jenis_penggunaan VARCHAR(100) NULL COMMENT 'DATA AWAL NASABAH!B29' AFTER jenis_pinjaman,
    ADD COLUMN IF NOT EXISTS sektor_ekonomi VARCHAR(150) NULL COMMENT 'DATA AWAL NASABAH!B30' AFTER jenis_penggunaan,
    ADD COLUMN IF NOT EXISTS sistem_angsuran VARCHAR(30) NULL DEFAULT 'ANUITAS' COMMENT 'ANUITAS|FLAT|TEMPO|TEMPO MENURUN' AFTER jangka_tempo,
    ADD COLUMN IF NOT EXISTS alamat_usaha TEXT NULL AFTER nama_usaha,
    ADD COLUMN IF NOT EXISTS status_kepemilikan_usaha VARCHAR(100) NULL AFTER lama_usaha,
    ADD COLUMN IF NOT EXISTS biaya_operasional_usaha DECIMAL(15,2) DEFAULT 0.00 COMMENT 'Biaya operasional murni (NERACA!AA14), terpisah dari total biaya usaha' AFTER biaya_gaji,
    ADD COLUMN IF NOT EXISTS pengeluaran_rumah_tangga DECIMAL(15,2) DEFAULT 0.00 AFTER biaya_hidup,
    ADD COLUMN IF NOT EXISTS pengeluaran_listrik_air DECIMAL(15,2) DEFAULT 0.00 AFTER pengeluaran_rumah_tangga,
    ADD COLUMN IF NOT EXISTS pengeluaran_sosial_lain DECIMAL(15,2) DEFAULT 0.00 AFTER pengeluaran_listrik_air,
    ADD COLUMN IF NOT EXISTS angsuran_bank_wonosobo_existing DECIMAL(15,2) DEFAULT 0.00 AFTER cicilan_lain;

-- 2. analisa_neraca: Rincian aset JSON, pinjaman bawon terpisah, modal eksplisit, rekonstruksi sesudah kredit
ALTER TABLE analisa_neraca
    ADD COLUMN IF NOT EXISTS rincian_tanah_json JSON NULL AFTER aktiva_tanah,
    ADD COLUMN IF NOT EXISTS rincian_kendaraan_json JSON NULL AFTER aktiva_kendaraan,
    ADD COLUMN IF NOT EXISTS pasiva_hutang_bawon DECIMAL(15,2) DEFAULT 0.00 AFTER pasiva_hutang_bank,
    ADD COLUMN IF NOT EXISTS modal_sebelum_input DECIMAL(15,2) NULL COMMENT 'Modal sendiri sebelum kredit dari input/data sebenarnya (bukan penyeimbang otomatis)' AFTER pasiva_modal,
    ADD COLUMN IF NOT EXISTS selisih_sebelum DECIMAL(15,2) DEFAULT 0.00 AFTER total_pasiva,
    ADD COLUMN IF NOT EXISTS status_neraca_sebelum VARCHAR(50) NULL AFTER selisih_sebelum,
    ADD COLUMN IF NOT EXISTS pencairan_kredit DECIMAL(15,2) DEFAULT 0.00 AFTER total_pasiva_sesudah,
    ADD COLUMN IF NOT EXISTS penggunaan_dana_kredit VARCHAR(100) NULL AFTER pencairan_kredit,
    ADD COLUMN IF NOT EXISTS harga_aset_dibeli DECIMAL(15,2) NULL AFTER penggunaan_dana_kredit,
    ADD COLUMN IF NOT EXISTS bukti_transaksi_ada TINYINT(1) NOT NULL DEFAULT 0 AFTER harga_aset_dibeli,
    ADD COLUMN IF NOT EXISTS keterangan_penggunaan_kredit TEXT NULL AFTER bukti_transaksi_ada,
    ADD COLUMN IF NOT EXISTS perubahan_modal_sesudah DECIMAL(15,2) DEFAULT 0.00 AFTER keterangan_penggunaan_kredit,
    ADD COLUMN IF NOT EXISTS selisih_sesudah DECIMAL(15,2) DEFAULT 0.00 AFTER perubahan_modal_sesudah,
    ADD COLUMN IF NOT EXISTS status_neraca_sesudah VARCHAR(50) NULL AFTER selisih_sesudah,
    ADD COLUMN IF NOT EXISTS catatan_neraca_sesudah TEXT NULL AFTER status_neraca_sesudah;

-- 3. analisa_5c: Rasio, bobot SCORE, dan detail indikator sheet 6 C
ALTER TABLE analisa_5c
    ADD COLUMN IF NOT EXISTS character_detail_json JSON NULL AFTER catatan_character,
    ADD COLUMN IF NOT EXISTS condition_detail_json JSON NULL AFTER catatan_condition,
    ADD COLUMN IF NOT EXISTS capacity_ratio DECIMAL(10,2) NULL AFTER capacity_score,
    ADD COLUMN IF NOT EXISTS capital_ratio DECIMAL(10,2) NULL AFTER capital_score,
    ADD COLUMN IF NOT EXISTS collateral_ratio DECIMAL(10,2) NULL AFTER collateral_score,
    ADD COLUMN IF NOT EXISTS weighted_score DECIMAL(5,2) NULL AFTER total_score,
    ADD COLUMN IF NOT EXISTS keputusan_score VARCHAR(50) NULL AFTER rekomendasi;
