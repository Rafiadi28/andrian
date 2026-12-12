-- Migrasi Struktur Folder Foto & Dokumen Pendukung (Terpisah dari MASTER Excel)
-- Idempotent migration

CREATE TABLE IF NOT EXISTS pengajuan_kategori_dokumen (
    id_kategori INT AUTO_INCREMENT PRIMARY KEY,
    folder_type VARCHAR(50) NOT NULL,
    category_name VARCHAR(100) NOT NULL,
    is_system TINYINT(1) NOT NULL DEFAULT 1,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    sort_order INT NOT NULL DEFAULT 0,
    created_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_pkd_folder_cat (folder_type, category_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO pengajuan_kategori_dokumen (folder_type, category_name, is_system, sort_order) VALUES
('MASTER', 'MASTER Excel', 1, 1),
('IDENTITAS_NASABAH', 'KTP', 1, 1),
('IDENTITAS_NASABAH', 'KK', 1, 2),
('IDENTITAS_NASABAH', 'NPWP', 1, 3),
('IDENTITAS_NASABAH', 'Identitas lainnya', 1, 4),
('AGUNAN', 'BPKB', 1, 1),
('AGUNAN', 'STNK', 1, 2),
('AGUNAN', 'Foto kendaraan depan', 1, 3),
('AGUNAN', 'Foto kendaraan belakang', 1, 4),
('AGUNAN', 'Foto kendaraan samping', 1, 5),
('AGUNAN', 'Foto nomor rangka dan mesin', 1, 6),
('AGUNAN', 'Dokumen kepemilikan', 1, 7),
('SURVEY', 'Foto rumah', 1, 1),
('SURVEY', 'Foto usaha', 1, 2),
('SURVEY', 'Foto lokasi', 1, 3),
('SURVEY', 'Foto lingkungan', 1, 4),
('DOKUMEN_PENDUKUNG', 'PDF', 1, 1),
('DOKUMEN_PENDUKUNG', 'Word', 1, 2),
('DOKUMEN_PENDUKUNG', 'Excel tambahan', 1, 3),
('DOKUMEN_PENDUKUNG', 'Dokumen lainnya', 1, 4),
('HASIL_PENGESAHAN', 'Dokumen Pengesahan', 1, 1);

CREATE TABLE IF NOT EXISTS pengajuan_dokumen (
    id_dokumen INT AUTO_INCREMENT PRIMARY KEY,
    id_pengajuan INT NOT NULL,
    document_group_id VARCHAR(64) NOT NULL,
    version_number INT NOT NULL DEFAULT 1,
    is_latest TINYINT(1) NOT NULL DEFAULT 1,
    folder_type VARCHAR(50) NOT NULL,
    category_name VARCHAR(100) NOT NULL,
    original_filename VARCHAR(255) NOT NULL,
    relative_path VARCHAR(500) NULL,
    stored_filename VARCHAR(255) NOT NULL,
    storage_rel_path VARCHAR(500) NOT NULL,
    mime_type VARCHAR(120) NOT NULL,
    file_ext VARCHAR(20) NOT NULL,
    file_size BIGINT NOT NULL DEFAULT 0,
    checksum_sha256 CHAR(64) NOT NULL,
    keterangan VARCHAR(500) NULL,
    linked_section VARCHAR(50) NULL,
    ocr_text MEDIUMTEXT NULL,
    ocr_updated_at DATETIME NULL,
    revision_status ENUM('NONE','NEED_REVISION','FIXED') NOT NULL DEFAULT 'NONE',
    revision_note VARCHAR(500) NULL,
    revision_requested_by INT NULL,
    revision_requested_at DATETIME NULL,
    uploaded_by INT NOT NULL,
    is_deleted TINYINT(1) NOT NULL DEFAULT 0,
    deleted_by INT NULL,
    deleted_at DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_pd_pengajuan (id_pengajuan, folder_type, is_latest, is_deleted),
    INDEX idx_pd_group (document_group_id, version_number),
    FOREIGN KEY (id_pengajuan) REFERENCES pengajuan_kredit(id_pengajuan) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pengajuan_dokumen_audit (
    id_audit INT AUTO_INCREMENT PRIMARY KEY,
    id_pengajuan INT NOT NULL,
    id_dokumen INT NULL,
    document_group_id VARCHAR(64) NULL,
    action_type VARCHAR(50) NOT NULL,
    detail TEXT NULL,
    actor_id INT NOT NULL,
    actor_role VARCHAR(50) NULL,
    ip_address VARCHAR(45) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_pda_pengajuan (id_pengajuan, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
