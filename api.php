<?php
// Taruh folder ini di C:\xampp\htdocs\absen\  lalu buka:
//   http://localhost/absen/          → halaman peserta magang
//   http://localhost/absen/admin.html → halaman pengelola
// Jam kerja, lokasi kantor, radius, dan hari libur diatur dari menu "Pengaturan" di halaman pengelola.
session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax']);
session_start();
date_default_timezone_set('Asia/Jakarta');
header('Content-Type: application/json; charset=utf-8');

const MAKS_FILE    = 10 * 1024 * 1024; // 10 MB per file
const EKSTENSI_OK  = ['pdf','doc','docx','xls','xlsx','ppt','pptx','txt','jpg','jpeg','png','zip','rar'];
const EKSTENSI_IZIN = ['jpg','jpeg','png','pdf'];
const AKURASI_MAKS = 300;               // meter; GPS lebih kasar dari ini ditolak
const MAKS_IZIN_HARI = 30;
// nilai bawaan pengaturan (dipakai kalau belum diubah dari menu Pengaturan)
const BAWAAN = ['kantor_nama' => 'PT Bliss Group', 'kantor_lat' => '', 'kantor_lng' => '', 'radius' => '100',
                'wajib_lokasi' => '1', 'jam_masuk' => '09:00', 'jam_pulang' => '16:00', 'hari_kerja' => '1,2,3,4,5'];

// error apa pun dikirim sebagai JSON agar tampilan bisa menampilkan pesan yang jelas
set_exception_handler(function ($e) {
  error_log($e);
  http_response_code(500);
  $kode = $e instanceof mysqli_sql_exception ? $e->getCode() : 0;
  echo json_encode(['error' => $kode === 2002 ? 'Database tidak aktif. Nyalakan MySQL di XAMPP Control Panel.'
    : ($kode === 1146 || $kode === 1054 ? 'Database belum diperbarui. Import file update_db.sql di phpMyAdmin.' : 'Terjadi kesalahan di server')]);
});
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

// file melebihi post_max_size di php.ini → PHP mengosongkan $_POST, beri pesan jelas
if (empty($_POST) && empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0
    && stripos($_SERVER['CONTENT_TYPE'] ?? '', 'multipart/') === 0) {
  http_response_code(400); echo json_encode(['error' => 'File terlalu besar untuk server']); exit;
}

$db = new mysqli('localhost', 'root', '', 'absen_magang');   // default XAMPP
$db->set_charset('utf8mb4');
$db->query("SET time_zone = '+07:00'");

$HARI_INI = date('Y-m-d');   // tanggal SERVER PHP (bukan jam HP / jam MySQL)
$UP = __DIR__ . '/uploads';

/* ---------- helper ---------- */
function out($data, $code = 200) { http_response_code($code); echo json_encode($data); exit; }
function body() {
  if (!empty($_POST)) return $_POST;                         // form multipart (upload file)
  return json_decode(file_get_contents('php://input'), true) ?? [];
}
function perlu_login() { if (empty($_SESSION['uid'])) out(['error' => 'Belum login'], 401); return (int)$_SESSION['uid']; }
function perlu_admin() { if (empty($_SESSION['aid'])) out(['error' => 'Khusus pengelola'], 401); return (int)$_SESSION['aid']; }
function q($sql, $types = '', ...$args) {                    // prepared statement singkat
  global $db; $st = $db->prepare($sql);
  if ($types !== '') $st->bind_param($types, ...$args);
  $st->execute(); return $st;
}
function rows($sql, $types = '', ...$args) { $r = q($sql, $types, ...$args)->get_result(); return $r ? $r->fetch_all(MYSQLI_ASSOC) : []; }
function row($sql, $types = '', ...$args)  { $r = rows($sql, $types, ...$args); return $r[0] ?? null; }
function tgl($s, $default) { return preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$s) && strtotime($s) ? $s : $default; }
function tambah_hari($t, $n) { return date('Y-m-d', strtotime("$t $n day")); }

/* ---------- pengaturan ---------- */
function setelan() {
  static $s = null; if ($s !== null) return $s;
  $s = BAWAAN;
  foreach (rows('SELECT kunci, nilai FROM pengaturan') as $r) $s[$r['kunci']] = $r['nilai'];
  return $s;
}
function jam_masuk()  { return setelan()['jam_masuk'] . ':00'; }
function jam_pulang() { return setelan()['jam_pulang'] . ':00'; }
function hari_kerja_list() { return array_values(array_filter(array_map('intval', explode(',', setelan()['hari_kerja'])))); }
function kantor_siap() { $s = setelan(); return is_numeric($s['kantor_lat']) && is_numeric($s['kantor_lng']); }
function info_lokasi() {
  $s = setelan(); $siap = kantor_siap();
  return ['siap' => $siap, 'wajib' => $siap && $s['wajib_lokasi'] === '1', 'nama' => $s['kantor_nama'],
          'lat' => $siap ? (float)$s['kantor_lat'] : null, 'lng' => $siap ? (float)$s['kantor_lng'] : null, 'radius' => (int)$s['radius']];
}

