# Absen Magang – PT Bliss Group

Sistem absensi (foto + rekap) dan tugas (isi tugas + kumpul jawaban) untuk 2 jenis pengguna:

| Halaman | Untuk | Alamat |
|---|---|---|
| `index.html` | Peserta magang | http://localhost/absen/ |
| `admin.html` | Pengelola / pembimbing | http://localhost/absen/admin.html |

## Cara pasang (XAMPP)

1. Salin folder `absen` ke `C:\xampp\htdocs\absen\`.
2. Nyalakan **Apache** dan **MySQL** di XAMPP Control Panel.
3. Buka phpMyAdmin → tab **SQL**:
   - **Install baru:** jalankan isi `database.sql`.
   - **Sudah pernah import versi sebelumnya:** klik database `absen_magang`, lalu import `update_db.sql` (data lama tetap aman, aman dijalankan berulang kali).
4. Akun sudah tersedia (tidak ada pendaftaran mandiri):

| Peran | Nama | Username | Sandi |
|---|---|---|---|
| Pengelola | Pembimbing Magang | `admin` | `admin123` |
| Murid 1 | Andi Pratama | `andi` | `andi123` |
| Murid 2 | Siti Rahmawati | `siti` | `siti123` |

5. Setelah login pertama, **ganti sandi** masing-masing lewat menu *Akun*. Nama/sekolah murid bisa diubah pengelola di menu *Peserta*, dan kalau murid lupa sandi, pengelola bisa menekan **Reset sandi**.

## Fitur

**Peserta (tampilan HP)**
- Absen masuk / pulang dengan selfie: satu tombol, kamera terbuka langsung, foto bisa diulang sebelum dikirim. Di foto otomatis tertulis tanggal, jam, dan nama.
- Jam yang dipakai adalah jam server, jadi jam HP yang diubah tidak berpengaruh. Status tepat waktu / terlambat / pulang awal muncul otomatis.
- Tugas: daftar tugas & pengumuman, filter, hitung mundur batas waktu, unduh lampiran soal, kumpul jawaban (teks dan/atau file, bisa seret-lepas, ada progress upload), perbarui jawaban selama belum dinilai, lihat nilai + komentar pembimbing.
- Riwayat: ringkasan bulan ini (hadir, tepat, terlambat, tidak hadir, % kehadiran).
- Ganti kata sandi.

**Absen hanya di kantor (GPS)**
- Sebelum kamera terbuka, HP peserta mengecek lokasinya. Kalau di luar radius kantor, absen ditolak dan peserta melihat jaraknya ke kantor, plus tombol petunjuk arah.
- Server mengecek ulang lokasi yang dikirim HP, jadi tidak bisa diakali dengan memanggil API langsung. Jarak setiap absen tercatat dan bisa dilihat pengelola, termasuk titiknya di Google Maps.
- Lokasi kantor, radius, dan sakelar "Wajib absen di kantor" diatur di menu **Pengaturan**.

**Izin & sakit**
- Peserta mengajukan izin atau sakit dari HP (bisa dengan foto surat). Pengelola menyetujui atau menolak di menu **Izin & sakit**, dengan catatan.
- Hari yang disetujui tercatat sebagai izin/sakit di rekap, bukan tidak hadir.

**Hari libur**: tanggal merah dan cuti bersama ditambahkan di menu Pengaturan, dan tidak dihitung sebagai tidak hadir.

**Pengelola (desktop & HP)**
- *Hari ini*: siapa saja yang sudah hadir, terlambat, belum absen, sudah pulang, lengkap dengan foto (klik untuk memperbesar). Bisa pilih tanggal lain.
- *Rekap absen*: per peserta per periode (bulan ini / bulan lalu / minggu ini / bebas), dengan % kehadiran dan detail harian berikut foto. Bisa diunduh sebagai CSV (dibuka di Excel), dalam bentuk ringkasan atau data harian.
- *Tugas & info*: buat/edit/hapus tugas atau pengumuman, dengan lampiran soal dan tombol cepat untuk batas waktu. Lihat jawaban per peserta, filter "perlu dinilai", lalu beri nilai 0–100 + komentar.
- *Peserta*: tambah peserta baru, aktif/nonaktifkan, edit nama/sekolah, reset sandi (memberi sandi sementara).


## Pengaturan
Jam kerja, hari kerja, lokasi kantor, radius, dan hari libur diatur dari menu **Pengaturan** di halaman pengelola. Yang masih di `api.php` hanya batas ukuran dan jenis file (`MAKS_FILE`, `EKSTENSI_OK`).

## Catatan
- **GPS hanya bisa dibaca di alamat HTTPS** (atau `localhost`). Kalau aplikasi dibuka dari HP lewat `http://192.168.x.x`, lokasi tidak terbaca dan absen akan ditolak selama "Wajib absen di kantor" menyala. Untuk uji coba di WiFi kantor, matikan dulu sakelar itu. Untuk pemakaian sungguhan, pasang di hosting yang sudah HTTPS.
- Lokasi dari HP bisa dipalsukan dengan aplikasi fake GPS. Foto selfie dan jarak yang tercatat tetap jadi bukti tambahan untuk pembimbing.
- Folder `fonts/` berisi font Plus Jakarta Sans (lisensi OFL) supaya tampilan tetap sama walau komputer tidak tersambung internet. Ikut disalin, jangan dihapus.
- Halaman peserta dibuat khusus tampilan HP. Kalau dibuka di laptop, tampil sebagai kolom selebar HP di tengah layar.
- Semua file (foto, jawaban, lampiran) disimpan di `uploads/`. Akses langsungnya diblokir lewat `.htaccess`, jadi file hanya bisa dibuka melalui `api.php` setelah login. Peserta hanya bisa melihat filenya sendiri.
- **Kamera di HP** butuh HTTPS (atau `localhost`). Kalau dibuka lewat `http://192.168.x.x`, aplikasi otomatis memakai kamera bawaan HP sebagai gantinya. Untuk pemakaian sungguhan, pasang HTTPS.
- Hari libur nasional belum dikecualikan dari hitungan "tidak hadir".
