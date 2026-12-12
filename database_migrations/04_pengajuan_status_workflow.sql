-- Migrasi Alur Pengiriman ke Atasan, Nomor Pengajuan, & Riwayat Status
-- Idempotent migration

ALTER TABLE pengajuan_kredit
    ADD COLUMN IF NOT EXISTS nomor_pengajuan VARCHAR(40) NULL AFTER id_pengajuan,
    ADD COLUMN IF NOT EXISTS submitted_at DATETIME NULL AFTER tanggal_pengajuan,
    ADD COLUMN IF NOT EXISTS submitted_by INT NULL AFTER submitted_at,
    ADD COLUMN IF NOT EXISTS master_version_checked INT NULL AFTER submitted_by;

ALTER TABLE approval_kredit
    ADD COLUMN IF NOT EXISTS master_doc_id INT NULL AFTER catatan,
    ADD COLUMN IF NOT EXISTS master_version INT NULL AFTER master_doc_id,
    ADD COLUMN IF NOT EXISTS revisi_bagian TEXT NULL AFTER master_version;

CREATE TABLE IF NOT EXISTS pengajuan_status_history (
    id_history INT AUTO_INCREMENT PRIMARY KEY,
    id_pengajuan INT NOT NULL,
    id_user INT NOT NULL,
    user_role VARCHAR(50) NOT NULL,
    aktivitas VARCHAR(255) NOT NULL,
    status_label VARCHAR(60) NOT NULL,
    catatan TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_psh_pengajuan (id_pengajuan, created_at),
    FOREIGN KEY (id_pengajuan) REFERENCES pengajuan_kredit(id_pengajuan) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