/* ---------- lokasi ---------- */
function jarak_m($lat1, $lng1, $lat2, $lng2) {             // rumus haversine, hasil dalam meter
  $r = 6371000; $p1 = deg2rad($lat1); $p2 = deg2rad($lat2);
  $dp = deg2rad($lat2 - $lat1); $dl = deg2rad($lng2 - $lng1);
  $a = sin($dp / 2) ** 2 + cos($p1) * cos($p2) * sin($dl / 2) ** 2;
  return 2 * $r * asin(min(1, sqrt($a)));
}
function teks_jarak($m) { return $m >= 1000 ? str_replace('.', ',', round($m / 1000, 1)) . ' km' : round($m) . ' m'; }
// cek posisi HP terhadap kantor; kembalikan [lat, lng, jarak] atau hentikan dengan pesan yang jelas
function cek_lokasi($b) {
  $s = setelan(); $L = info_lokasi();
  $lat = $b['lat'] ?? null; $lng = $b['lng'] ?? null; $akr = is_numeric($b['akurasi'] ?? null) ? (float)$b['akurasi'] : 9999;
  $punya = is_numeric($lat) && is_numeric($lng) && abs($lat) <= 90 && abs($lng) <= 180;
  if (!$L['siap']) return $punya ? [(float)$lat, (float)$lng, null] : [null, null, null];
  $j = $punya ? (int)round(jarak_m($lat, $lng, $L['lat'], $L['lng'])) : null;
  if ($L['wajib']) {
    if (!$punya) out(['error' => 'Lokasi HP tidak terbaca. Nyalakan GPS dan izinkan akses lokasi untuk halaman ini.', 'kode' => 'lokasi'], 403);
    if ($akr > AKURASI_MAKS) out(['error' => 'Sinyal GPS masih lemah (selisih sekitar ' . round($akr) . ' m). Tunggu sebentar di dekat jendela, lalu coba lagi.', 'kode' => 'akurasi'], 403);
    if ($j - min($akr, 50) > $L['radius'])
      out(['error' => 'Kamu berada sekitar ' . teks_jarak($j) . " dari {$L['nama']}. Absen hanya bisa dilakukan dalam radius {$L['radius']} m dari kantor.", 'kode' => 'jauh', 'jarak' => $j], 403);
  }
  return [(float)$lat, (float)$lng, $j];
}

/* ---------- file ---------- */
function siapkan_folder($sub) {
  global $UP;
  if (!is_dir("$UP/$sub")) mkdir("$UP/$sub", 0777, true);
  // blokir akses langsung; file hanya bisa diambil lewat api.php?aksi=file (cek login)
  if (!file_exists("$UP/.htaccess")) file_put_contents("$UP/.htaccess", "Require all denied\n");
  return "$UP/$sub";
}
function simpan_foto($dataUrl, $prefix) {
  if (!preg_match('#^data:image/jpeg;base64,#', (string)$dataUrl)) out(['error' => 'Foto tidak valid'], 400);
  $bin = base64_decode(substr($dataUrl, strpos($dataUrl, ',') + 1));
  if (!$bin || strlen($bin) > 500000) out(['error' => 'Foto terlalu besar'], 400);
  $nama = $prefix . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '.jpg';
  file_put_contents(siapkan_folder('foto') . "/$nama", $bin);
  return $nama;
}
// upload file dari <input type=file name=$field>; kembalikan [nama_simpan, nama_asli] atau null jika tidak ada file
function simpan_upload($field, $sub, $prefix, $boleh = EKSTENSI_OK) {
  if (empty($_FILES[$field]) || $_FILES[$field]['error'] === UPLOAD_ERR_NO_FILE) return null;
  $f = $_FILES[$field];
  if ($f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE || $f['size'] > MAKS_FILE)
    out(['error' => 'File terlalu besar (maks. ' . (MAKS_FILE >> 20) . ' MB)'], 400);
  if ($f['error'] !== UPLOAD_ERR_OK) out(['error' => 'Upload gagal, coba lagi'], 400);
  $asli = mb_substr(basename($f['name']), 0, 150);
  $ext = strtolower(pathinfo($asli, PATHINFO_EXTENSION));
  if (!in_array($ext, $boleh, true)) out(['error' => 'Jenis file tidak diizinkan. Boleh: ' . implode(', ', $boleh)], 400);
  $nama = $prefix . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . ".$ext";
  if (!move_uploaded_file($f['tmp_name'], siapkan_folder($sub) . "/$nama")) out(['error' => 'Gagal menyimpan file'], 500);
  return [$nama, $asli];
}
function hapus_file($sub, $nama) { global $UP; if ($nama && preg_match('/^[\w.-]+$/', $nama) && is_file("$UP/$sub/$nama")) unlink("$UP/$sub/$nama"); }

/* ---------- libur & izin ---------- */
function libur_set($dari, $sampai) {
  $s = []; foreach (rows('SELECT tanggal, keterangan FROM libur WHERE tanggal BETWEEN ? AND ?', 'ss', $dari, $sampai) as $r) $s[$r['tanggal']] = $r['keterangan'];
  return $s;
}
// izin yang DISETUJUI → [peserta_id][tanggal] = 'izin'|'sakit'
function izin_map($dari, $sampai) {
  $m = [];
  foreach (rows("SELECT peserta_id, jenis, mulai, selesai FROM izin WHERE status='disetujui' AND mulai <= ? AND selesai >= ?", 'ss', $sampai, $dari) as $r)
    for ($d = max($r['mulai'], $dari); $d <= min($r['selesai'], $sampai); $d = tambah_hari($d, 1)) $m[$r['peserta_id']][$d] = $r['jenis'];
  return $m;
}

