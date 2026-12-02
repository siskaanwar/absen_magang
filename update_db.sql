-- Untuk database yang SUDAH ADA (sudah pernah import database.sql versi mana pun).
-- phpMyAdmin → klik database absen_magang → tab Import → pilih file ini → Import. Aman dijalankan berulang kali.
USE absen_magang;

CREATE TABLE IF NOT EXISTS admin (
  id INT AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(30) NOT NULL UNIQUE,
  nama VARCHAR(100) NOT NULL,
  sandi_hash VARCHAR(255) NOT NULL
);
INSERT IGNORE INTO admin (username, nama, sandi_hash) VALUES
('admin', 'Pembimbing Magang', '$2y$10$koERDxdvrUkc/F7bSOKAsOJViZaG4yulVpy5aKT8iBHwm5.AEGLly');  -- sandi: admin123

ALTER TABLE peserta ADD COLUMN IF NOT EXISTS terdaftar DATETIME DEFAULT CURRENT_TIMESTAMP;

-- 2 akun murid siap pakai (dilewati kalau username sudah ada): andi / andi123, siti / siti123
INSERT IGNORE INTO peserta (username, nama, sekolah, pin_hash) VALUES
('andi', 'Andi Pratama',   'SMKN 1 Jakarta', '$2y$10$rH06Tes7EfMj.xx5VinCy.Cd9wvEGkPYJ2Cf7GqzzIYpnSZ2HLCay'),
('siti', 'Siti Rahmawati', 'SMKN 1 Jakarta', '$2y$10$00z3.SXWpJJbYmC1cHum5e0Viq/ZHFmWbjskK5vw1YPrVgaHyuSVG');

ALTER TABLE posting
  ADD COLUMN IF NOT EXISTS lampiran VARCHAR(200) NULL,
  ADD COLUMN IF NOT EXISTS lampiran_asli VARCHAR(200) NULL;

ALTER TABLE pengumpulan
  ADD COLUMN IF NOT EXISTS file_asli VARCHAR(200) NULL,
  ADD COLUMN IF NOT EXISTS nilai TINYINT UNSIGNED NULL,
  ADD COLUMN IF NOT EXISTS komentar TEXT NULL,
  ADD COLUMN IF NOT EXISTS dinilai DATETIME NULL,
  ADD UNIQUE KEY IF NOT EXISTS satu_kumpul (peserta_id, posting_id);

-- Peserta lama: anggap mulai magang sejak absen pertamanya (dipakai untuk menghitung "tidak hadir" di rekap)
UPDATE peserta p SET terdaftar = COALESCE((SELECT MIN(a.tanggal) FROM absen a WHERE a.peserta_id = p.id), terdaftar);

-- ===== FITUR: lokasi kantor, izin/sakit, hari libur =====
CREATE TABLE IF NOT EXISTS pengaturan (     -- diatur pengelola lewat menu Pengaturan
  kunci VARCHAR(40) PRIMARY KEY,
  nilai VARCHAR(255) NOT NULL
);
INSERT IGNORE INTO pengaturan (kunci, nilai) VALUES
('kantor_nama', 'PT Bliss Group'), ('kantor_lat', ''), ('kantor_lng', ''), ('radius', '100'),
('wajib_lokasi', '1'), ('jam_masuk', '09:00'), ('jam_pulang', '16:00'), ('hari_kerja', '1,2,3,4,5');

CREATE TABLE IF NOT EXISTS libur (
  tanggal DATE PRIMARY KEY,
  keterangan VARCHAR(120) NOT NULL
);

CREATE TABLE IF NOT EXISTS izin (
  id INT AUTO_INCREMENT PRIMARY KEY,
  peserta_id INT NOT NULL,
  jenis ENUM('izin','sakit') NOT NULL,
  mulai DATE NOT NULL, selesai DATE NOT NULL,
  alasan TEXT NOT NULL,
  file VARCHAR(200) NULL, file_asli VARCHAR(200) NULL,   -- foto surat dokter / surat izin
  status ENUM('menunggu','disetujui','ditolak') DEFAULT 'menunggu',
  catatan TEXT NULL,                                      -- catatan pembimbing
  dibuat DATETIME DEFAULT CURRENT_TIMESTAMP, diputus DATETIME NULL,
  FOREIGN KEY (peserta_id) REFERENCES peserta(id)
);

-- lokasi saat absen (lintang, bujur, jarak ke kantor dalam meter)
ALTER TABLE absen
  ADD COLUMN IF NOT EXISTS lat_masuk DECIMAL(10,7) NULL, ADD COLUMN IF NOT EXISTS lng_masuk DECIMAL(10,7) NULL,
  ADD COLUMN IF NOT EXISTS jarak_masuk INT NULL,
  ADD COLUMN IF NOT EXISTS lat_pulang DECIMAL(10,7) NULL, ADD COLUMN IF NOT EXISTS lng_pulang DECIMAL(10,7) NULL,
  ADD COLUMN IF NOT EXISTS jarak_pulang INT NULL;
