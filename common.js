/* ====== helper bersama (peserta & pengelola) ====== */
const $ = (s, el = document) => el.querySelector(s);
const $$ = (s, el = document) => [...el.querySelectorAll(s)];
const esc = s => String(s ?? "").replace(/[&<>"']/g, c => ({"&":"&amp;","<":"&lt;",">":"&gt;",'"':"&quot;","'":"&#39;"}[c]));

/* panggil api.php. data = objek (JSON) | FormData | null. opsi.get = true untuk GET */
async function api(aksi, data, opsi = {}) {
  const url = "api.php?aksi=" + aksi;
  const init = opsi.get ? {} : { method: "POST",
    headers: data instanceof FormData ? {} : { "Content-Type": "application/json" },
    body: data instanceof FormData ? data : JSON.stringify(data || {}) };
  let r;
  try { r = await fetch(url, init); }
  catch (e) { throw new Error("Tidak bisa terhubung ke server. Cek koneksi kamu."); }
  let j; try { j = await r.json(); } catch (e) { throw new Error("Server mengirim jawaban yang tidak terbaca"); }
  if (!r.ok) { const er = new Error(j.error || "Terjadi kesalahan"); er.status = r.status; er.data = j; throw er; }
  return j;
}

/* upload FormData dengan progress (XHR, karena fetch belum punya progress upload) */
function upload(aksi, fd, onProgress) {
  return new Promise((ok, no) => {
    const x = new XMLHttpRequest();
    x.open("POST", "api.php?aksi=" + aksi);
    x.upload.onprogress = e => e.lengthComputable && onProgress && onProgress(e.loaded / e.total);
    x.onload = () => { let j = {}; try { j = JSON.parse(x.responseText); } catch (e) {}
      if (x.status < 300) ok(j); else { const er = new Error(j.error || "Upload gagal"); er.status = x.status; er.data = j; no(er); } };
    x.onerror = () => no(new Error("Tidak bisa terhubung ke server"));
    x.send(fd);
  });
}

const fileUrl = (jenis, f) => `api.php?aksi=file&jenis=${jenis}&f=${encodeURIComponent(f)}`;

/* toast */
let toastT;
function toast(msg, jenis = "") {
  let t = $("#toast"); if (!t) { t = document.createElement("div"); t.id = "toast"; t.setAttribute("role", "status"); document.body.append(t); }
  t.textContent = msg; t.className = "show " + jenis;
  clearTimeout(toastT); toastT = setTimeout(() => t.className = jenis, 2800);
}

/* modal: openModal(judul, htmlIsi, {wide}) → elemen .sheet; tutup dengan closeModal() / Esc / klik luar */
function openModal(judul, html, opsi = {}) {
  closeModal();
  const m = document.createElement("div"); m.className = "modal"; m.id = "modal";
  m.innerHTML = `<div class="sheet ${opsi.wide ? "wide" : ""}" role="dialog" aria-modal="true" aria-labelledby="mTitle">
    <div class="head"><h2 id="mTitle">${esc(judul)}</h2><button class="x" aria-label="Tutup" data-close>×</button></div>
    <div class="body">${html}</div></div>`;
  m.addEventListener("mousedown", e => { if (e.target === m) closeModal(); });
  m.addEventListener("click", e => { if (e.target.closest("[data-close]")) closeModal(); });
  document.body.append(m); document.body.style.overflow = "hidden";
  setTimeout(() => { const f = $("input:not([type=hidden]):not([type=file]),textarea", m); f && !opsi.noFocus && f.focus(); }, 50);
  return $(".body", m);
}
function closeModal() { const m = $("#modal"); if (m) { m.remove(); document.body.style.overflow = ""; } }

/* konfirmasi sederhana berbasis modal (tidak memakai confirm() bawaan) */
function konfirmasi(judul, pesan, labelYa = "Ya, lanjutkan", bahaya = true) {
  return new Promise(res => {
    const b = openModal(judul, `<p>${pesan}</p><div class="row"><button class="btn alt" data-close>Batal</button>
      <button class="btn ${bahaya ? "danger" : ""}" id="mYa">${esc(labelYa)}</button></div>`, { noFocus: true });
    $("#mYa", b).onclick = () => { closeModal(); res(true); };
    $("#modal").addEventListener("click", e => { if (e.target.closest("[data-close]")) res(false); });
  });
}

/* lightbox foto */
function lihatFoto(src, ket) {
  const l = document.createElement("div"); l.className = "lightbox";
  l.innerHTML = `<img src="${esc(src)}" alt="Foto absen"><p>${esc(ket || "")}</p>`;
  l.onclick = () => l.remove(); document.body.append(l);
}
document.addEventListener("click", e => { const t = e.target.closest("img[data-zoom]"); if (t) lihatFoto(t.src, t.dataset.zoom); });
document.addEventListener("keydown", e => { if (e.key === "Escape") { const l = $(".lightbox"); l ? l.remove() : closeModal(); } });

/* format tanggal & waktu (bahasa Indonesia) */
const _d = s => new Date(String(s).replace(" ", "T"));
const fmtTgl = s => _d(s.length === 10 ? s + "T00:00" : s).toLocaleDateString("id-ID", { weekday: "short", day: "numeric", month: "short", year: "numeric" });
const fmtTglPanjang = s => _d(s.length === 10 ? s + "T00:00" : s).toLocaleDateString("id-ID", { weekday: "long", day: "numeric", month: "long", year: "numeric" });
const fmtWaktu = s => s ? _d(s).toLocaleString("id-ID", { day: "numeric", month: "short", year: "numeric", hour: "2-digit", minute: "2-digit" }).replace(/\./g, ":") : "-";
const jam5 = s => s ? s.slice(0, 5).replace(":", ".") : "–";
const fmtSize = n => n < 1024 ? n + " B" : n < 1048576 ? (n / 1024).toFixed(0) + " KB" : (n / 1048576).toFixed(1) + " MB";
const ext = n => (String(n).split(".").pop() || "file").slice(0, 4);

/* "2 hari lagi", "lewat 3 jam" — relatif terhadap jam server */
let selisihServer = 0;
function setJamServer(jam, tanggal) {
  const n = new Date(tanggal + "T" + jam); selisihServer = n - Date.now();
}
const sekarang = () => new Date(Date.now() + selisihServer);
function sisaWaktu(batas) {
  const ms = _d(batas) - sekarang(), m = Math.abs(ms) / 60000, h = m / 60, d = h / 24;
  const t = d >= 1 ? Math.floor(d) + " hari" : h >= 1 ? Math.floor(h) + " jam" : Math.max(1, Math.floor(m)) + " menit";
  return ms >= 0 ? t + " lagi" : "lewat " + t;
}

/* label status absen */
const TAG = { tepat: ["ok", "Tepat waktu"], terlambat: ["late", "Terlambat"], awal: ["bad", "Pulang awal"], normal: ["ok", "Normal"] };
const tagHtml = s => TAG[s] ? `<span class="tag ${TAG[s][0]}">${TAG[s][1]}</span>` : "";

/* tombol sibuk: await sibuk(btn, async () => {...}) */
async function sibuk(btn, fn, teks = "Memproses…") {
  const asli = btn.innerHTML; btn.disabled = true; btn.innerHTML = teks;
  try { return await fn(); } finally { btn.disabled = false; btn.innerHTML = asli; }
}
