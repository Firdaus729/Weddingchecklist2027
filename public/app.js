/* Wedding Checklist v2 front end. No build step.
 * Sections: 1 helpers · 2 api · 3 store · 4 selectors · 5 render · 6 actions · 7 events · 8 boot
 * Render functions read ONLY from the store (ITEMS / GROUPS / SETTINGS), always by ID. */
"use strict";

/* ===== 1. Helpers ===== */
const TZ = "Asia/Kuala_Lumpur";
const API_BASE = (document.querySelector('meta[name="api-base"]') || {}).content || "api.php?action=";

/** Escape user-supplied text for HTML text AND attribute contexts. */
function esc(s) {
  return String(s == null ? "" : s).replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;")
    .replace(/"/g, "&quot;").replace(/'/g, "&#39;");
}
function rm(n) { return "RM " + (Number(n) || 0).toLocaleString("en-MY", { maximumFractionDigits: 2 }); }
function num(v) { const n = parseFloat(v); return isFinite(n) ? n : 0; }
/** Bayaran 1 is the v1 Deposit field `d`; Bayaran 2-4 are b2..b4. Sums in sen to avoid float drift. */
const PAY_FIELDS = ["d", "b2", "b3", "b4"];
function paid(data) { return PAY_FIELDS.reduce((s, f) => s + Math.round(num(data[f]) * 100), 0) / 100; }
function baki(data) { return Math.max(0, (Math.round(num(data.a) * 100) - Math.round(paid(data) * 100)) / 100); }
function overpaid(data) { return Math.round(paid(data) * 100) > Math.round(num(data.a) * 100) && num(data.a) > 0; }
const PRIORITY = { 1: { t: "Segera", c: "p1" }, 2: { t: "Penting", c: "p2" }, 3: { t: "Biasa", c: "p3" } };
function prRank(i) { const p = i.data && i.data.pr; return p >= 1 && p <= 3 ? p : 9; }

const klDateTime = new Intl.DateTimeFormat("en-GB", {
  timeZone: TZ, day: "2-digit", month: "2-digit", year: "numeric", hour: "2-digit", minute: "2-digit", hourCycle: "h23"
});
/** ISO timestamp -> "DD/MM/YYYY HH:mm" in Asia/Kuala_Lumpur; "" when invalid. */
function fmtKL(iso) {
  const d = new Date(iso);
  if (!iso || isNaN(d.getTime())) return "";
  const p = {};
  klDateTime.formatToParts(d).forEach(x => { p[x.type] = x.value; });
  return p.day + "/" + p.month + "/" + p.year + " " + p.hour + ":" + p.minute;
}
const klDay = new Intl.DateTimeFormat("en-CA", { timeZone: TZ, year: "numeric", month: "2-digit", day: "2-digit" });
/** Today's date in Asia/Kuala_Lumpur as YYYY-MM-DD. */
function todayKL() { return klDay.format(new Date()); }
function ymdToUTC(ymd) {
  const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(ymd || "");
  return m ? Date.UTC(+m[1], +m[2] - 1, +m[3]) : NaN;
}
function fmtDate(ymd) {
  const t = ymdToUTC(ymd);
  return isNaN(t) ? "" : new Date(t).toLocaleDateString("ms-MY", { day: "numeric", month: "long", year: "numeric", timeZone: "UTC" });
}
function attrLine(row) {
  if (!row || !row.updated_by_name) return "";
  const t = fmtKL(row.updated_at);
  return '<div class="attr">dikemas kini oleh ' + esc(row.updated_by_name) + (t ? ", " + esc(t) : "") + "</div>";
}
function setSync(t, cls) {
  const e = document.getElementById("sync");
  if (e) { e.textContent = t; e.className = "sync " + (cls || ""); }
}

/* ===== 2. API ===== */
function request(action, body) {
  return fetch(API_BASE + action, {
    method: body ? "POST" : "GET",
    credentials: "same-origin",
    headers: body ? { "Content-Type": "application/json" } : {},
    body: body ? JSON.stringify(body) : undefined
  }).then(r => r.json().catch(() => ({})).then(j => { j.status = r.status; return j; }));
}
const api = {
  get: action => request(action),
  post: (action, body) => request(action, body || {})
};

/* ===== 3. Store ===== */
const SETTING_DEFAULTS = { akad_date: "2027-05-29", recep_date: "", venue: "Balairaya TPI Larkin", theme: "All White", sd: "", st: "" };
let ITEMS = {}, GROUPS = {}, SETTINGS = {}, SYNC_POS = 0, USER = null;
let currentTab = 0;

function loadState(j) {
  ITEMS = {}; GROUPS = {}; SETTINGS = j.settings || {};
  (j.groups || []).forEach(g => { GROUPS[g.id] = g; });
  (j.items || []).forEach(i => { i.data = i.data || {}; ITEMS[i.id] = i; });
  SYNC_POS = j.sync_position || 0;
  USER = j.user || USER;
  ATT = j.attachment_counts || {};
}
/** Load fresh server state, switch per-user storage, re-apply queued edits, cache it. */
function applyFreshState(j) {
  loadState(j);
  onUserKnown(USER);
  loadQueue();
  overlayQueue();
  STATE_FRESH = true;
  cacheState();
  syncSchedule();
}
function clearStore() {
  Object.keys(DEBOUNCE).forEach(k => { clearTimeout(DEBOUNCE[k]); delete DEBOUNCE[k]; });
  clearTimeout(retryTimer);
  if (typeof syncStop === "function") syncStop();
  ITEMS = {}; GROUPS = {}; SETTINGS = {}; SYNC_POS = 0; USER = null; QUEUE = []; STATE_FRESH = false;
}

/* ===== 4. Selectors (non-deleted only) ===== */
const SECTIONS = ["ringkasan", "dokumen", "tempahan", "barangan"];
function setting(k) {
  const s = SETTINGS[k];
  return s && s.value != null ? s.value : (SETTING_DEFAULTS[k] || "");
}
function byPos(a, b) { return (a.position - b.position) || (a.id < b.id ? -1 : 1); }
function groupsOf(section) {
  return Object.values(GROUPS).filter(g => g.section === section && !g.deleted_at).sort(byPos);
}
function itemsOfGroup(gid) {
  return Object.values(ITEMS).filter(i => i.group_id === gid && !i.deleted_at).sort(byPos);
}
function liveItems(section) {
  return Object.values(ITEMS).filter(i => !i.deleted_at && GROUPS[i.group_id] && !GROUPS[i.group_id].deleted_at &&
    (!section || i.section === section));
}
function progressOf(list) {
  let d = 0;
  list.forEach(i => { if (i.data.c) d++; });
  return [d, list.length];
}
/** [Jumlah, Dibayar, Baki] for all Tempahan items, or only one majlis group when gid is given. */
function budgetTotals(gid) {
  let a = 0, d = 0, b = 0;
  liveItems("tempahan").forEach(i => {
    if (gid && i.group_id !== gid) return;
    a += num(i.data.a); d += paid(i.data); b += baki(i.data);
  });
  return [a, d, b];
}
/** Tempahan items: priority first (Segera, Penting, Biasa, none), then the user's order. */
function tempahanSort(a, b) { return (prRank(a) - prRank(b)) || byPos(a, b); }
let TEMP_FILTER = "all"; // group id of the selected majlis, or "all"
let ATT = {};            // item id -> receipt count
let BARANG_FILTER = "all"; // group id of the selected Barangan group, or "all"
function barangTotals(gid) {
  let a = 0, bought = 0;
  liveItems("barangan").forEach(i => { if (gid && i.group_id !== gid) return; const p = num(i.data.p); a += p; if (i.data.c) bought += p; });
  return [a, bought];
}
function daysToAkad() {
  const t = ymdToUTC(setting("akad_date")), n = ymdToUTC(todayKL());
  return isNaN(t) ? null : Math.round((t - n) / 864e5);
}

/* ===== 5. Render ===== */
const TABS = ["Ringkasan", "Dokumen", "Tempahan", "Barangan", "Panduan SPPIM"];
const GUIDE = [["Isi borang permohonan di SPPIM", "Boleh isi bila-bila masa dan simpan sebagai draf. Permohonan mesti dihantar dalam tempoh 90 hari dari tarikh cadangan nikah; jika lebih, kena buat permohonan baharu."], ["Isi maklumat lelaki & perempuan", "Nama, no. IC, pekerjaan dan lain-lain. Jika pasangan bermastautin di Selangor lebih 6 bulan, kedua-dua pihak boleh guna satu sistem SPPIM."], ["Muat turun borang HIV", "Muat turun dahulu atau sekali dengan semua borang. Keputusan HIV sah 6 bulan. Buat temu janji dan bawa 2 salinan borang (semak bilangan salinan klinik)."], ["Lengkapkan permohonan SPPIM", "Sambung isi borang, masukkan keputusan HIV, semak semula semua butiran, kemudian baru cetak semua borang."], ["Pihak lelaki: pengesahan & hantar", "Lengkapkan borang lelaki, bawa ke imam masjid untuk cop pengesahan (bawa bukti alamat seperti bil elektrik jika bermastautin), kemudian hantar ke PAID. Bayaran lebih kurang RM20."], ["Pihak perempuan: pengesahan & hantar", "Bawa borang perempuan bersama borang lelaki. Wali hadir jumpa imam dan tandatangan di hadapan imam. Kemudian hantar ke PAID. Bayaran lebih kurang RM60."], ["Selesai di PAID", "Borang berwarna biru dan hijau akan diberikan. Pihak perempuan hantar semula semua borang kepada imam nikah, kemudian tunggu hari pernikahan."]];

function barHtml(p) {
  const pc = p[1] ? Math.round(p[0] / p[1] * 100) : 0;
  return '<div class="small">' + p[0] + " / " + p[1] + ' siap</div><div class="bar"><i style="width:' + pc + '%"></i></div>';
}
function optTag(i) { return i.optional ? '<em class="tag">Jika berkenaan</em>' : ""; }

function checkRow(i) {
  const d = !!i.data.c;
  return '<label class="it' + (d ? " done" : "") + '"><input type="checkbox" data-id="' + esc(i.id) + '" data-f="c"' + (d ? " checked" : "") + '>' +
    '<div class="body"><span class="lb">' + esc(i.label) + "</span>" + optTag(i) + attrLine(i) + "</div></label>";
}
function numInput(i, f, label) {
  const v = i.data[f];
  return '<div><span>' + label + '</span><input type="number" min="0" step="0.01" inputmode="decimal" data-id="' + esc(i.id) + '" data-f="' + f + '" value="' + esc(v == null ? "" : v) + '"></div>';
}
function prBadge(i) {
  const p = PRIORITY[i.data.pr];
  return p ? '<span class="prb ' + p.c + '">' + p.t + "</span>" : "";
}
function receiptBtn(i) {
  const n = ATT[i.id] || 0;
  return '<button type="button" class="ib txt rcb" data-act="receipts" data-id="' + esc(i.id) + '" aria-label="Resit untuk ' + esc(i.label) + '">📎 Resit' + (n ? " (" + n + ")" : "") + "</button>";
}
function balHtml(i) {
  return rm(baki(i.data)) + (overpaid(i.data) ? ' <span class="warn">Terlebih bayar ' + rm(paid(i.data) - num(i.data.a)) + "</span>" : "");
}
function vendorRow(i) {
  const d = !!i.data.c;
  return '<div class="v"><div class="top"><input type="checkbox" data-id="' + esc(i.id) + '" data-f="c"' + (d ? " checked" : "") + '>' +
    '<div class="body"><span class="lb' + (d ? " done" : "") + '">' + esc(i.label) + "</span> " + prBadge(i) + attrLine(i) + "</div></div>" +
    '<div class="nums n2">' + numInput(i, "a", "Jumlah (RM)") +
    '<div><span>Baki belum dibayar</span><div class="bal" data-b="' + esc(i.id) + '">' + balHtml(i) + "</div></div></div>" +
    '<div class="nums n4">' + numInput(i, "d", "Bayaran 1") + numInput(i, "b2", "Bayaran 2") + numInput(i, "b3", "Bayaran 3") + numInput(i, "b4", "Bayaran 4") + "</div>" +
    '<div class="rrow">' + receiptBtn(i) + "</div></div>";
}
function barangRow(i) {
  const d = !!i.data.c;
  return '<div class="v"><div class="top"><input type="checkbox" data-id="' + esc(i.id) + '" data-f="c"' + (d ? " checked" : "") + '>' +
    '<div class="body"><span class="lb' + (d ? " done" : "") + '">' + esc(i.label) + "</span>" + attrLine(i) + "</div></div>" +
    '<div class="nums n2"><div><span>Tarikh siap</span><input class="t" type="date" data-id="' + esc(i.id) + '" data-f="dt" value="' + esc(i.data.dt || "") + '"></div>' +
    numInput(i, "p", "Harga (RM)") + "</div>" +
    '<div class="rrow">' + receiptBtn(i) + "</div></div>";
}
const ROW = { ringkasan: checkRow, dokumen: checkRow, tempahan: vendorRow, barangan: barangRow };

/* Edit mode: one flag per section. Groups are editable in these sections only. */
const EDIT = { ringkasan: false, dokumen: false, tempahan: false, barangan: false };
const GROUP_EDIT = { dokumen: true, barangan: true };

function ibtn(act, id, label, text, disabled) {
  return '<button type="button" class="ib" data-act="' + act + '" data-id="' + esc(id) + '" aria-label="' + esc(label) + '"' + (disabled ? " disabled" : "") + ">" + text + "</button>";
}
function addForm(act, ref, placeholder, btn) {
  return '<div class="addf"><input class="t" type="text" maxlength="120" placeholder="' + esc(placeholder) + '" aria-label="' + esc(placeholder) + '" data-add="' + act + '" data-ref="' + esc(ref) + '">' +
    '<button type="button" class="ib txt" data-act="' + act + '" data-ref="' + esc(ref) + '">' + esc(btn) + "</button></div>";
}
function editRow(section, i, idx, n) {
  return '<div class="er"><input class="t" type="text" maxlength="120" value="' + esc(i.label) + '" aria-label="Nama item" data-e="item-rename" data-id="' + esc(i.id) + '">' +
    '<div class="erb">' +
    (section === "dokumen" ? '<label class="opt"><input type="checkbox" data-e="item-opt" data-id="' + esc(i.id) + '"' + (i.optional ? " checked" : "") + "> Jika berkenaan</label>" : "") +
    (section === "tempahan" ? tempahanEditControls(i) : "") +
    ibtn("item-up", i.id, "Naik", "↑", idx === 0) + ibtn("item-down", i.id, "Turun", "↓", idx === n - 1) + ibtn("item-del", i.id, "Padam item", "🗑") +
    "</div></div>";
}
function groupHead(section, g, idx, n) {
  if (!(EDIT[section] && GROUP_EDIT[section])) return "<h2>" + esc(g.label) + "</h2>";
  return '<div class="er gh"><input class="t" type="text" maxlength="120" value="' + esc(g.label) + '" aria-label="Nama kumpulan" data-e="group-rename" data-id="' + esc(g.id) + '">' +
    '<div class="erb">' + ibtn("group-up", g.id, "Naikkan kumpulan", "↑", idx === 0) + ibtn("group-down", g.id, "Turunkan kumpulan", "↓", idx === n - 1) +
    ibtn("group-del", g.id, "Padam kumpulan", "🗑") + "</div></div>";
}
function sectionBar(section) {
  const on = EDIT[section];
  return '<div class="sbar"><button type="button" class="ebtn' + (on ? " on" : "") + '" data-act="edit" data-sec="' + section + '" aria-pressed="' + on + '">' + (on ? "Siap" : "Edit") + "</button></div>";
}
/** Edit-mode controls for a Tempahan item: priority and "Pindah ke…" majlis. */
function tempahanEditControls(i) {
  const pr = i.data.pr || "";
  const opts = [["", "Tiada keutamaan"], ["1", "🔴 Segera"], ["2", "🟠 Penting"], ["3", "🟢 Biasa"]]
    .map(o => '<option value="' + o[0] + '"' + (String(pr) === o[0] ? " selected" : "") + ">" + o[1] + "</option>").join("");
  const gs = groupsOf("tempahan").map(g => '<option value="' + esc(g.id) + '"' + (g.id === i.group_id ? " selected" : "") + ">" + esc(g.label) + "</option>").join("");
  return '<select class="sel" data-e="item-pr" data-id="' + esc(i.id) + '" aria-label="Keutamaan">' + opts + "</select>" +
    '<select class="sel" data-e="item-move" data-id="' + esc(i.id) + '" aria-label="Pindah ke majlis">' + gs + "</select>";
}
/** Majlis chips + totals for the selected majlis (Tempahan tab). */
function tempahanHead() {
  const gs = groupsOf("tempahan");
  if (TEMP_FILTER !== "all" && !GROUPS[TEMP_FILTER]) TEMP_FILTER = "all";
  const chip = (id, label) => '<button type="button" class="chip' + (TEMP_FILTER === id ? " on" : "") + '" data-act="majlis" data-id="' + esc(id) + '">' + esc(label) + "</button>";
  const short = l => String(l).replace(/^Majlis\s+/i, "");
  const t = budgetTotals(TEMP_FILTER === "all" ? null : TEMP_FILTER);
  const title = TEMP_FILTER === "all" ? "Semua majlis" : GROUPS[TEMP_FILTER].label;
  return '<div class="chips" role="tablist">' + gs.map(g => chip(g.id, short(g.label))).join("") + chip("all", "Semua") + "</div>" +
    '<div class="card"><h2>Bajet: ' + esc(title) + '</h2><div class="tot"><div><span class="small">Jumlah</span><b id="m0">' + rm(t[0]) +
    '</b></div><div><span class="small">Dibayar</span><b id="m1">' + rm(t[1]) + '</b></div><div><span class="small">Baki</span><b id="m2">' + rm(t[2]) + "</b></div></div>" +
    '<p class="small">Disusun ikut keutamaan: 🔴 Segera, 🟠 Penting, 🟢 Biasa. Tetapkan dalam mod Edit.</p></div>';
}
function sectionCards(section, withBar) {
  const ed = EDIT[section];
  let gs = groupsOf(section);
  if (section === "tempahan" && TEMP_FILTER !== "all") gs = gs.filter(g => g.id === TEMP_FILTER);
  const allGs = gs;
  if (section === "barangan" && BARANG_FILTER !== "all") gs = gs.filter(g => g.id === BARANG_FILTER);
  const bar = sectionBar(section);
  const addG = ed && GROUP_EDIT[section] ? '<div class="card">' + addForm("group-add", section, "Kumpulan baharu", "+ Tambah kumpulan") + "</div>" : "";
  if (!gs.length) return bar + '<div class="card"><div class="empty">Tiada item lagi.</div>' + migrationHint() + "</div>" + addG;
  return bar + gs.map((g, gi) => {
    let its = itemsOfGroup(g.id);
    if (section === "tempahan") its = its.slice().sort(tempahanSort);
    return '<div class="card">' + groupHead(section, g, allGs.indexOf(g), allGs.length) +
      (section === "dokumen" && !ed && its.some(i => i.optional) ? '<p class="small">Item bertanda “Jika berkenaan” hanya perlu jika situasi anda terlibat.</p>' : "") +
      (its.length ? its.map((i, ii) => ed ? editRow(section, i, ii, its.length) : ROW[section](i)).join("") : '<div class="empty">Tiada item lagi.</div>') +
      (ed ? addForm("item-add", g.id, "Item baharu", "+ Tambah item") : "") +
      (withBar && its.length && !ed ? barHtml(progressOf(its)) : "") + "</div>";
  }).join("") + addG;
}
function migrationHint() {
  return isOwner() && !Object.keys(ITEMS).length
    ? '<div class="hint">Data belum dipindahkan. Buka tab <b>Pengguna</b> dan tekan <b>Migrasi data</b>.</div>' : "";
}
function isOwner() { return !!USER && String(USER.role).toLowerCase() === "owner"; }

/* ----- Account tab: change own password for everyone; users + migration for Owners (Req 5, 2.10) ----- */
const ACCOUNT_TAB = 5;
function tabLabels() { return TABS.concat([isOwner() ? "Pengguna" : "Akaun"]); }
function openAccountTab() { currentTab = ACCOUNT_TAB; render(); window.scrollTo(0, 0); }
function accountView() {
  const pw = '<div class="card"><h2>Tukar Kata Laluan</h2><form id="cpf" class="form2" novalidate>' +
    '<label for="cpo">Kata laluan semasa</label><input class="t" type="password" id="cpo" autocomplete="current-password">' +
    '<label for="cpn">Kata laluan baharu (8 hingga 128 aksara)</label><input class="t" type="password" id="cpn" autocomplete="new-password" maxlength="128">' +
    '<p class="small lerr" id="cperr" role="alert"></p><button type="submit" class="go">Simpan kata laluan</button></form></div>';
  if (!isOwner()) return activityCard() + pw;
  return '<div class="card"><h2>Migrasi Data</h2><div id="mstat" class="small">Memuat…</div><div id="mres" class="mres"></div></div>' +
    '<div class="card"><h2>Pengguna</h2><div id="ulist" class="ulist small">Memuat…</div></div>' +
    '<div class="card"><h2>Tambah Pengguna</h2><form id="uf" class="form2" novalidate>' +
    '<label for="nu">Nama pengguna</label><input class="t" id="nu" autocomplete="off" autocapitalize="none" maxlength="30">' +
    '<label for="nd">Nama paparan</label><input class="t" id="nd" maxlength="50">' +
    '<label for="nr">Peranan</label><select id="nr"><option value="member">Ahli (Member)</option><option value="owner">Pemilik (Owner)</option></select>' +
    '<label for="np">Kata laluan awal (8 hingga 128 aksara)</label><input class="t" type="password" id="np" autocomplete="new-password" maxlength="128">' +
    '<p class="small lerr" id="uerr" role="alert"></p><button type="submit" class="go">Tambah</button></form></div>' + activityCard() + pw;
}
const ROLE_MS = { owner: "Pemilik", member: "Ahli" };
function loadAccountData() {
  if (currentTab !== ACCOUNT_TAB || !isOwner()) return;
  api.get("users.list").then(j => {
    const el = $("ulist");
    if (!el) return;
    if (j.status === 401) { showLogin(); return; }
    if (!j.ok) { el.textContent = "Gagal memuat senarai pengguna."; return; }
    el.innerHTML = (j.users || []).map(u => {
      const me = USER && u.id === USER.id;
      return '<div class="u"><div class="nm"><b>' + esc(u.display_name) + "</b> <span>@" + esc(u.username) + "</span>" +
        '<span class="badge">' + esc(ROLE_MS[u.role] || u.role) + "</span>" + (u.active ? "" : '<span class="badge off">Tidak aktif</span>') + (me ? ' <span class="badge">Anda</span>' : "") + "</div>" +
        '<button type="button" class="ib txt" data-ua="reset_password" data-u="' + esc(u.username) + '">Set semula</button>' +
        (u.active ? '<button type="button" class="ib txt" data-ua="deactivate" data-u="' + esc(u.username) + '">Nyahaktif</button>' : "") +
        '<button type="button" class="ib txt danger" data-ua="delete" data-u="' + esc(u.username) + '">Padam</button></div>';
    }).join("") || "Tiada pengguna.";
  }).catch(() => { const el = $("ulist"); if (el) el.textContent = "Sambungan gagal."; });
  api.get("migrate.status").then(j => {
    const el = $("mstat");
    if (!el || !j.ok) { if (el) el.textContent = "Gagal memuat status migrasi."; return; }
    if (!j.migrated_at) {
      el.innerHTML = "Data lama belum dipindahkan ke sistem baharu." +
        '<div style="margin-top:8px"><button type="button" class="ib txt" data-mig="dry">Cuba dulu (tiada perubahan)</button> <button type="button" class="ib txt danger" data-mig="run">Migrasi data</button></div>';
    } else if (!j.confirmed) {
      el.innerHTML = "Data dipindahkan pada " + esc(fmtKL(j.migrated_at)) + ". Item tidak dipadankan: " + esc(j.unmapped_count) + "." +
        '<div style="margin-top:8px">Semak semua tab. Jika semuanya betul, sahkan. <button type="button" class="ib txt" data-mig="confirm">Sahkan migrasi</button></div>';
    } else {
      el.textContent = "Migrasi selesai dan disahkan (" + fmtKL(j.migrated_at) + "). Data lama disimpan sebagai sandaran.";
    }
  }).catch(() => { const el = $("mstat"); if (el) el.textContent = "Sambungan gagal."; });
}
function migReport(r) {
  return "Kumpulan dicipta: " + r.groups_created + " · Item dicipta: " + r.items_created + " · Nilai dipindah: " + r.mapped +
    " · Tidak dipadankan: " + r.unmapped + ((r.unmapped_keys || []).length ? " (" + r.unmapped_keys.join(", ") + ")" : "") +
    (r.already_migrated ? " · Sudah dipindahkan sebelum ini." : "") + (r.rolled_back ? " · Percubaan sahaja, tiada perubahan disimpan." : "");
}
function runMigration(kind) {
  const res = $("mres");
  const go = () => {
    if (res) res.textContent = "Sedang diproses…";
    const action = kind === "confirm" ? "migrate.confirm" : "migrate";
    api.post(action, kind === "confirm" ? {} : { dry_run: kind === "dry" }).then(j => {
      if (j.status === 401) { showLogin(); return; }
      if (!j.ok) { if (res) res.textContent = j.message || (j.error === "not_migrated" ? "Belum dipindahkan." : "Migrasi gagal. Tiada perubahan dibuat."); return; }
      if (kind === "confirm") { if (res) res.textContent = "Migrasi disahkan."; loadAccountData(); return; }
      if (res) res.textContent = migReport(j.result || {});
      if (kind === "run") { reloadState(); }
      loadAccountData();
    }).catch(() => { if (res) res.textContent = "Sambungan gagal. Tiada perubahan dibuat."; });
  };
  if (kind === "run") confirmDialog("Pindahkan data lama ke sistem baharu sekarang? Data lama tidak dipadam.", "Migrasi").then(ok => { if (ok) go(); });
  else go();
}
function userAction(act, username) {
  const msgs = { deactivate: "Nyahaktifkan pengguna @" + username + "? Dia akan dilog keluar.", delete: "Padam pengguna @" + username + "? Tindakan ini tidak boleh dibatalkan." };
  const send = body => api.post("users." + act, body).then(j => {
    if (j.status === 401) { showLogin(); return; }
    if (j.ok) { showError(act === "reset_password" ? "Kata laluan @" + username + " ditukar." : "Selesai."); loadAccountData(); return; }
    if (j.status === 409) showError(j.error === "last_owner" || /owner/i.test(j.error || "") ? "Mesti ada sekurang-kurangnya seorang Pemilik aktif." : "Tindakan tidak dibenarkan.");
    else if (j.status === 400) showError("Kata laluan mesti 8 hingga 128 aksara.");
    else showError("Gagal: cuba lagi.");
  }).catch(() => showError("Sambungan gagal."));
  if (act === "reset_password") {
    const p = window.prompt("Kata laluan baharu untuk @" + username + " (8 hingga 128 aksara):", "");
    if (p == null) return;
    if (p.length < 8 || p.length > 128) { showError("Kata laluan mesti 8 hingga 128 aksara."); return; }
    send({ username: username, password: p });
    return;
  }
  confirmDialog(msgs[act], act === "delete" ? "Padam" : "Nyahaktif").then(ok => { if (ok) send({ username: username }); });
}
document.addEventListener("click", e => {
  const ua = e.target.closest("[data-ua]");
  if (ua) { userAction(ua.getAttribute("data-ua"), ua.getAttribute("data-u")); return; }
  const mg = e.target.closest("[data-mig]");
  if (mg) runMigration(mg.getAttribute("data-mig"));
});
document.addEventListener("submit", e => {
  if (e.target.id === "uf") {
    e.preventDefault();
    const body = { username: $("nu").value.trim(), display_name: $("nd").value.trim(), role: $("nr").value, password: $("np").value }, err = $("uerr");
    if (!/^[A-Za-z0-9._-]{3,30}$/.test(body.username)) { err.textContent = "Nama pengguna 3 hingga 30 aksara (huruf, nombor, . - _)."; return; }
    if (!body.display_name || body.display_name.length > 50) { err.textContent = "Nama paparan 1 hingga 50 aksara."; return; }
    if (body.password.length < 8 || body.password.length > 128) { err.textContent = "Kata laluan 8 hingga 128 aksara."; return; }
    err.textContent = "";
    api.post("users.create", body).then(j => {
      if (j.status === 401) { showLogin(); return; }
      if (j.ok) { e.target.reset(); showError("Pengguna @" + body.username + " ditambah."); loadAccountData(); return; }
      err.textContent = j.status === 409 ? "Nama pengguna sudah wujud." : j.status === 400 ? "Maklumat tidak sah." : "Gagal: cuba lagi.";
    }).catch(() => { err.textContent = "Sambungan gagal."; });
  } else if (e.target.id === "cpf") {
    e.preventDefault();
    const cur = $("cpo").value, nw = $("cpn").value, err = $("cperr");
    if (nw.length < 8 || nw.length > 128) { err.textContent = "Kata laluan baharu mesti 8 hingga 128 aksara."; return; }
    err.textContent = "";
    api.post("password.change", { current_password: cur, new_password: nw }).then(j => {
      if (j.status === 401) { showLogin(); return; }
      if (j.ok) { e.target.reset(); err.textContent = ""; showError("Kata laluan ditukar."); return; }
      err.textContent = j.status === 403 ? "Kata laluan semasa salah." : j.error === "new_password must differ" ? "Kata laluan baharu mesti berbeza." : "Kata laluan baharu tidak sah.";
    }).catch(() => { err.textContent = "Sambungan gagal."; });
  }
});

function eventCard() {
  const f = (key, label, type) => '<div><label class="f" for="s_' + key + '">' + label + '</label><input class="t" id="s_' + key + '" type="' + type + '" data-s="' + key + '" value="' + esc(setting(key)) + '"' + (type === "text" ? ' maxlength="200"' : "") + "></div>";
  let legacy = "";
  if (setting("sd")) legacy += '<div class="small">Tarikh Sanding (lama): ' + esc(setting("sd")) + "</div>";
  if (setting("st")) legacy += '<div class="small">Tema Sanding (lama): ' + esc(setting("st")) + "</div>";
  let last = null;
  Object.keys(SETTINGS).forEach(k => {
    const s = SETTINGS[k];
    if (s && s.updated_by_name && s.updated_at && (!last || s.updated_at > last.updated_at)) last = s;
  });
  return '<div class="card evt"><h2>Maklumat Majlis</h2><div class="grid">' +
    f("akad_date", "Akad Nikah", "date") + f("recep_date", "Tarikh Resepsi", "date") +
    f("theme", "Tema", "text") + f("venue", "Tempat", "text") + "</div>" + legacy +
    '<div class="tip" id="dl"></div>' + attrLine(last) + "</div>";
}
function budgetCard() {
  const t = budgetTotals();
  const per = groupsOf("tempahan").map(g => {
    const m = budgetTotals(g.id);
    return m[0] || m[1] ? '<div class="small">' + esc(g.label) + ": Jumlah " + rm(m[0]) + " · Dibayar " + rm(m[1]) + " · Baki " + rm(m[2]) + "</div>" : "";
  }).join("");
  return '<div class="card"><h2>Bajet Tempahan</h2><div class="tot"><div><span class="small">Jumlah</span><b id="t0">' + rm(t[0]) +
    '</b></div><div><span class="small">Dibayar</span><b id="t1">' + rm(t[1]) + '</b></div><div><span class="small">Baki</span><b id="t2">' + rm(t[2]) + "</b></div></div>" +
    per + exportBar() + "</div>";
}
function exportBar() {
  return '<div class="xbar"><button type="button" class="ib txt" data-act="print">🖨 Cetak / Simpan PDF</button>' +
    '<button type="button" class="ib txt" data-act="xlsx">📊 Eksport Excel</button></div>';
}
function barangCard() {
  if (BARANG_FILTER !== "all" && !GROUPS[BARANG_FILTER]) BARANG_FILTER = "all";
  const t = barangTotals(BARANG_FILTER === "all" ? null : BARANG_FILTER);
  const chip = (id, label) => '<button type="button" class="chip' + (BARANG_FILTER === id ? " on" : "") + '" data-act="barang-filter" data-id="' + esc(id) + '">' + esc(label) + "</button>";
  const chips = '<div class="chips" role="tablist">' + groupsOf("barangan").map(g => chip(g.id, g.label)).join("") + chip("all", "Semua") + "</div>";
  const title = BARANG_FILTER === "all" ? "Belanja Barangan" : "Belanja: " + GROUPS[BARANG_FILTER].label;
  return chips + '<div class="card"><h2>' + esc(title) + '</h2><div class="tot" style="grid-template-columns:1fr 1fr"><div><span class="small">Jumlah harga</span><b id="bt">' + rm(t[0]) +
    '</b></div><div><span class="small">Dah dibeli</span><b id="bd">' + rm(t[1]) + '</b></div></div><p class="small">Tick bila dah siap; tarikh hari ini diisi automatik dan boleh diubah.</p></div>';
}
function guideCard() {
  return '<div class="card"><h2>Cara Isi Borang Nikah Melalui SPPIM</h2><ol class="st">' +
    GUIDE.map(g => "<li><b>" + esc(g[0]) + '</b><br><span class="small">' + esc(g[1]) + "</span></li>").join("") + "</ol>" +
    '<div class="tip"><b>Tips:</b> Semak bilangan salinan setiap borang, pastikan maklumat tepat sebelum cetak, dan jika ayah masih hidup serta layak, boleh guna wali bapa sendiri. Bayaran dan keperluan dokumen mungkin berbeza mengikut pejabat agama.</div></div>';
}

function render() {
  let h = "";
  if (currentTab === 0) h = eventCard() + budgetCard() + sectionCards("ringkasan", true);
  else if (currentTab === 1) h = sectionCards("dokumen", true);
  else if (currentTab === 2) h = tempahanHead() + sectionCards("tempahan", false);
  else if (currentTab === 3) h = barangCard() + sectionCards("barangan", true);
  else if (currentTab === ACCOUNT_TAB && USER) h = accountView();
  else { if (currentTab === ACCOUNT_TAB) currentTab = 4; h = guideCard(); }
  document.getElementById("main").innerHTML = h;
  document.getElementById("nav").innerHTML = (USER ? tabLabels() : TABS).map((t, i) =>
    '<button class="' + (i === currentTab ? "on" : "") + '" data-tab="' + i + '">' + esc(t) + "</button>").join("");
  const who = document.getElementById("who");
  if (who) who.textContent = USER ? (USER.display_name || USER.username) + " ·" : "";
  if (currentTab === ACCOUNT_TAB) { loadAccountData(); ACT_BEFORE = null; loadActivity(false); }
  renderHeader();
  renderTip();
  renderOverall();
}
function renderHeader() {
  const ak = fmtDate(setting("akad_date")), rc = fmtDate(setting("recep_date"));
  document.getElementById("hdr1").textContent = "Akad Nikah · " + (ak || "-") + (rc ? " · Resepsi " + rc : "") + " · Tema " + setting("theme");
  document.getElementById("hdr2").textContent = setting("venue");
  const d = daysToAkad(), c = document.getElementById("count");
  c.textContent = d === null ? "" : d > 0 ? d + " hari lagi menuju akad nikah" : d === 0 ? "Hari ini hari akad nikah!" : "Selamat pengantin baharu!";
}
function renderTip() {
  const el = document.getElementById("dl");
  if (!el) return;
  const t = ymdToUTC(setting("akad_date"));
  if (isNaN(t)) { el.textContent = ""; return; }
  const from = new Date(t - 90 * 864e5).toLocaleDateString("ms-MY", { day: "numeric", month: "long", year: "numeric", timeZone: "UTC" });
  el.innerHTML = "Tempoh hantar borang: dalam 90 hari dari tarikh nikah, iaitu dari sekitar <b>" + esc(from) + "</b>. Keputusan HIV sah 6 bulan, jadi elakkan buat terlalu awal.";
}
function renderOverall() {
  const p = progressOf(liveItems()), pc = p[1] ? Math.round(p[0] / p[1] * 100) : 0;
  document.getElementById("ovtxt").textContent = "· " + p[0] + " / " + p[1] + " (" + pc + "%)";
  document.getElementById("ovbar").style.width = pc + "%";
}
/** Cheap in-place update while typing numbers (no re-render, keeps focus). */
function refreshDerived() {
  const t = budgetTotals(), b = barangTotals(BARANG_FILTER === "all" ? null : BARANG_FILTER), set = (id, v) => { const e = document.getElementById(id); if (e) e.textContent = rm(v); };
  set("t0", t[0]); set("t1", t[1]); set("t2", t[2]); set("bt", b[0]); set("bd", b[1]);
  const m = budgetTotals(TEMP_FILTER === "all" ? null : TEMP_FILTER);
  set("m0", m[0]); set("m1", m[1]); set("m2", m[2]);
  document.querySelectorAll("[data-b]").forEach(e => {
    const i = ITEMS[e.getAttribute("data-b")];
    if (i) e.innerHTML = balHtml(i);
  });
}
function renderKeepScroll() { const y = window.scrollY; render(); window.scrollTo(0, y); }

/* ===== 6. Actions ===== */
/* ===== 6a. Save queue: debounced autosave, offline queue, conflicts (Req 9, 10) =====
 * Every item change goes through QUEUE, persisted in localStorage "wc2_queue_<uid>" before it is sent.
 * One request in flight at a time; entries are sent in order with the item's current revision. */
const FIELD_LABEL = { c: "Siap", a: "Jumlah", d: "Bayaran 1", b2: "Bayaran 2", b3: "Bayaran 3", b4: "Bayaran 4", pr: "Keutamaan", dt: "Tarikh siap", p: "Harga" };
const DEBOUNCE_MS = 500, RETRY_MS = 15000, LS_LAST = "wc2_last_user";
const DEBOUNCE = {};
let QUEUE = [], flushing = false, retryTimer = null, STATE_FRESH = false;

function lsGet(k, d) { try { const v = localStorage.getItem(k); return v ? JSON.parse(v) : d; } catch (e) { return d; } }
function lsSet(k, v) { try { localStorage.setItem(k, JSON.stringify(v)); } catch (e) { /* quota / private mode */ } }
function lsDel(k) { try { localStorage.removeItem(k); } catch (e) { /* ignore */ } }
function qKey() { return USER && USER.id ? "wc2_queue_" + USER.id : null; }
function persistQueue() { const k = qKey(); if (k) lsSet(k, QUEUE); }
function loadQueue() { const k = qKey(); const q = k ? lsGet(k, []) : []; QUEUE = Array.isArray(q) ? q : []; }

/**
 * Pure: add {fields} for item id to queue. Same item+field keeps only the latest value; order is kept.
 * When lockHead is true the first entry (in flight) is never modified.
 */
function coalesce(queue, id, fields, lockHead) {
  const q = queue.map(e => ({ id: e.id, fields: Object.assign({}, e.fields), ts: e.ts }));
  Object.keys(fields).forEach(f => {
    q.forEach((e, i) => { if (e.id === id && !(lockHead && i === 0)) delete e.fields[f]; });
  });
  const out = q.filter((e, i) => (lockHead && i === 0) || Object.keys(e.fields).length);
  const last = out[out.length - 1];
  if (last && last.id === id && !(lockHead && out.length === 1)) Object.assign(last.fields, fields);
  else out.push({ id: id, fields: Object.assign({}, fields), ts: Date.now() });
  return out;
}

/** Remove other users' cached data and the v1 cache when a different user signs in (Req 10.9). */
function onUserKnown(user) {
  if (!user || !user.id) return;
  const prev = lsGet(LS_LAST, null);
  if (prev && prev !== user.id) {
    try {
      Object.keys(localStorage).filter(k => k.indexOf("wc2_") === 0 && k.slice(-prev.length - 1) === "_" + prev).forEach(lsDel);
    } catch (e) { /* ignore */ }
  }
  lsDel("wc1");
  lsSet(LS_LAST, user.id);
}
function cacheState() {
  if (!USER || !USER.id || !STATE_FRESH) return;
  lsSet("wc2_state_" + USER.id, { groups: Object.values(GROUPS), items: Object.values(ITEMS), settings: SETTINGS, sync_position: SYNC_POS, user: USER });
}
/** Show still-queued local edits on top of freshly loaded server state. */
function overlayQueue() {
  QUEUE.forEach(e => { const it = ITEMS[e.id]; if (it) Object.assign(it.data, e.fields); });
}

function saveItem(id, fields) {
  const it = ITEMS[id];
  if (!it) return;
  Object.keys(fields).forEach(k => {
    it.data[k] = fields[k];
    clearTimeout(DEBOUNCE[id + ":" + k]);
    delete DEBOUNCE[id + ":" + k];
  });
  QUEUE = coalesce(QUEUE, id, fields, flushing);
  persistQueue();
  cacheState();
  flush();
}
/** 500 ms after the last edit of this field (restarted on every edit). */
function saveItemDebounced(id, f, v) {
  const k = id + ":" + f;
  clearTimeout(DEBOUNCE[k]);
  DEBOUNCE[k] = setTimeout(() => { delete DEBOUNCE[k]; saveItem(id, { [f]: v }); }, DEBOUNCE_MS);
}
function scheduleRetry() {
  clearTimeout(retryTimer);
  retryTimer = setTimeout(() => { if (STATE_FRESH) flush(); else boot(); }, RETRY_MS);
}
function dropHead() { QUEUE.shift(); persistQueue(); }

function flush() {
  if (flushing || !USER || !STATE_FRESH) return;
  if (!QUEUE.length) { setSync("Disimpan ✓", "ok"); return; }
  const e = QUEUE[0], it = ITEMS[e.id];
  if (!it) { dropHead(); flush(); return; }
  flushing = true;
  setSync("Menyimpan…");
  api.post("item.save", { id: e.id, revision: it.revision || 0, fields: e.fields }).then(j => {
    flushing = false;
    if (j.status === 401) { showLogin(); return; }
    if (j.ok) { dropHead(); afterSave(e.id, j.revision); flush(); return; }
    if (j.status === 409) {
      dropHead();
      afterSave(e.id, j.revision);
      queueConflicts(e.id, e.fields, j.rejected || {});
      flush();
      return;
    }
    if (j.status === 400) { dropHead(); showError("Perubahan untuk \u201C" + it.label + "\u201D tidak sah dan dibuang."); flush(); return; }
    if (j.status === 404) { dropHead(); showError("Item telah dipadam; perubahan dibuang."); flush(); return; }
    setSync("Gagal simpan, cuba lagi", "err");
    scheduleRetry();
  }).catch(() => {
    flushing = false;
    setSync("Offline: disimpan dalam peranti sahaja", "err");
    scheduleRetry();
  });
}

/** Update revision + attribution; avoid a full re-render while the user is typing in a field. */
function afterSave(id, revision) {
  const it = ITEMS[id];
  if (!it) return;
  if (revision != null) it.revision = revision;
  if (USER) { it.updated_by_name = USER.display_name || USER.username; it.updated_at = new Date().toISOString(); }
  cacheState();
  const a = document.activeElement;
  if (a && a.tagName === "INPUT" && a.type !== "checkbox") { patchAttr(id); refreshDerived(); renderOverall(); }
  else renderKeepScroll();
}
function patchAttr(id) {
  const it = ITEMS[id];
  const el = document.querySelector('[data-id="' + (window.CSS && CSS.escape ? CSS.escape(id) : id) + '"]');
  const row = el && el.closest(".it, .v");
  const body = row && row.querySelector(".body");
  if (!it || !body) return;
  const old = body.querySelector(".attr");
  if (old) old.remove();
  body.insertAdjacentHTML("beforeend", attrLine(it));
}

/* Conflict dialogs, one at a time (Req 9.15-9.17). */
const CONFLICTS = [];
let conflictOpen = false;
function queueConflicts(id, mine, rejected) {
  Object.keys(rejected).forEach(f => CONFLICTS.push({ id: id, f: f, mine: mine[f], their: rejected[f] || {} }));
  nextConflict();
}
function fmtVal(f, v) {
  if (f === "c") return v ? "✓" : "✗";
  if (v == null || v === "") return "-";
  if (f === "dt") return fmtDate(v) || String(v);
  return rm(v);
}
/** Promise<boolean>: true = second button ("Guna nilai saya"). Esc / backdrop = first button. */
function choiceDialog(title, message, firstLabel, secondLabel) {
  return new Promise(resolve => {
    const ov = document.createElement("div");
    ov.className = "modal";
    ov.innerHTML = '<div class="dlg" role="dialog" aria-modal="true" aria-labelledby="chT" aria-describedby="chM"><h2 id="chT" style="margin:0 0 8px;font-size:18px"></h2><p id="chM"></p>' +
      '<div class="dlgb"><button type="button" class="ib txt" data-r="0"></button><button type="button" class="ib txt" data-r="1"></button></div></div>';
    ov.querySelector("#chT").textContent = title;
    ov.querySelector("#chM").textContent = message;
    ov.querySelector('[data-r="0"]').textContent = firstLabel;
    ov.querySelector('[data-r="1"]').textContent = secondLabel;
    const done = v => { document.removeEventListener("keydown", onKey, true); ov.remove(); resolve(v); };
    const onKey = e => { if (e.key === "Escape") { e.preventDefault(); done(false); } };
    ov.addEventListener("click", e => {
      if (e.target === ov) { done(false); return; }
      const b = e.target.closest("[data-r]");
      if (b) done(b.getAttribute("data-r") === "1");
    });
    document.addEventListener("keydown", onKey, true);
    document.body.appendChild(ov);
    ov.querySelector('[data-r="0"]').focus();
  });
}
function nextConflict() {
  if (conflictOpen || !CONFLICTS.length) return;
  const c = CONFLICTS.shift(), it = ITEMS[c.id];
  if (!it) { nextConflict(); return; }
  conflictOpen = true;
  const who = c.their.by_name || "Pengguna lain";
  const msg = who + " telah menukar " + (FIELD_LABEL[c.f] || c.f) + " untuk \u201C" + it.label + "\u201D kepada " +
    fmtVal(c.f, c.their.value) + ". Nilai anda: " + fmtVal(c.f, c.mine) + ".";
  choiceDialog("Perubahan bertembung", msg, "Guna nilai dia", "Guna nilai saya").then(useMine => {
    conflictOpen = false;
    if (useMine) {
      saveItem(c.id, { [c.f]: c.mine }); // flusher sends it with the revision returned by the 409
    } else {
      it.data[c.f] = c.their.value;
      it.field_rev = it.field_rev || {};
      it.field_rev[c.f] = { rev: c.their.rev, by_name: c.their.by_name };
      cacheState();
      renderKeepScroll();
    }
    nextConflict();
  });
}
window.addEventListener("online", () => { if (STATE_FRESH) flush(); else boot(); });

/* ===== 6c. Sync polling (Req 9.1-9.8, 9.18-9.20) =====
 * Every 10 s after the previous poll completes, only while the tab is visible; one poll in flight. */
const SYNC_MS = 10000, SYNC_TIMEOUT_MS = 8000;
let syncTimer = null, syncing = false;

function syncSchedule(ms) {
  clearTimeout(syncTimer);
  if (!USER || !STATE_FRESH || document.hidden) return;
  syncTimer = setTimeout(syncPoll, ms == null ? SYNC_MS : ms);
}
function syncStop() { clearTimeout(syncTimer); syncTimer = null; }

/** Merge a server row, keeping the focused field's local value and any queued local edits. */
function mergeItem(row, focus) {
  row.data = row.data || {};
  const cur = ITEMS[row.id];
  if (cur && focus && focus.id === row.id && focus.f && cur.data[focus.f] !== undefined) row.data[focus.f] = cur.data[focus.f];
  QUEUE.forEach(e => { if (e.id === row.id) Object.assign(row.data, e.fields); });
  ITEMS[row.id] = row;
}
function applySync(j) {
  const a = document.activeElement;
  const focus = a && a.getAttribute ? { id: a.getAttribute("data-id"), f: a.getAttribute("data-f") } : null;
  (j.groups || []).forEach(g => { GROUPS[g.id] = g; });
  (j.items || []).forEach(i => mergeItem(i, focus));
  Object.keys(j.settings || {}).forEach(k => { SETTINGS[k] = j.settings[k]; });
  (j.deletions || []).forEach(d => {
    if (d.type === "group") {
      delete GROUPS[d.id];
      Object.values(ITEMS).forEach(i => { if (i.group_id === d.id) delete ITEMS[i.id]; });
    } else delete ITEMS[d.id];
  });
  if (typeof j.position === "number") SYNC_POS = j.position;
  let attChanged = false;
  if (j.attachment_counts) {
    const nc = j.attachment_counts;
    attChanged = JSON.stringify(nc) !== JSON.stringify(ATT);
    ATT = nc;
  }
  const changed = (j.groups || []).length + (j.items || []).length + Object.keys(j.settings || {}).length + (j.deletions || []).length + (attChanged ? 1 : 0);
  if (!changed) return;
  cacheState();
  // Do not re-render while the user types in a text/number/date field: patch derived values only.
  if (a && a.tagName === "INPUT" && a.type !== "checkbox" && document.getElementById("main").contains(a)) {
    refreshDerived(); renderOverall(); renderHeader();
  } else renderKeepScroll();
}
function syncPoll() {
  if (syncing || !USER || !STATE_FRESH || document.hidden) return;
  syncing = true;
  const ctl = window.AbortController ? new AbortController() : null;
  const to = setTimeout(() => { if (ctl) ctl.abort(); }, SYNC_TIMEOUT_MS);
  fetch(API_BASE + "sync&since=" + encodeURIComponent(SYNC_POS), { credentials: "same-origin", signal: ctl ? ctl.signal : undefined })
    .then(r => r.json().catch(() => ({})).then(j => { j.status = r.status; return j; }))
    .then(j => {
      clearTimeout(to); syncing = false;
      if (j.status === 401) { syncStop(); showLogin(); return; }
      if (!j.ok) { syncSchedule(); return; }
      applySync(j);
      syncSchedule(j.more ? 0 : SYNC_MS);
    })
    .catch(() => { clearTimeout(to); syncing = false; syncSchedule(); }); // network/timeout: silent retry
}
document.addEventListener("visibilitychange", () => {
  if (document.hidden) syncStop();
  else syncSchedule(300);
});

function saveSetting(key, value) {
  setSync("Menyimpan…");
  return api.post("settings.save", { values: { [key]: value } }).then(j => {
    if (j.status === 401) { showLogin(); return; }
    if (j.ok) {
      const vals = j.values || { [key]: value }, revs = j.revisions || {};
      Object.keys(vals).forEach(k => {
        const old = SETTINGS[k] || {};
        SETTINGS[k] = {
          value: vals[k], revision: revs[k] != null ? revs[k] : old.revision,
          updated_by_name: USER ? (USER.display_name || USER.username) : old.updated_by_name, updated_at: new Date().toISOString()
        };
      });
      setSync("Disimpan ✓", "ok");
    } else {
      setSync("Gagal simpan: nilai tidak sah", "err");
    }
    render();
  }).catch(() => setSync("Offline: perubahan belum disimpan", "err"));
}

function reloadState(keepMsg) {
  return api.get("state").then(j => {
    if (j.status === 401) { showLogin(); return; }
    if (!j.ok) { setSync("Pelayan tidak dapat dihubungi", "err"); return; }
    applyFreshState(j);
    if (!keepMsg && !QUEUE.length) setSync("Disimpan ✓", "ok");
    renderKeepScroll();
    flush();
  }).catch(() => setSync("Offline: disimpan dalam peranti sahaja", "err"));
}

/* ===== 6d. Login page, first-run setup (Req 5.3, 5.17, 7) ===== */
let lockTimer = null;
function $(id) { return document.getElementById(id); }
/** POST with a timeout; rejects on network failure or after ms. */
function postTimeout(action, body, ms) {
  const ctl = window.AbortController ? new AbortController() : null;
  const to = setTimeout(() => { if (ctl) ctl.abort(); }, ms);
  return fetch(API_BASE + action, {
    method: "POST", credentials: "same-origin", headers: { "Content-Type": "application/json" },
    body: JSON.stringify(body), signal: ctl ? ctl.signal : undefined
  }).then(r => r.json().catch(() => ({})).then(j => { clearTimeout(to); j.status = r.status; return j; }),
    e => { clearTimeout(to); throw e; });
}
function showLogin(msg) {
  syncStop();
  $("setup").classList.add("hide");
  $("login").classList.remove("hide");
  $("lerr").textContent = msg || "";
  ($("un").value ? $("pw") : $("un")).focus();
}
function showSetup() {
  syncStop();
  $("login").classList.add("hide");
  $("setup").classList.remove("hide");
  $("slp").focus();
}
function hideAuth() { $("login").classList.add("hide"); $("setup").classList.add("hide"); }
function lockCountdown(sec) {
  clearInterval(lockTimer);
  let left = Math.max(1, Math.min(300, Math.ceil(sec)));
  const btn = $("lbtn"), tick = () => {
    const m = Math.floor(left / 60), s = left % 60;
    $("lerr").textContent = "Terlalu banyak percubaan. Cuba lagi dalam " + m + " minit " + s + " saat.";
    if (left-- <= 0) { clearInterval(lockTimer); btn.disabled = false; $("lerr").textContent = ""; }
  };
  btn.disabled = true;
  tick();
  lockTimer = setInterval(tick, 1000);
}
function login(ev) {
  ev.preventDefault();
  const u = $("un"), p = $("pw"), btn = $("lbtn");
  if (btn.disabled) return;
  if (!u.value.trim() || !p.value) { $("lerr").textContent = "Isi nama pengguna dan kata laluan."; return; }
  btn.disabled = true;
  $("lerr").textContent = "";
  postTimeout("login", { username: u.value.trim(), password: p.value }, 10000).then(j => {
    btn.disabled = false;
    if (j.ok) { p.value = ""; hideAuth(); boot(); return; }
    p.value = "";
    if (j.status === 429) { lockCountdown(j.retry_after || 300); return; }
    if (j.status === 401) { $("lerr").textContent = "Kata laluan salah."; p.focus(); return; }
    $("lerr").textContent = "Sambungan gagal. Cuba lagi.";
  }).catch(() => { btn.disabled = false; $("lerr").textContent = "Sambungan gagal. Semak internet dan cuba lagi."; });
}
function setup(ev) {
  ev.preventDefault();
  const btn = $("sbtn"), err = $("serr");
  const owners = [1, 2].map(n => ({ username: $("s" + n + "u").value.trim(), display_name: $("s" + n + "d").value.trim(), password: $("s" + n + "p").value }));
  for (let n = 0; n < 2; n++) {
    const o = owners[n];
    if (!/^[A-Za-z0-9._-]{3,30}$/.test(o.username)) { err.textContent = "Pemilik " + (n + 1) + ": nama pengguna 3 hingga 30 aksara (huruf, nombor, . - _)."; return; }
    if (!o.display_name || o.display_name.length > 50) { err.textContent = "Pemilik " + (n + 1) + ": nama paparan 1 hingga 50 aksara."; return; }
    if (o.password.length < 8 || o.password.length > 128) { err.textContent = "Pemilik " + (n + 1) + ": kata laluan 8 hingga 128 aksara."; return; }
  }
  if (owners[0].username.toLowerCase() === owners[1].username.toLowerCase()) { err.textContent = "Nama pengguna mesti berbeza."; return; }
  btn.disabled = true; err.textContent = "";
  postTimeout("bootstrap", { legacy_password: $("slp").value, owners: owners }, 15000).then(j => {
    btn.disabled = false;
    if (j.ok) { ["slp", "s1p", "s2p"].forEach(id => { $(id).value = ""; }); hideAuth(); boot(); return; }
    if (j.status === 409) { err.textContent = "Akaun sudah disediakan. Sila log masuk."; setTimeout(() => showLogin(), 1500); return; }
    if (j.status === 401) { err.textContent = "Kata laluan lama salah."; return; }
    if (j.status === 429) { err.textContent = "Terlalu banyak percubaan. Cuba lagi dalam " + Math.ceil((j.retry_after || 300) / 60) + " minit."; return; }
    if (j.status === 400) { err.textContent = "Maklumat tidak sah: " + (j.error || "semak semula."); return; }
    err.textContent = "Gagal menyediakan akaun. Cuba lagi.";
  }).catch(() => { btn.disabled = false; err.textContent = "Sambungan gagal. Cuba lagi."; });
}
function logout() {
  api.post("logout").catch(() => null).then(() => {
    clearStore();
    $("main").innerHTML = "";
    $("pw").value = "";
    render();
    showLogin();
  });
}
$("pwtog").addEventListener("click", () => {
  const p = $("pw"), b = $("pwtog"), show = p.type === "password";
  p.type = show ? "text" : "password";
  b.setAttribute("aria-pressed", show ? "true" : "false");
  b.setAttribute("aria-label", show ? "Sembunyi kata laluan" : "Tunjuk kata laluan");
});
$("sf").addEventListener("submit", setup);

/* ===== 6b. Edit actions: confirm dialog, undo toast, optimistic structure edits ===== */
const MSG_GENERIC = "Gagal: cuba lagi.", MSG_LABEL = "Label mesti 1 hingga 120 aksara.";
/** Malay error text for a failed response (or a network failure when j is null). */
function errText(j) {
  if (j && j.status === 400 && /label/i.test(String(j.error || ""))) return MSG_LABEL;
  return MSG_GENERIC;
}
function failed(j) {
  if (j && j.status === 401) { showLogin(); return; }
  showError(errText(j));
}
let errTimer = null;
function showError(msg) {
  let el = document.getElementById("errtoast");
  if (!el) {
    el = document.createElement("div");
    el.id = "errtoast"; el.className = "toast err"; el.setAttribute("role", "alert");
    document.body.appendChild(el);
  }
  el.textContent = msg; el.hidden = false;
  clearTimeout(errTimer);
  errTimer = setTimeout(() => { el.hidden = true; }, 6000);
}

/** Promise<boolean>: true = confirmed. Esc / Batal / backdrop = false. */
function confirmDialog(message, okLabel) {
  return new Promise(resolve => {
    const prev = document.activeElement;
    const ov = document.createElement("div");
    ov.className = "modal";
    ov.innerHTML = '<div class="dlg" role="dialog" aria-modal="true" aria-labelledby="dlgmsg"><p id="dlgmsg"></p>' +
      '<div class="dlgb"><button type="button" class="ib txt" data-r="0">Batal</button><button type="button" class="ib txt danger" data-r="1"></button></div></div>';
    ov.querySelector("#dlgmsg").textContent = message;
    ov.querySelector('[data-r="1"]').textContent = okLabel || "Padam";
    const done = v => {
      document.removeEventListener("keydown", onKey, true);
      ov.remove();
      if (prev && prev.focus && document.contains(prev)) prev.focus();
      resolve(v);
    };
    const onKey = e => {
      if (e.key === "Escape") { e.preventDefault(); done(false); }
      else if (e.key === "Tab") {
        const bs = ov.querySelectorAll("button");
        const first = bs[0], last = bs[bs.length - 1];
        if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
        else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
      }
    };
    ov.addEventListener("click", e => {
      if (e.target === ov) done(false);
      const b = e.target.closest("[data-r]");
      if (b) done(b.getAttribute("data-r") === "1");
    });
    document.addEventListener("keydown", onKey, true);
    document.body.appendChild(ov);
    ov.querySelector('[data-r="0"]').focus();
  });
}

let undoTimer = null;
function hideUndo() {
  clearTimeout(undoTimer);
  const el = document.getElementById("undotoast");
  if (el) el.hidden = true;
}
/** One undo toast at a time; a new one replaces the previous (earlier delete stays deleted). */
function showUndo(text, onUndo) {
  let el = document.getElementById("undotoast");
  if (!el) {
    el = document.createElement("div");
    el.id = "undotoast"; el.className = "toast"; el.setAttribute("role", "status");
    document.body.appendChild(el);
  }
  el.innerHTML = '<span></span> · <button type="button" class="ib txt">Batal</button>';
  el.firstChild.textContent = text;
  el.querySelector("button").onclick = () => { hideUndo(); onUndo(); };
  el.hidden = false;
  clearTimeout(undoTimer);
  undoTimer = setTimeout(() => { el.hidden = true; }, 10000);
}

function hasData(i) {
  const d = i.data || {};
  const set = v => v !== null && v !== undefined && v !== "";
  return d.c === true || set(d.a) || set(d.d) || set(d.p) || set(d.dt);
}
function cleanLabel(v) {
  const s = String(v == null ? "" : v).trim();
  return s.length >= 1 && s.length <= 120 ? s : null;
}
function applyPositions(list) {
  (list || []).forEach(p => {
    const e = ITEMS[p.id] || GROUPS[p.id];
    if (e) e.position = p.position;
  });
}

function addItem(groupId, raw) {
  const g = GROUPS[groupId], label = cleanLabel(raw);
  if (!g) return;
  if (label === null) { showError(MSG_LABEL); return; }
  const body = { section: g.section, group_id: groupId, label: label };
  api.post("item.add", body).then(j => {
    if (j.ok && j.item) { j.item.data = j.item.data || {}; ITEMS[j.item.id] = j.item; renderKeepScroll(); }
    else failed(j);
  }).catch(() => failed(null));
}
function addGroup(section, raw) {
  const label = cleanLabel(raw);
  if (label === null) { showError(MSG_LABEL); return; }
  api.post("group.add", { section: section, label: label }).then(j => {
    if (j.ok && j.group) { GROUPS[j.group.id] = j.group; renderKeepScroll(); }
    else failed(j);
  }).catch(() => failed(null));
}
/** Rename an item or group; optimistic, previous label/optional restored on failure. */
function renameEntity(kind, id, raw, optional) {
  const e = kind === "item" ? ITEMS[id] : GROUPS[id];
  if (!e) return;
  const label = cleanLabel(raw);
  if (label === null) { showError(MSG_LABEL); renderKeepScroll(); return; }
  if (label === e.label && optional === undefined) return;
  const prev = { label: e.label, optional: e.optional };
  e.label = label;
  if (optional !== undefined) e.optional = optional;
  renderKeepScroll();
  const body = { id: id, label: label };
  if (kind === "item" && optional !== undefined) body.optional = optional;
  const revert = j => { e.label = prev.label; e.optional = prev.optional; renderKeepScroll(); failed(j); };
  api.post(kind + ".rename", body).then(j => { if (!j.ok) revert(j); }).catch(() => revert(null));
}
function moveEntity(kind, id, dir) {
  api.post(kind + ".reorder", { id: id, direction: dir }).then(j => {
    if (j.ok) { applyPositions(j.positions); renderKeepScroll(); } else failed(j);
  }).catch(() => failed(null));
}
/** Soft delete (optimistic) then offer a 10 s undo. */
function deleteEntity(kind, id) {
  const e = kind === "item" ? ITEMS[id] : GROUPS[id];
  if (!e) return;
  let ask = Promise.resolve(true);
  if (kind === "item" && hasData(e)) ask = confirmDialog("Padam item ini? Data yang diisi akan disembunyikan.", "Padam");
  if (kind === "group") {
    ask = confirmDialog("Padam kumpulan \u201C" + e.label + "\u201D bersama " + itemsOfGroup(id).length + " item?", "Padam");
  }
  ask.then(ok => {
    if (!ok) return;
    const prev = e.deleted_at || null;
    e.deleted_at = new Date().toISOString();
    renderKeepScroll();
    const revert = j => { e.deleted_at = prev; renderKeepScroll(); failed(j); };
    api.post(kind + ".delete", { id: id }).then(j => {
      if (!j.ok) { revert(j); return; }
      showUndo(kind === "item" ? "Item dipadam" : "Kumpulan dipadam", () => restoreEntity(kind, id));
    }).catch(() => revert(null));
  });
}
function restoreEntity(kind, id) {
  const e = kind === "item" ? ITEMS[id] : GROUPS[id];
  if (!e) return;
  api.post(kind + ".restore", { id: id }).then(j => {
    if (!j.ok) { failed(j); return; }
    e.deleted_at = null;
    const pos = kind === "item" ? (j.item && j.item.position) : j.position;
    if (pos != null) e.position = pos;
    renderKeepScroll();
  }).catch(() => failed(null));
}

/* ===== 6e. Receipts (Phase 2): list, upload (compressed to JPEG in the browser), view, delete ===== */
const RC_TARGET = 1572864; // 1.5 MB
let RC_ITEM = null;
function fmtSize(n) { return n >= 1048576 ? (n / 1048576).toFixed(1) + " MB" : Math.max(1, Math.round(n / 1024)) + " KB"; }
function receiptUrl(id) { return API_BASE + "receipt.get&id=" + encodeURIComponent(id); }
function openReceipts(itemId) {
  const it = ITEMS[itemId];
  if (!it) return;
  RC_ITEM = itemId;
  closeReceipts();
  const ov = document.createElement("div");
  ov.className = "modal";
  ov.id = "rcm";
  ov.innerHTML = '<div class="dlg rdlg" role="dialog" aria-modal="true" aria-labelledby="rcT"><h2 id="rcT" style="margin:0 0 6px;font-size:18px"></h2>' +
    '<div id="rcl" class="rcl small">Memuat…</div><p class="small lerr" id="rce" role="alert"></p>' +
    '<label class="ib txt rcup">➕ Tambah resit (JPG / PNG)<input type="file" id="rcf" accept="image/jpeg,image/png,.jpg,.jpeg,.png" multiple hidden></label>' +
    '<div class="dlgb"><button type="button" class="ib txt" id="rcx">Tutup</button></div></div>';
  ov.querySelector("#rcT").textContent = "Resit: " + it.label;
  ov.addEventListener("click", e => { if (e.target === ov || e.target.id === "rcx") closeReceipts(); });
  document.body.appendChild(ov);
  ov.querySelector("#rcf").addEventListener("change", e => uploadReceipts(itemId, Array.from(e.target.files || [])));
  ov.querySelector("#rcx").focus();
  listReceipts(itemId);
}
function closeReceipts() { const o = document.getElementById("rcm"); if (o) o.remove(); }
document.addEventListener("keydown", e => { if (e.key === "Escape" && document.getElementById("rcm")) closeReceipts(); });
function listReceipts(itemId) {
  api.get("receipt.list&item_id=" + encodeURIComponent(itemId)).then(j => {
    const el = document.getElementById("rcl");
    if (!el || RC_ITEM !== itemId) return;
    if (j.status === 401) { showLogin(); return; }
    if (!j.ok) { el.textContent = "Gagal memuat resit."; return; }
    const list = j.attachments || [];
    ATT[itemId] = list.length;
    el.innerHTML = list.length ? list.map(a =>
      '<div class="rc"><a href="' + esc(receiptUrl(a.id)) + '" target="_blank" rel="noopener"><img src="' + esc(receiptUrl(a.id)) + '" alt="" loading="lazy"></a>' +
      '<div class="rcm"><a href="' + esc(receiptUrl(a.id)) + '" target="_blank" rel="noopener">' + esc(a.name) + "</a><br>" +
      esc(fmtSize(a.size)) + (a.created_by_name ? " · " + esc(a.created_by_name) : "") + " · " + esc(fmtKL(a.created_at)) + "</div>" +
      '<button type="button" class="ib" data-rdel="' + esc(a.id) + '" aria-label="Padam resit">🗑</button></div>').join("")
      : "Tiada resit lagi.";
    renderKeepScroll();
  }).catch(() => { const el = document.getElementById("rcl"); if (el) el.textContent = "Sambungan gagal."; });
}
document.addEventListener("click", e => {
  const b = e.target.closest("[data-rdel]");
  if (!b) return;
  const id = b.getAttribute("data-rdel"), itemId = RC_ITEM;
  confirmDialog("Padam resit ini?", "Padam").then(ok => {
    if (!ok) return;
    api.post("receipt.delete", { id: id }).then(j => {
      if (j.ok) listReceipts(itemId); else showError("Gagal memadam resit. Cuba lagi.");
    }).catch(() => showError("Sambungan gagal."));
  });
});
/** Load an image file and re-encode it as JPEG <= 1.5 MB (max 2000 px side). PNG screenshots become JPEG too. */
function compressImage(file) {
  return new Promise((resolve, reject) => {
    const url = URL.createObjectURL(file), img = new Image();
    img.onload = () => {
      URL.revokeObjectURL(url);
      let w = img.naturalWidth, h = img.naturalHeight;
      const tryAt = (maxSide, q) => {
        const s = Math.min(1, maxSide / Math.max(w, h));
        const c = document.createElement("canvas");
        c.width = Math.max(1, Math.round(w * s)); c.height = Math.max(1, Math.round(h * s));
        const ctx = c.getContext("2d");
        ctx.fillStyle = "#fff"; ctx.fillRect(0, 0, c.width, c.height); // transparent PNG -> white
        ctx.drawImage(img, 0, 0, c.width, c.height);
        c.toBlob(b => {
          if (!b) { reject(new Error("encode")); return; }
          if (b.size <= RC_TARGET) resolve(b);
          else if (q > 0.5) tryAt(maxSide, q - 0.15);
          else if (maxSide > 900) tryAt(Math.round(maxSide * 0.75), 0.8);
          else reject(new Error("too_large"));
        }, "image/jpeg", q);
      };
      tryAt(2000, 0.85);
    };
    img.onerror = () => { URL.revokeObjectURL(url); reject(new Error("decode")); };
    img.src = url;
  });
}
function blobToBase64(b) {
  return new Promise((res, rej) => {
    const r = new FileReader();
    r.onload = () => res(String(r.result).split(",")[1] || "");
    r.onerror = () => rej(r.error);
    r.readAsDataURL(b);
  });
}
async function uploadReceipts(itemId, files) {
  const err = document.getElementById("rce");
  const say = t => { if (err) err.textContent = t; };
  for (let k = 0; k < files.length; k++) {
    const f = files[k];
    if (!/^image\/(jpeg|png)$/.test(f.type) && !/\.(jpe?g|png)$/i.test(f.name)) { say("Hanya gambar JPG atau PNG diterima: " + f.name); continue; }
    say("Memuat naik " + (k + 1) + "/" + files.length + "…");
    try {
      const blob = await compressImage(f);
      const data = await blobToBase64(blob);
      const name = f.name.replace(/\.(png|jpe?g)$/i, "") + ".jpg";
      const j = await api.post("receipt.upload", { item_id: itemId, name: name, data: data });
      if (j.status === 401) { showLogin(); return; }
      if (!j.ok) {
        say(j.status === 413 ? "Fail terlalu besar: " + f.name : j.status === 415 ? "Hanya gambar JPG atau PNG diterima." :
          j.status === 409 ? "Had 20 resit untuk item ini." : "Gagal memuat naik " + f.name + ". Cuba lagi.");
        continue;
      }
    } catch (e) {
      say(e && e.message === "too_large" ? "Gambar terlalu besar walaupun selepas dikecilkan: " + f.name : "Gagal memproses " + f.name + ". Cuba gambar lain.");
      continue;
    }
    say("");
  }
  const fi = document.getElementById("rcf");
  if (fi) fi.value = "";
  listReceipts(itemId);
}

/* ===== 6f. Activity log (Phase 2) ===== */
let ACT_BEFORE = null;
const ACT_VERB = {
  save: "mengubah", add: "menambah", rename: "menukar nama", delete: "memadam", restore: "memulihkan", reorder: "menyusun",
  move: "memindah", migrate: "memindahkan data lama", receipt_add: "menambah resit untuk", receipt_delete: "memadam resit untuk",
  settings: "mengubah maklumat majlis", create_user: "menambah pengguna", reset_password: "menetapkan semula kata laluan",
  deactivate: "menyahaktifkan pengguna", set_role: "menukar peranan", change_password: "menukar kata laluan"
};
function actDetail(e) {
  const d = e.details || {};
  if (e.action === "save") {
    return Object.keys(d).map(f => (FIELD_LABEL[f] || f) + " → " + (f === "pr" ? ((PRIORITY[d[f]] || {}).t || "-") : fmtVal(f, d[f]))).join(", ");
  }
  if (e.action === "rename" && d.new) return "\u201C" + (d.old || "") + "\u201D → \u201C" + d.new + "\u201D";
  if (e.action === "move" && d.to) return (d.from || "") + " → " + d.to;
  if ((e.action === "receipt_add" || e.action === "receipt_delete") && d.name) return d.name;
  return "";
}
function activityCard() {
  return '<div class="card"><h2>Log Aktiviti</h2><div id="actl" class="actl small">Memuat…</div>' +
    '<button type="button" class="ib txt" data-act="act-more" id="actm" hidden>Muat lagi</button></div>';
}
function loadActivity(more) {
  const q = "activity.list" + (more && ACT_BEFORE ? "&before=" + ACT_BEFORE : "");
  api.get(q).then(j => {
    const el = document.getElementById("actl"), mb = document.getElementById("actm");
    if (!el) return;
    if (!j.ok) { el.textContent = "Gagal memuat log."; return; }
    const rows = (j.entries || []).map(e => {
      const det = actDetail(e);
      return '<div class="act"><b>' + esc(e.user) + "</b> " + esc(ACT_VERB[e.action] || e.action) + (e.label ? " \u201C" + esc(e.label) + "\u201D" : "") +
        (det ? '<div class="ad">' + esc(det) + "</div>" : "") + '<div class="at">' + esc(fmtKL(e.at)) + "</div></div>";
    }).join("");
    if (!more) el.innerHTML = rows || "Tiada aktiviti lagi.";
    else el.insertAdjacentHTML("beforeend", rows);
    const last = (j.entries || []).slice(-1)[0];
    if (last) ACT_BEFORE = last.id;
    if (mb) mb.hidden = !j.more;
  }).catch(() => { const el = document.getElementById("actl"); if (el) el.textContent = "Sambungan gagal."; });
}

/* ===== 6g. Export: print/PDF of all tabs, and an .xlsx workbook (no library) ===== */
function exportRows() {
  const rows = { ringkasan: [], dokumen: [], tempahan: [], barangan: [] };
  ["ringkasan", "dokumen", "barangan"].forEach(s => groupsOf(s).forEach(g => itemsOfGroup(g.id).forEach(i => rows[s].push([g.label, i]))));
  groupsOf("tempahan").forEach(g => itemsOfGroup(g.id).slice().sort(tempahanSort).forEach(i => rows.tempahan.push([g.label, i])));
  return rows;
}
function printAll() {
  const R = exportRows(), yes = i => i.data.c ? "✓" : "";
  const tbl = (head, body) => '<table class="pt"><thead><tr>' + head.map(h => "<th>" + esc(h) + "</th>").join("") + "</tr></thead><tbody>" +
    body.map(r => "<tr>" + r.map(c => "<td>" + esc(c) + "</td>").join("") + "</tr>").join("") + "</tbody></table>";
  const t = budgetTotals();
  let h = '<h1 class="pn">Husna &amp; Firdaus</h1><p>Akad Nikah: ' + esc(fmtDate(setting("akad_date"))) + " · " + esc(setting("venue")) + " · Tema " + esc(setting("theme")) +
    (setting("recep_date") ? " · Resepsi " + esc(fmtDate(setting("recep_date"))) : "") + "<br>Dicetak: " + esc(fmtKL(new Date().toISOString())) + "</p>";
  h += "<h2>Ringkasan</h2>" + tbl(["Kumpulan", "Langkah", "Siap"], R.ringkasan.map(([g, i]) => [g, i.label, yes(i)]));
  h += "<h2>Dokumen</h2>" + tbl(["Kumpulan", "Dokumen", "Siap"], R.dokumen.map(([g, i]) => [g, i.label + (i.optional ? " (Jika berkenaan)" : ""), yes(i)]));
  h += "<h2>Tempahan</h2><p>Jumlah " + rm(t[0]) + " · Dibayar " + rm(t[1]) + " · Baki " + rm(t[2]) + "</p>" +
    tbl(["Majlis", "Item", "Keutamaan", "Siap", "Jumlah", "B1", "B2", "B3", "B4", "Baki", "Resit"],
      R.tempahan.map(([g, i]) => [g, i.label, (PRIORITY[i.data.pr] || {}).t || "", yes(i), rm(i.data.a), rm(i.data.d), rm(i.data.b2), rm(i.data.b3), rm(i.data.b4), rm(baki(i.data)), ATT[i.id] || ""]));
  const bt = barangTotals();
  h += "<h2>Barangan</h2><p>Jumlah harga " + rm(bt[0]) + " · Dah dibeli " + rm(bt[1]) + "</p>" +
    tbl(["Kumpulan", "Item", "Siap", "Tarikh siap", "Harga", "Resit"], R.barangan.map(([g, i]) => [g, i.label, yes(i), i.data.dt ? fmtDate(i.data.dt) : "", rm(i.data.p), ATT[i.id] || ""]));
  let pv = document.getElementById("printv");
  if (!pv) { pv = document.createElement("div"); pv.id = "printv"; document.body.appendChild(pv); }
  pv.innerHTML = h;
  document.body.classList.add("printing");
  const done = () => { document.body.classList.remove("printing"); pv.innerHTML = ""; window.removeEventListener("afterprint", done); };
  window.addEventListener("afterprint", done);
  setTimeout(() => { window.print(); setTimeout(() => { if (document.body.classList.contains("printing")) done(); }, 1000); }, 50);
}
/* Minimal .xlsx writer: stored (uncompressed) ZIP + SpreadsheetML with inline strings. */
const CRC_T = (() => { const t = new Uint32Array(256); for (let n = 0; n < 256; n++) { let c = n; for (let k = 0; k < 8; k++) c = c & 1 ? 0xEDB88320 ^ (c >>> 1) : c >>> 1; t[n] = c >>> 0; } return t; })();
function crc32(b) { let c = 0xFFFFFFFF; for (let i = 0; i < b.length; i++) c = CRC_T[(c ^ b[i]) & 0xFF] ^ (c >>> 8); return (c ^ 0xFFFFFFFF) >>> 0; }
function zipStore(files) {
  const enc = new TextEncoder(), parts = [], central = [];
  let off = 0;
  const u16 = v => [v & 255, (v >>> 8) & 255], u32 = v => [v & 255, (v >>> 8) & 255, (v >>> 16) & 255, (v >>> 24) & 255];
  files.forEach(f => {
    const name = enc.encode(f.name), data = enc.encode(f.data), crc = crc32(data);
    const head = [].concat(u32(0x04034b50), u16(20), u16(0x0800), u16(0), u16(0), u16(0x21), u32(crc), u32(data.length), u32(data.length), u16(name.length), u16(0));
    parts.push(new Uint8Array(head), name, data);
    central.push([].concat(u32(0x02014b50), u16(20), u16(20), u16(0x0800), u16(0), u16(0), u16(0x21), u32(crc), u32(data.length), u32(data.length),
      u16(name.length), u16(0), u16(0), u16(0), u16(0), u32(0), u32(off)), name);
    off += head.length + name.length + data.length;
  });
  let csize = 0;
  central.forEach((c, k) => { if (k % 2 === 0) { parts.push(new Uint8Array(c)); csize += c.length; } else { parts.push(c); csize += c.length; } });
  parts.push(new Uint8Array([].concat(u32(0x06054b50), u16(0), u16(0), u16(files.length), u16(files.length), u32(csize), u32(off), u16(0))));
  return new Blob(parts, { type: "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" });
}
function xmlEsc(s) { return String(s == null ? "" : s).replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;").replace(/[\u0000-\u0008\u000B\u000C\u000E-\u001F]/g, ""); }
function colName(n) { let s = ""; n++; while (n) { const m = (n - 1) % 26; s = String.fromCharCode(65 + m) + s; n = Math.floor((n - 1) / 26); } return s; }
function sheetXml(rows) {
  const body = rows.map((r, ri) => '<row r="' + (ri + 1) + '">' + r.map((v, ci) => {
    const ref = colName(ci) + (ri + 1);
    if (typeof v === "number" && isFinite(v)) return '<c r="' + ref + '"' + (ri === 0 ? "" : ' s="1"') + "><v>" + v + "</v></c>";
    return '<c r="' + ref + '" t="inlineStr"' + (ri === 0 ? ' s="2"' : "") + "><is><t xml:space=\"preserve\">" + xmlEsc(v) + "</t></is></c>";
  }).join("") + "</row>").join("");
  return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>' + body + "</sheetData></worksheet>";
}
function exportXlsx() {
  const R = exportRows(), yes = i => i.data.c ? "Ya" : "", n = v => (v == null || v === "" ? "" : num(v));
  const sheets = [
    ["Maklumat", [["Perkara", "Nilai"], ["Akad Nikah", setting("akad_date")], ["Tarikh Resepsi", setting("recep_date")], ["Tempat", setting("venue")], ["Tema", setting("theme")], ["Dieksport", fmtKL(new Date().toISOString())]]],
    ["Ringkasan", [["Kumpulan", "Langkah", "Siap"]].concat(R.ringkasan.map(([g, i]) => [g, i.label, yes(i)]))],
    ["Dokumen", [["Kumpulan", "Dokumen", "Jika berkenaan", "Siap"]].concat(R.dokumen.map(([g, i]) => [g, i.label, i.optional ? "Ya" : "", yes(i)]))],
    ["Tempahan", [["Majlis", "Item", "Keutamaan", "Siap", "Jumlah (RM)", "Bayaran 1", "Bayaran 2", "Bayaran 3", "Bayaran 4", "Dibayar", "Baki", "Bil. resit"]]
      .concat(R.tempahan.map(([g, i]) => [g, i.label, (PRIORITY[i.data.pr] || {}).t || "", yes(i), n(i.data.a), n(i.data.d), n(i.data.b2), n(i.data.b3), n(i.data.b4), paid(i.data), baki(i.data), ATT[i.id] || 0]))],
    ["Barangan", [["Kumpulan", "Item", "Siap", "Tarikh siap", "Harga (RM)", "Bil. resit"]].concat(R.barangan.map(([g, i]) => [g, i.label, yes(i), i.data.dt || "", n(i.data.p), ATT[i.id] || 0]))]
  ];
  const ct = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">' +
    '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>' +
    '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>' +
    '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>' +
    sheets.map((s, k) => '<Override PartName="/xl/worksheets/sheet' + (k + 1) + '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>').join("") + "</Types>";
  const rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>';
  const wb = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>' +
    sheets.map((s, k) => '<sheet name="' + xmlEsc(s[0]) + '" sheetId="' + (k + 1) + '" r:id="rId' + (k + 1) + '"/>').join("") + "</sheets></workbook>";
  const wbr = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' +
    sheets.map((s, k) => '<Relationship Id="rId' + (k + 1) + '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' + (k + 1) + '.xml"/>').join("") +
    '<Relationship Id="rId' + (sheets.length + 1) + '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>';
  const styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">' +
    '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>' +
    '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>' +
    '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>' +
    '<cellXfs count="3"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="4" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/><xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs></styleSheet>';
  const files = [{ name: "[Content_Types].xml", data: ct }, { name: "_rels/.rels", data: rels }, { name: "xl/workbook.xml", data: wb },
    { name: "xl/_rels/workbook.xml.rels", data: wbr }, { name: "xl/styles.xml", data: styles }]
    .concat(sheets.map((s, k) => ({ name: "xl/worksheets/sheet" + (k + 1) + ".xml", data: sheetXml(s[1]) })));
  const a = document.createElement("a");
  a.href = URL.createObjectURL(zipStore(files));
  a.download = "wedding-checklist-" + todayKL() + ".xlsx";
  document.body.appendChild(a);
  a.click();
  setTimeout(() => { URL.revokeObjectURL(a.href); a.remove(); }, 1000);
}

/* ===== 7. Events ===== */
function editChange(t) {
  const k = t.getAttribute("data-e"), id = t.getAttribute("data-id");
  if (k === "item-rename") renameEntity("item", id, t.value);
  else if (k === "group-rename") renameEntity("group", id, t.value);
  else if (k === "item-opt" && ITEMS[id]) renameEntity("item", id, ITEMS[id].label, t.checked);
  else if (k === "item-pr" && ITEMS[id]) { saveItem(id, { pr: t.value ? +t.value : null }); renderKeepScroll(); }
  else if (k === "item-move" && ITEMS[id]) moveToGroup(id, t.value);
}
/** "Pindah ke…": optimistic group change, reverted on failure. */
function moveToGroup(id, gid) {
  const it = ITEMS[id];
  if (!it || !GROUPS[gid] || it.group_id === gid) return;
  const prev = { group_id: it.group_id, position: it.position };
  it.group_id = gid;
  it.position = 1e9;
  renderKeepScroll();
  api.post("item.move", { id: id, group_id: gid }).then(j => {
    if (j.status === 401) { showLogin(); return; }
    if (!j.ok) { Object.assign(it, prev); renderKeepScroll(); failed(j); return; }
    if (j.item && j.item.position != null) it.position = j.item.position;
    showError("Dipindah ke " + GROUPS[gid].label + ".");
    renderKeepScroll();
  }).catch(() => { Object.assign(it, prev); renderKeepScroll(); failed(null); });
}
function editClick(b) {
  const act = b.getAttribute("data-act"), id = b.getAttribute("data-id"), ref = b.getAttribute("data-ref");
  const input = () => b.parentNode.querySelector("input");
  switch (act) {
    case "edit": { const s = b.getAttribute("data-sec"); EDIT[s] = !EDIT[s]; renderKeepScroll(); break; }
    case "item-add": addItem(ref, input().value); break;
    case "group-add": addGroup(ref, input().value); break;
    case "item-up": moveEntity("item", id, "up"); break;
    case "item-down": moveEntity("item", id, "down"); break;
    case "group-up": moveEntity("group", id, "up"); break;
    case "group-down": moveEntity("group", id, "down"); break;
    case "item-del": deleteEntity("item", id); break;
    case "group-del": deleteEntity("group", id); break;
    case "majlis": TEMP_FILTER = id; renderKeepScroll(); break;
    case "barang-filter": BARANG_FILTER = id; renderKeepScroll(); break;
    case "receipts": openReceipts(id); break;
    case "print": printAll(); break;
    case "xlsx": exportXlsx(); break;
    case "act-more": loadActivity(true); break;
  }
}
document.addEventListener("keydown", e => {
  const t = e.target;
  if (e.key !== "Enter" || !t.getAttribute) return;
  if (t.getAttribute("data-add")) { e.preventDefault(); const b = t.parentNode.querySelector("button"); if (b) b.click(); }
  else if (t.getAttribute("data-e") && t.type === "text") { e.preventDefault(); t.blur(); }
});
document.addEventListener("click", e => {
  const b = e.target.closest("[data-act]");
  if (b && !b.disabled) editClick(b);
});
document.addEventListener("change", e => {
  if (e.target.getAttribute && e.target.getAttribute("data-e")) editChange(e.target);
});
const AMOUNT_FIELDS = ["a", "d", "b2", "b3", "b4", "p"];
function parseAmount(v) {
  if (v === "") return { ok: true, v: null };
  const n = Number(v);
  if (!isFinite(n) || n < 0) return { ok: false };
  return { ok: true, v: Math.round(n * 100) / 100 };
}
document.addEventListener("input", e => {
  const t = e.target, id = t.getAttribute && t.getAttribute("data-id"), f = t.getAttribute && t.getAttribute("data-f");
  if (!id || !ITEMS[id] || !AMOUNT_FIELDS.includes(f)) return;
  const r = parseAmount(t.value);
  if (r.ok) { ITEMS[id].data[f] = r.v; refreshDerived(); saveItemDebounced(id, f, r.v); }
});
document.addEventListener("change", e => {
  const t = e.target, id = t.getAttribute("data-id"), f = t.getAttribute("data-f"), s = t.getAttribute("data-s");
  if (s) {
    const v = t.value.trim();
    if (s === "akad_date" && !v) { render(); return; }
    if (v !== setting(s)) saveSetting(s, v); else render();
    return;
  }
  if (!id || !ITEMS[id]) return;
  if (f === "c") {
    const fields = { c: t.checked };
    if (t.checked && ITEMS[id].kind === "barang" && !ITEMS[id].data.dt) fields.dt = todayKL();
    saveItem(id, fields);
    renderKeepScroll();
  } else if (f === "dt") {
    saveItem(id, { dt: t.value || "" });
  } else if (AMOUNT_FIELDS.includes(f)) {
    const r = parseAmount(t.value);
    if (!r.ok) { renderKeepScroll(); return; }
    saveItem(id, { [f]: r.v });
  }
});
document.addEventListener("click", e => {
  const b = e.target.closest("[data-tab]");
  if (b) { currentTab = +b.getAttribute("data-tab"); render(); window.scrollTo(0, 0); }
});
document.getElementById("lf").addEventListener("submit", login);
document.getElementById("lo").addEventListener("click", e => { e.preventDefault(); logout(); });
document.getElementById("pwlink").addEventListener("click", e => { e.preventDefault(); openAccountTab(); });

/* ===== 8. Boot ===== */
function boot() {
  return api.get("state").then(j => {
    if (j.status === 401) {
      return api.get("me").then(m => {
        if (m && m.setup_required) showSetup(); else showLogin();
        render();
      });
    }
    if (!j.ok) { setSync("Pelayan tidak dapat dihubungi", "err"); render(); return; }
    hideAuth();
    applyFreshState(j);
    if (!QUEUE.length) setSync("Disimpan ✓", "ok");
    render();
    flush();
  }).catch(() => {
    // Offline: render the last cached state of the last user, with queued edits on top (Req 10).
    const uid = lsGet(LS_LAST, null), cached = uid ? lsGet("wc2_state_" + uid, null) : null;
    if (cached) {
      loadState(cached);
      loadQueue();
      overlayQueue();
      document.getElementById("login").classList.add("hide");
    }
    setSync("Offline: disimpan dalam peranti sahaja", "err");
    render();
    scheduleRetry();
  });
}
setInterval(() => { renderHeader(); }, 36e5);
render();
boot();
