-- INSTALL BARU. Kalau database lama sudah terisi data, jalankan update_db.sql saja.
CREATE DATABASE IF NOT EXISTS absen_magang CHARACTER SET utf8mb4;
USE absen_magang;

CREATE TABLE admin (                       -- pengelola / pembimbing magang
  id INT AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(30) NOT NULL UNIQUE,
  nama VARCHAR(100) NOT NULL,
  sandi_hash VARCHAR(255) NOT NULL
);

CREATE TABLE peserta (
  id INT AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(30) NOT NULL UNIQUE,
  nama VARCHAR(100) NOT NULL,
  sekolah VARCHAR(100),
  pin_hash VARCHAR(255) NOT NULL,          -- password_hash(), jangan simpan sandi asli
  aktif TINYINT(1) DEFAULT 1,
  terdaftar DATETIME DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE absen (
  id INT AUTO_INCREMENT PRIMARY KEY,
  peserta_id INT NOT NULL,
  tanggal DATE NOT NULL,
  jam_masuk TIME, foto_masuk VARCHAR(150), status_masuk ENUM('tepat','terlambat'),
  jam_pulang TIME, foto_pulang VARCHAR(150), status_pulang ENUM('normal','awal'),
  UNIQUE KEY satu_hari (peserta_id, tanggal),
  FOREIGN KEY (peserta_id) REFERENCES peserta(id)
);

CREATE TABLE posting (                     -- pengumuman & tugas
  id INT AUTO_INCREMENT PRIMARY KEY,
  judul VARCHAR(150) NOT NULL, isi TEXT,
  batas DATETIME NULL,                     -- NULL = pengumuman biasa, terisi = tugas
  lampiran VARCHAR(200) NULL,              -- nama file tersimpan
  lampiran_asli VARCHAR(200) NULL,         -- nama file aslinya (untuk diunduh)
  dibuat DATETIME DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE pengumpulan (
  id INT AUTO_INCREMENT PRIMARY KEY,
  peserta_id INT NOT NULL, posting_id INT NOT NULL,
  catatan TEXT, file VARCHAR(200), file_asli VARCHAR(200),
  waktu DATETIME DEFAULT CURRENT_TIMESTAMP, terlambat TINYINT(1) DEFAULT 0,
  nilai TINYINT UNSIGNED NULL, komentar TEXT NULL, dinilai DATETIME NULL,
  UNIQUE KEY satu_kumpul (peserta_id, posting_id),
  FOREIGN KEY (peserta_id) REFERENCES peserta(id),
  FOREIGN KEY (posting_id) REFERENCES posting(id) ON DELETE CASCADE
);

-- ===== AKUN SIAP PAKAI (ganti sandi lewat menu "Akun" setelah login pertama) =====
-- Pengelola : admin / admin123
INSERT INTO admin (username, nama, sandi_hash) VALUES
('admin', 'Pembimbing Magang', '$2y$10$koERDxdvrUkc/F7bSOKAsOJViZaG4yulVpy5aKT8iBHwm5.AEGLly');

-- Murid 1   : andi  / andi123
-- Murid 2   : siti  / siti123
INSERT INTO peserta (username, nama, sekolah, pin_hash) VALUES
('andi', 'Andi Pratama',   'SMKN 1 Jakarta', '$2y$10$rH06Tes7EfMj.xx5VinCy.Cd9wvEGkPYJ2Cf7GqzzIYpnSZ2HLCay'),
('siti', 'Siti Rahmawati', 'SMKN 1 Jakarta', '$2y$10$00z3.SXWpJJbYmC1cHum5e0Viq/ZHFmWbjskK5vw1YPrVgaHyuSVG');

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