// ringkasan absen per peserta dalam rentang tanggal
function rekap($dari, $sampai) {
  global $HARI_INI;
  $akhir = min($sampai, $HARI_INI);                       // hari yang belum terjadi tidak dihitung
  $hk = hari_kerja_list(); $lib = libur_set($dari, $sampai); $izin = izin_map($dari, $sampai);
  $peserta = rows('SELECT id, nama, sekolah, username, DATE(terdaftar) daftar FROM peserta WHERE aktif=1 ORDER BY nama');
  $agg = []; $ada = [];
  foreach (rows("SELECT peserta_id, COUNT(*) hadir, SUM(status_masuk='tepat') tepat, SUM(status_masuk='terlambat') terlambat,
                 SUM(status_pulang='awal') pulang_awal, SUM(jam_pulang IS NULL AND tanggal < ?) lupa_pulang
                 FROM absen WHERE tanggal BETWEEN ? AND ? GROUP BY peserta_id", 'sss', $HARI_INI, $dari, $sampai) as $a)
    $agg[$a['peserta_id']] = $a;
  foreach (rows('SELECT peserta_id, tanggal FROM absen WHERE tanggal BETWEEN ? AND ?', 'ss', $dari, $sampai) as $a) $ada[$a['peserta_id']][$a['tanggal']] = 1;
  foreach ($peserta as &$p) {
    $a = $agg[$p['id']] ?? ['hadir' => 0, 'tepat' => 0, 'terlambat' => 0, 'pulang_awal' => 0, 'lupa_pulang' => 0];
    $p += array_map('intval', array_diff_key($a, ['peserta_id' => 1]));
    $wajib = $nIzin = $nSakit = $alpa = 0;
    for ($d = max($dari, $p['daftar'] ?: $dari); $d <= $akhir; $d = tambah_hari($d, 1)) {
      if (!in_array((int)date('N', strtotime($d)), $hk, true) || isset($lib[$d])) continue;
      $absen = isset($ada[$p['id']][$d]);
      if ($d === $HARI_INI && !$absen && !isset($izin[$p['id']][$d])) continue;   // hari ini belum selesai: belum dihitung tidak hadir
      $wajib++;
      if ($absen) continue;
      $j = $izin[$p['id']][$d] ?? null;
      if ($j === 'izin') $nIzin++; elseif ($j === 'sakit') $nSakit++; else $alpa++;
    }
    $p['hari_kerja'] = $wajib; $p['izin'] = $nIzin; $p['sakit'] = $nSakit; $p['tidak_hadir'] = $alpa;
    $p['persen'] = $wajib ? (int)round(min(100, $p['hadir'] / $wajib * 100)) : null;
  }
  return $peserta;
}

$aksi = $_GET['aksi'] ?? '';
$b = body();

switch ($aksi) {

  /* ================= AKUN ================= */

  case 'login':   // peserta {username, sandi}
    $un = strtolower(trim($b['username'] ?? ''));
    $u = row('SELECT id, pin_hash FROM peserta WHERE username=? AND aktif=1', 's', $un);
    if (!$u || !password_verify((string)($b['sandi'] ?? ''), $u['pin_hash'])) out(['error' => 'Username atau kata sandi salah'], 401);
    session_regenerate_id(true); unset($_SESSION['aid']);
    $_SESSION['uid'] = $u['id'];
    out(['ok' => true]);

  case 'login_admin':  // {username, sandi}
    $un = strtolower(trim($b['username'] ?? ''));
    $a = row('SELECT id, sandi_hash FROM admin WHERE username=?', 's', $un);
    if (!$a || !password_verify((string)($b['sandi'] ?? ''), $a['sandi_hash'])) out(['error' => 'Username atau kata sandi salah'], 401);
    session_regenerate_id(true); unset($_SESSION['uid']);
    $_SESSION['aid'] = $a['id'];
    out(['ok' => true]);

  case 'logout':
    $_SESSION = []; session_destroy(); out(['ok' => true]);

  case 'ganti_sandi':  // peserta atau admin {lama, baru}
    $baru = (string)($b['baru'] ?? '');
    if (strlen($baru) < 6) out(['error' => 'Kata sandi baru minimal 6 karakter'], 400);
    if (!empty($_SESSION['aid'])) { $t = 'admin'; $kol = 'sandi_hash'; $id = (int)$_SESSION['aid']; }
    else { $t = 'peserta'; $kol = 'pin_hash'; $id = perlu_login(); }
    $r = row("SELECT $kol h FROM $t WHERE id=?", 'i', $id);
    if (!$r || !password_verify((string)($b['lama'] ?? ''), $r['h'])) out(['error' => 'Kata sandi lama salah'], 403);
    $h = password_hash($baru, PASSWORD_DEFAULT);
    q("UPDATE $t SET $kol=? WHERE id=?", 'si', $h, $id);
    out(['ok' => true]);

  /* ================= PESERTA: ABSEN ================= */

  case 'saya':    // data akun + absen hari ini + info lokasi, izin, libur, tugas
    $uid = perlu_login();
    $p = row('SELECT nama, sekolah, username FROM peserta WHERE id=?', 'i', $uid);
    $h = row('SELECT jam_masuk,status_masuk,jam_pulang,status_pulang,jarak_masuk,jarak_pulang FROM absen WHERE peserta_id=? AND tanggal=?', 'is', $uid, $HARI_INI);
    $tugas = row('SELECT COUNT(*) n FROM posting p LEFT JOIN pengumpulan k ON k.posting_id=p.id AND k.peserta_id=?
                  WHERE p.batas IS NOT NULL AND k.id IS NULL', 'i', $uid);
    $izin = row("SELECT id, jenis, status, mulai, selesai FROM izin WHERE peserta_id=? AND status<>'ditolak' AND ? BETWEEN mulai AND selesai
                 ORDER BY status='disetujui' DESC LIMIT 1", 'is', $uid, $HARI_INI);
    $lib = row('SELECT keterangan FROM libur WHERE tanggal=?', 's', $HARI_INI);
    out(['peserta' => $p, 'hari_ini' => $h, 'tanggal' => $HARI_INI, 'jam_server' => date('H:i:s'),
         'jam_masuk' => jam_masuk(), 'jam_pulang' => jam_pulang(), 'tugas_belum' => (int)$tugas['n'],
         'lokasi' => info_lokasi(), 'izin_hari_ini' => $izin, 'libur' => $lib['keterangan'] ?? null,
         'hari_kerja' => in_array((int)date('N'), hari_kerja_list(), true)]);

  case 'masuk':   // {foto, lat, lng, akurasi}
    $uid = perlu_login();
    if (row('SELECT id FROM absen WHERE peserta_id=? AND tanggal=?', 'is', $uid, $HARI_INI)) out(['error' => 'Kamu sudah absen masuk hari ini'], 409);
    [$lat, $lng, $jarak] = cek_lokasi($b);                // ditolak di sini kalau di luar kantor
    $jam = date('H:i:s');                                 // waktu SERVER, bukan jam HP
    $status = $jam <= jam_masuk() ? 'tepat' : 'terlambat';
    $foto = simpan_foto($b['foto'] ?? '', "in_$uid");
    try { q('INSERT INTO absen (peserta_id,tanggal,jam_masuk,foto_masuk,status_masuk,lat_masuk,lng_masuk,jarak_masuk) VALUES (?,?,?,?,?,?,?,?)',
            'issssddi', $uid, $HARI_INI, $jam, $foto, $status, $lat, $lng, $jarak); }
    catch (mysqli_sql_exception $e) { hapus_file('foto', $foto); if ($e->getCode() === 1062) out(['error' => 'Kamu sudah absen masuk hari ini'], 409); throw $e; }
    out(['ok' => true, 'jam' => $jam, 'status' => $status, 'jarak' => $jarak]);

  case 'pulang':  // {foto, lat, lng, akurasi}
    $uid = perlu_login();
    if (!row('SELECT id FROM absen WHERE peserta_id=? AND tanggal=? AND jam_pulang IS NULL', 'is', $uid, $HARI_INI))
      out(['error' => 'Belum absen masuk, atau sudah absen pulang'], 409);
    [$lat, $lng, $jarak] = cek_lokasi($b);
    $jam = date('H:i:s');
    $status = $jam < jam_pulang() ? 'awal' : 'normal';
    $foto = simpan_foto($b['foto'] ?? '', "out_$uid");
    $st = q('UPDATE absen SET jam_pulang=?, foto_pulang=?, status_pulang=?, lat_pulang=?, lng_pulang=?, jarak_pulang=?
             WHERE peserta_id=? AND tanggal=? AND jam_pulang IS NULL', 'sssddiis', $jam, $foto, $status, $lat, $lng, $jarak, $uid, $HARI_INI);
    if ($st->affected_rows < 1) { hapus_file('foto', $foto); out(['error' => 'Belum absen masuk, atau sudah absen pulang'], 409); }
    out(['ok' => true, 'jam' => $jam, 'status' => $status, 'jarak' => $jarak]);

  case 'riwayat':  // data untuk kalender: absen, libur, izin
    $uid = perlu_login();
    $mulai = row('SELECT DATE(terdaftar) d FROM peserta WHERE id=?', 'i', $uid)['d'];
    out(['list' => rows('SELECT tanggal,jam_masuk,status_masuk,jam_pulang,status_pulang FROM absen WHERE peserta_id=? ORDER BY tanggal DESC LIMIT 400', 'i', $uid),
         'libur' => libur_set(min($mulai, $HARI_INI), date('Y-m-t')), 'izin' => rows('SELECT * FROM izin WHERE peserta_id=? ORDER BY dibuat DESC', 'i', $uid),
         'mulai' => $mulai, 'hari_kerja' => hari_kerja_list(), 'tanggal' => $HARI_INI]);

  /* ================= PESERTA: IZIN / SAKIT ================= */

  case 'izin_ajukan':  // multipart: jenis, mulai, selesai, alasan, file (opsional)
    $uid = perlu_login();
    $jenis = $b['jenis'] ?? ''; $alasan = trim((string)($b['alasan'] ?? ''));
    $mulai = tgl($b['mulai'] ?? '', ''); $selesai = tgl($b['selesai'] ?? '', $mulai);
    if (!in_array($jenis, ['izin', 'sakit'], true)) out(['error' => 'Pilih jenis: izin atau sakit'], 400);
    if (!$mulai) out(['error' => 'Isi tanggal mulai'], 400);
    if ($selesai < $mulai) out(['error' => 'Tanggal selesai tidak boleh sebelum tanggal mulai'], 400);
    if ($mulai < tambah_hari($HARI_INI, -7)) out(['error' => 'Izin hanya bisa diajukan paling lama 7 hari ke belakang'], 400);
    if ((strtotime($selesai) - strtotime($mulai)) / 86400 + 1 > MAKS_IZIN_HARI) out(['error' => 'Izin paling lama ' . MAKS_IZIN_HARI . ' hari sekali ajukan'], 400);
    if ($alasan === '' || mb_strlen($alasan) > 1000) out(['error' => 'Tulis alasannya (maks. 1000 karakter)'], 400);
    if (row("SELECT id FROM izin WHERE peserta_id=? AND status<>'ditolak' AND mulai<=? AND selesai>=?", 'iss', $uid, $selesai, $mulai))
      out(['error' => 'Sudah ada pengajuan izin di tanggal itu'], 409);
    if ($mulai === $selesai && row('SELECT id FROM absen WHERE peserta_id=? AND tanggal=?', 'is', $uid, $mulai))
      out(['error' => 'Kamu sudah absen di tanggal itu'], 409);
    $file = simpan_upload('file', 'izin', "iz_u{$uid}", EKSTENSI_IZIN);
    [$fn, $fa] = $file ?: [null, null];
    q('INSERT INTO izin (peserta_id,jenis,mulai,selesai,alasan,file,file_asli) VALUES (?,?,?,?,?,?,?)', 'issssss', $uid, $jenis, $mulai, $selesai, $alasan, $fn, $fa);
    out(['ok' => true]);

  case 'izin_batal':  // {id} — hanya yang masih menunggu
    $uid = perlu_login();
    $r = row("SELECT id, file FROM izin WHERE id=? AND peserta_id=? AND status='menunggu'", 'ii', (int)($b['id'] ?? 0), $uid);
    if (!$r) out(['error' => 'Pengajuan tidak ditemukan atau sudah diputuskan'], 404);
    q('DELETE FROM izin WHERE id=?', 'i', $r['id']); hapus_file('izin', $r['file']);
    out(['ok' => true]);

  /* ================= PESERTA: TUGAS ================= */

  case 'tugas':   // semua pengumuman & tugas + status pengumpulan saya
    $uid = perlu_login();
    out(rows('SELECT p.id, p.judul, p.isi, p.batas, p.lampiran, p.lampiran_asli, p.dibuat,
                     k.id kumpul_id, k.catatan, k.file, k.file_asli, k.waktu, k.terlambat, k.nilai, k.komentar
              FROM posting p LEFT JOIN pengumpulan k ON k.posting_id=p.id AND k.peserta_id=?
              ORDER BY (p.batas IS NOT NULL AND k.id IS NULL) DESC, p.dibuat DESC', 'i', $uid));

  case 'kumpul':  // multipart: posting_id, catatan, file (opsional jika catatan terisi)
    $uid = perlu_login();
    $pid = (int)($b['posting_id'] ?? 0);
    $p = row('SELECT id, batas FROM posting WHERE id=? AND batas IS NOT NULL', 'i', $pid);
    if (!$p) out(['error' => 'Tugas tidak ditemukan'], 404);
    $lama = row('SELECT id, file, nilai FROM pengumpulan WHERE peserta_id=? AND posting_id=?', 'ii', $uid, $pid);
    if ($lama && $lama['nilai'] !== null) out(['error' => 'Tugas sudah dinilai, tidak bisa diubah lagi'], 409);
    $catatan = trim((string)($b['catatan'] ?? ''));
    $file = simpan_upload('file', 'tugas', "t{$pid}_u{$uid}");
    if ($catatan === '' && !$file && !($lama && $lama['file'])) out(['error' => 'Isi jawaban atau lampirkan file'], 400);
    $now = date('Y-m-d H:i:s');
    $telat = $now > $p['batas'] ? 1 : 0;
    if ($lama) {
      if ($file) { hapus_file('tugas', $lama['file']);
        q('UPDATE pengumpulan SET catatan=?, file=?, file_asli=?, waktu=?, terlambat=? WHERE id=?', 'ssssii', $catatan, $file[0], $file[1], $now, $telat, $lama['id']); }
      else q('UPDATE pengumpulan SET catatan=?, waktu=?, terlambat=? WHERE id=?', 'ssii', $catatan, $now, $telat, $lama['id']);
    } else {
      [$fn, $fa] = $file ?: [null, null];
      q('INSERT INTO pengumpulan (peserta_id,posting_id,catatan,file,file_asli,waktu,terlambat) VALUES (?,?,?,?,?,?,?)',
        'iissssi', $uid, $pid, $catatan, $fn, $fa, $now, $telat);
    }
    out(['ok' => true, 'terlambat' => $telat]);

  /* ================= FILE — selalu lewat cek login ================= */

  case 'file':    // GET ?aksi=file&jenis=foto|tugas|lampiran|izin&f=nama
    $jenis = $_GET['jenis'] ?? ''; $f = basename((string)($_GET['f'] ?? ''));
    $admin = !empty($_SESSION['aid']); $uid = (int)($_SESSION['uid'] ?? 0);
    if (!$admin && !$uid) out(['error' => 'Belum login'], 401);
    if (!preg_match('/^[\w.-]+$/', $f)) out(['error' => 'Nama file tidak valid'], 400);
    $unduh = null;
    if ($jenis === 'foto') {
      if (!$admin && !preg_match("/^(in|out)_{$uid}_/", $f)) out(['error' => 'Tidak boleh'], 403);
    } elseif ($jenis === 'tugas' || $jenis === 'izin') {
      $r = row($jenis === 'tugas' ? 'SELECT peserta_id, file_asli FROM pengumpulan WHERE file=?' : 'SELECT peserta_id, file_asli FROM izin WHERE file=?', 's', $f);
      if (!$r || (!$admin && (int)$r['peserta_id'] !== $uid)) out(['error' => 'Tidak boleh'], 403);
      $unduh = $r['file_asli'];
    } elseif ($jenis === 'lampiran') {
      $r = row('SELECT lampiran_asli FROM posting WHERE lampiran=?', 's', $f);
      if (!$r) out(['error' => 'File tidak ditemukan'], 404);
      $unduh = $r['lampiran_asli'];
    } else out(['error' => 'Jenis tidak dikenal'], 400);
    $path = "$UP/$jenis/$f";
    if (!is_file($path)) out(['error' => 'File tidak ditemukan'], 404);
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path) ?: 'application/octet-stream';
    $inline = in_array($mime, ['image/jpeg', 'image/png', 'application/pdf'], true);
    header("Content-Type: $mime");
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=86400');
    header(($inline ? 'Content-Disposition: inline' : 'Content-Disposition: attachment') .
           "; filename*=UTF-8''" . rawurlencode($unduh ?: $f));
    header('Content-Length: ' . filesize($path));
    readfile($path); exit;

  /* ================= PENGELOLA ================= */

  case 'admin_saya':
    $aid = perlu_admin();
    out(['admin' => row('SELECT nama, username FROM admin WHERE id=?', 'i', $aid), 'tanggal' => $HARI_INI,
         'jam_server' => date('H:i:s'), 'jam_masuk' => jam_masuk(), 'jam_pulang' => jam_pulang(),
         'setelan' => setelan(), 'lokasi' => info_lokasi(),
         'izin_menunggu' => (int)row("SELECT COUNT(*) n FROM izin WHERE status='menunggu'")['n']]);

  case 'dashboard':  // absen pada ?tanggal= (bawaan hari ini) untuk semua peserta aktif
    perlu_admin();
    $t = tgl($_GET['tanggal'] ?? '', $HARI_INI);
    $list = rows('SELECT p.id, p.nama, p.sekolah, a.jam_masuk, a.foto_masuk, a.status_masuk, a.jarak_masuk, a.lat_masuk, a.lng_masuk,
                         a.jam_pulang, a.foto_pulang, a.status_pulang, a.jarak_pulang, a.lat_pulang, a.lng_pulang
                  FROM peserta p LEFT JOIN absen a ON a.peserta_id=p.id AND a.tanggal=?
                  WHERE p.aktif=1 ORDER BY a.jam_masuk IS NULL, a.jam_masuk, p.nama', 's', $t);
    $iz = [];
    foreach (rows("SELECT peserta_id, jenis, status FROM izin WHERE status<>'ditolak' AND ? BETWEEN mulai AND selesai", 's', $t) as $r)
      if (!isset($iz[$r['peserta_id']]) || $r['status'] === 'disetujui') $iz[$r['peserta_id']] = $r;
    foreach ($list as &$x) { $x['izin_jenis'] = $iz[$x['id']]['jenis'] ?? null; $x['izin_status'] = $iz[$x['id']]['status'] ?? null; }
    unset($x);
    $tugas = rows('SELECT p.id, p.judul, p.batas, COUNT(k.id) masuk, SUM(k.nilai IS NULL AND k.id IS NOT NULL) belum_dinilai
                   FROM posting p LEFT JOIN pengumpulan k ON k.posting_id=p.id
                   WHERE p.batas IS NOT NULL GROUP BY p.id ORDER BY p.batas DESC LIMIT 5');
    $lib = row('SELECT keterangan FROM libur WHERE tanggal=?', 's', $t);
    out(['tanggal' => $t, 'list' => $list, 'tugas' => $tugas, 'total_peserta' => count($list), 'libur' => $lib['keterangan'] ?? null,
         'kerja' => !$lib && in_array((int)date('N', strtotime($t)), hari_kerja_list(), true), 'lokasi' => info_lokasi(),
         'izin_menunggu' => (int)row("SELECT COUNT(*) n FROM izin WHERE status='menunggu'")['n']]);

  case 'rekap':   // ?dari=&sampai=
    perlu_admin();
    $dari = tgl($_GET['dari'] ?? '', date('Y-m-01')); $sampai = tgl($_GET['sampai'] ?? '', date('Y-m-t'));
    if ($dari > $sampai) [$dari, $sampai] = [$sampai, $dari];
    out(['dari' => $dari, 'sampai' => $sampai, 'list' => rekap($dari, $sampai)]);

  case 'rekap_peserta':  // ?id=&dari=&sampai=  detail harian + foto + izin
    perlu_admin();
    $id = (int)($_GET['id'] ?? 0);
    $dari = tgl($_GET['dari'] ?? '', date('Y-m-01')); $sampai = tgl($_GET['sampai'] ?? '', date('Y-m-t'));
    out(['peserta' => row('SELECT id, nama, sekolah, username FROM peserta WHERE id=?', 'i', $id),
         'list' => rows('SELECT tanggal, jam_masuk, foto_masuk, status_masuk, jarak_masuk, jam_pulang, foto_pulang, status_pulang, jarak_pulang
                         FROM absen WHERE peserta_id=? AND tanggal BETWEEN ? AND ? ORDER BY tanggal DESC', 'iss', $id, $dari, $sampai),
         'izin' => rows("SELECT jenis, mulai, selesai, alasan FROM izin WHERE peserta_id=? AND status='disetujui' AND mulai<=? AND selesai>=? ORDER BY mulai", 'iss', $id, $sampai, $dari)]);

  case 'rekap_csv':  // GET ?dari=&sampai=&jenis=ringkas|harian  → unduh CSV (dibuka di Excel)
    perlu_admin();
    $dari = tgl($_GET['dari'] ?? '', date('Y-m-01')); $sampai = tgl($_GET['sampai'] ?? '', date('Y-m-t'));
    $harian = ($_GET['jenis'] ?? '') === 'harian';
    header('Content-Type: text/csv; charset=utf-8');
    header("Content-Disposition: attachment; filename=\"rekap-absen-" . ($harian ? 'harian-' : '') . "$dari-sd-$sampai.csv\"");
    $o = fopen('php://output', 'w'); fwrite($o, "\xEF\xBB\xBF");   // BOM agar Excel membaca UTF-8
    if ($harian) {
      fputcsv($o, ['Tanggal', 'Nama', 'Sekolah', 'Jam Masuk', 'Status Masuk', 'Jarak Masuk (m)', 'Jam Pulang', 'Status Pulang', 'Jarak Pulang (m)'], ';');
      foreach (rows('SELECT a.tanggal, p.nama, p.sekolah, a.jam_masuk, a.status_masuk, a.jarak_masuk, a.jam_pulang, a.status_pulang, a.jarak_pulang
                     FROM absen a JOIN peserta p ON p.id=a.peserta_id WHERE a.tanggal BETWEEN ? AND ?
                     ORDER BY a.tanggal, p.nama', 'ss', $dari, $sampai) as $r) fputcsv($o, array_values($r), ';');
    } else {
      fputcsv($o, ['Nama', 'Sekolah', 'Hari Kerja', 'Hadir', 'Tepat Waktu', 'Terlambat', 'Pulang Awal', 'Tidak Absen Pulang', 'Izin', 'Sakit', 'Tidak Hadir', 'Kehadiran %'], ';');
      foreach (rekap($dari, $sampai) as $r)
        fputcsv($o, [$r['nama'], $r['sekolah'], $r['hari_kerja'], $r['hadir'], $r['tepat'], $r['terlambat'], $r['pulang_awal'], $r['lupa_pulang'], $r['izin'], $r['sakit'], $r['tidak_hadir'], $r['persen'] ?? '-'], ';');
    }
    exit;

  /* ----- izin ----- */
  case 'izin_list':  // ?status=menunggu|semua
    perlu_admin();
    $semua = ($_GET['status'] ?? 'menunggu') === 'semua';
    out(rows("SELECT i.*, p.nama, p.sekolah FROM izin i JOIN peserta p ON p.id=i.peserta_id " . ($semua ? '' : "WHERE i.status='menunggu' ") .
             "ORDER BY i.status='menunggu' DESC, i.dibuat DESC LIMIT 200"));

  case 'izin_putus':  // {id, status: disetujui|ditolak, catatan}
    perlu_admin();
    $st = $b['status'] ?? ''; $cat = trim((string)($b['catatan'] ?? ''));
    if (!in_array($st, ['disetujui', 'ditolak'], true)) out(['error' => 'Status tidak valid'], 400);
    if (!row('SELECT id FROM izin WHERE id=?', 'i', (int)($b['id'] ?? 0))) out(['error' => 'Pengajuan tidak ditemukan'], 404);
    $now = date('Y-m-d H:i:s');
    q('UPDATE izin SET status=?, catatan=?, diputus=? WHERE id=?', 'sssi', $st, $cat, $now, (int)$b['id']);
    out(['ok' => true]);

  /* ----- pengaturan & libur ----- */
  case 'pengaturan_simpan':  // {kantor_nama, kantor_lat, kantor_lng, radius, wajib_lokasi, jam_masuk, jam_pulang, hari_kerja}
    perlu_admin();
    $s = setelan(); $v = [];
    $v['kantor_nama'] = trim((string)($b['kantor_nama'] ?? $s['kantor_nama']));
    if ($v['kantor_nama'] === '' || mb_strlen($v['kantor_nama']) > 100) out(['error' => 'Nama kantor wajib diisi'], 400);
    $lat = trim((string)($b['kantor_lat'] ?? '')); $lng = trim((string)($b['kantor_lng'] ?? ''));
    $lat = str_replace(',', '.', $lat); $lng = str_replace(',', '.', $lng);
    if (($lat === '') !== ($lng === '')) out(['error' => 'Isi lintang dan bujur sekaligus'], 400);
    if ($lat !== '' && (!is_numeric($lat) || !is_numeric($lng) || abs($lat) > 90 || abs($lng) > 180)) out(['error' => 'Koordinat tidak valid. Contoh: -6.2088 dan 106.8456'], 400);
    $v['kantor_lat'] = $lat === '' ? '' : (string)round((float)$lat, 7); $v['kantor_lng'] = $lng === '' ? '' : (string)round((float)$lng, 7);
    $rad = (int)($b['radius'] ?? 100);
    if ($rad < 20 || $rad > 5000) out(['error' => 'Radius 20 sampai 5000 meter'], 400);
    $v['radius'] = (string)$rad;
    $v['wajib_lokasi'] = empty($b['wajib_lokasi']) ? '0' : '1';
    foreach (['jam_masuk', 'jam_pulang'] as $k) { $j = (string)($b[$k] ?? ''); if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $j)) out(['error' => 'Format jam tidak valid'], 400); $v[$k] = $j; }
    if ($v['jam_pulang'] <= $v['jam_masuk']) out(['error' => 'Jam pulang harus setelah jam masuk'], 400);
    $hk = array_values(array_unique(array_filter(array_map('intval', (array)($b['hari_kerja'] ?? [])), fn($d) => $d >= 1 && $d <= 7)));
    sort($hk); if (!$hk) out(['error' => 'Pilih minimal satu hari kerja'], 400);
    $v['hari_kerja'] = implode(',', $hk);
    foreach ($v as $k => $x) q('INSERT INTO pengaturan (kunci, nilai) VALUES (?,?) ON DUPLICATE KEY UPDATE nilai=VALUES(nilai)', 'ss', $k, $x);
    out(['ok' => true]);

  case 'libur_list':
    perlu_admin();
    out(rows('SELECT tanggal, keterangan FROM libur WHERE tanggal >= ? ORDER BY tanggal', 's', tambah_hari($HARI_INI, -365)));

  case 'libur_tambah':  // {tanggal, sampai (opsional), keterangan}
    perlu_admin();
    $t = tgl($b['tanggal'] ?? '', ''); $s2 = tgl($b['sampai'] ?? '', $t); $ket = trim((string)($b['keterangan'] ?? ''));
    if (!$t) out(['error' => 'Pilih tanggal'], 400);
    if ($s2 < $t) out(['error' => 'Tanggal akhir tidak boleh sebelum tanggal awal'], 400);
    if ((strtotime($s2) - strtotime($t)) / 86400 > 60) out(['error' => 'Maksimal 60 hari sekali tambah'], 400);
    if ($ket === '' || mb_strlen($ket) > 120) out(['error' => 'Isi keterangan, misalnya Hari Natal'], 400);
    for ($d = $t; $d <= $s2; $d = tambah_hari($d, 1))
      q('INSERT INTO libur (tanggal, keterangan) VALUES (?,?) ON DUPLICATE KEY UPDATE keterangan=VALUES(keterangan)', 'ss', $d, $ket);
    out(['ok' => true]);

  case 'libur_hapus':  // {tanggal}
    perlu_admin();
    q('DELETE FROM libur WHERE tanggal=?', 's', tgl($b['tanggal'] ?? '', '0000-00-00'));
    out(['ok' => true]);

  /* ----- tugas ----- */
  case 'posting_list':  // semua pengumuman & tugas + jumlah pengumpulan
    perlu_admin();
    $n = row('SELECT COUNT(*) n FROM peserta WHERE aktif=1')['n'];
    out(['total_peserta' => (int)$n, 'list' => rows('SELECT p.*, COUNT(k.id) masuk, SUM(k.id IS NOT NULL AND k.nilai IS NULL) belum_dinilai
                FROM posting p LEFT JOIN pengumpulan k ON k.posting_id=p.id GROUP BY p.id ORDER BY p.dibuat DESC')]);

  case 'posting_simpan':  // multipart: id (kosong=baru), judul, isi, batas (kosong=pengumuman), lampiran (file), hapus_lampiran
    perlu_admin();
    $id = (int)($b['id'] ?? 0);
    $judul = trim((string)($b['judul'] ?? '')); $isi = trim((string)($b['isi'] ?? ''));
    $batas = trim((string)($b['batas'] ?? ''));
    if ($judul === '' || mb_strlen($judul) > 150) out(['error' => 'Judul wajib diisi (maks. 150 karakter)'], 400);
    if ($batas !== '') {
      $d = DateTime::createFromFormat('Y-m-d\TH:i', $batas) ?: DateTime::createFromFormat('Y-m-d H:i:s', $batas);
      if (!$d) out(['error' => 'Format batas waktu tidak valid'], 400);
      $batas = $d->format('Y-m-d H:i:00');
    } else $batas = null;
    $lama = $id ? row('SELECT lampiran FROM posting WHERE id=?', 'i', $id) : null;
    if ($id && !$lama) out(['error' => 'Data tidak ditemukan'], 404);
    $file = simpan_upload('lampiran', 'lampiran', 'lamp');
    if ($id) {
      q('UPDATE posting SET judul=?, isi=?, batas=? WHERE id=?', 'sssi', $judul, $isi, $batas, $id);
      if ($file || !empty($b['hapus_lampiran'])) {
        hapus_file('lampiran', $lama['lampiran']);
        [$fn, $fa] = $file ?: [null, null];
        q('UPDATE posting SET lampiran=?, lampiran_asli=? WHERE id=?', 'ssi', $fn, $fa, $id);
      }
    } else {
      [$fn, $fa] = $file ?: [null, null];
      q('INSERT INTO posting (judul,isi,batas,lampiran,lampiran_asli) VALUES (?,?,?,?,?)', 'sssss', $judul, $isi, $batas, $fn, $fa);
      $id = $db->insert_id;
    }
    out(['ok' => true, 'id' => $id]);

  case 'posting_hapus':  // {id}
    perlu_admin();
    $id = (int)($b['id'] ?? 0);
    $p = row('SELECT lampiran FROM posting WHERE id=?', 'i', $id);
    if (!$p) out(['error' => 'Data tidak ditemukan'], 404);
    foreach (rows('SELECT file FROM pengumpulan WHERE posting_id=?', 'i', $id) as $k) hapus_file('tugas', $k['file']);
    q('DELETE FROM pengumpulan WHERE posting_id=?', 'i', $id);
    q('DELETE FROM posting WHERE id=?', 'i', $id);
    hapus_file('lampiran', $p['lampiran']);
    out(['ok' => true]);

  case 'pengumpulan':  // ?posting_id=  → semua peserta aktif + jawabannya (kalau ada)
    perlu_admin();
    $pid = (int)($_GET['posting_id'] ?? 0);
    $p = row('SELECT * FROM posting WHERE id=?', 'i', $pid);
    if (!$p) out(['error' => 'Data tidak ditemukan'], 404);
    out(['posting' => $p, 'list' => rows('SELECT pe.id peserta_id, pe.nama, pe.sekolah, k.id, k.catatan, k.file, k.file_asli, k.waktu, k.terlambat, k.nilai, k.komentar
              FROM peserta pe LEFT JOIN pengumpulan k ON k.peserta_id=pe.id AND k.posting_id=?
              WHERE pe.aktif=1 OR k.id IS NOT NULL ORDER BY k.id IS NULL, k.nilai IS NOT NULL, k.waktu, pe.nama', 'i', $pid)]);

  case 'nilai':   // {id (pengumpulan), nilai 0-100 atau kosong, komentar}
    perlu_admin();
    $id = (int)($b['id'] ?? 0); $nv = $b['nilai'] ?? '';
    $kom = trim((string)($b['komentar'] ?? ''));
    if ($nv === '' || $nv === null) { $nilai = null; }
    else { if (!is_numeric($nv) || $nv < 0 || $nv > 100) out(['error' => 'Nilai harus 0–100'], 400); $nilai = (int)round($nv); }
    if (!row('SELECT id FROM pengumpulan WHERE id=?', 'i', $id)) out(['error' => 'Data tidak ditemukan'], 404);
    $now = $nilai === null ? null : date('Y-m-d H:i:s');
    q('UPDATE pengumpulan SET nilai=?, komentar=?, dinilai=? WHERE id=?', 'issi', $nilai, $kom, $now, $id);
    out(['ok' => true]);

  /* ----- peserta ----- */
  case 'peserta_list':
    perlu_admin();
    out(rows("SELECT p.id, p.username, p.nama, p.sekolah, p.aktif, p.terdaftar,
              (SELECT COUNT(*) FROM absen a WHERE a.peserta_id=p.id) total_hadir,
              (SELECT MAX(tanggal) FROM absen a WHERE a.peserta_id=p.id) terakhir
              FROM peserta p ORDER BY p.aktif DESC, p.nama"));

  case 'peserta_tambah':  // {nama, sekolah, username, sandi (opsional), mulai (opsional)}
    perlu_admin();
    $nama = trim((string)($b['nama'] ?? '')); $sek = trim((string)($b['sekolah'] ?? ''));
    $un = strtolower(trim((string)($b['username'] ?? ''))); $sandi = (string)($b['sandi'] ?? '');
    $mulai = tgl($b['mulai'] ?? '', $HARI_INI);
    if ($nama === '' || mb_strlen($nama) > 100) out(['error' => 'Nama wajib diisi'], 400);
    if (!preg_match('/^[a-z0-9_.]{3,30}$/', $un)) out(['error' => 'Username 3–30 karakter: huruf kecil, angka, titik, atau garis bawah'], 400);
    if ($sandi === '') $sandi = substr(str_shuffle('abcdefghjkmnpqrstuvwxyz23456789'), 0, 8);
    if (strlen($sandi) < 6) out(['error' => 'Kata sandi minimal 6 karakter'], 400);
    $h = password_hash($sandi, PASSWORD_DEFAULT); $daftar = "$mulai 00:00:00";
    try { q('INSERT INTO peserta (username,nama,sekolah,pin_hash,terdaftar) VALUES (?,?,?,?,?)', 'sssss', $un, $nama, $sek, $h, $daftar); }
    catch (mysqli_sql_exception $e) { if ($e->getCode() === 1062) out(['error' => 'Username sudah dipakai'], 409); throw $e; }
    out(['ok' => true, 'username' => $un, 'sandi' => $sandi]);

  case 'peserta_simpan':  // {id, nama, sekolah, aktif}
    perlu_admin();
    $id = (int)($b['id'] ?? 0); $nama = trim((string)($b['nama'] ?? '')); $sek = trim((string)($b['sekolah'] ?? ''));
    $aktif = empty($b['aktif']) ? 0 : 1;
    if ($nama === '') out(['error' => 'Nama wajib diisi'], 400);
    q('UPDATE peserta SET nama=?, sekolah=?, aktif=? WHERE id=?', 'ssii', $nama, $sek, $aktif, $id);
    out(['ok' => true]);

  case 'peserta_reset':  // {id} → buat sandi sementara
    perlu_admin();
    $id = (int)($b['id'] ?? 0);
    if (!row('SELECT id FROM peserta WHERE id=?', 'i', $id)) out(['error' => 'Peserta tidak ditemukan'], 404);
    $sementara = substr(str_shuffle('abcdefghjkmnpqrstuvwxyz23456789'), 0, 8);
    $h = password_hash($sementara, PASSWORD_DEFAULT);
    q('UPDATE peserta SET pin_hash=? WHERE id=?', 'si', $h, $id);
    out(['ok' => true, 'sandi' => $sementara]);

  default:
    out(['error' => 'Aksi tidak dikenal'], 404);
}
