// Several cameras: every request and form of this page goes to the camera the
// page shows (meta cam), even when another tab switched the session's camera.
(() => {
  const cam = document.querySelector('meta[name="cam"]')?.content;
  if (!cam) return;
  const withCam = u => {
    try {
      const url = new URL(u, location.href);
      if (url.origin !== location.origin || url.searchParams.has('cam')) return u;
      url.searchParams.set('cam', cam);
      return url.pathname + url.search + url.hash;
    } catch (e) { return u; }
  };
  const f = window.fetch.bind(window);
  window.fetch = (u, o) => f(typeof u === 'string' ? withCam(u) : u, o);
  document.addEventListener('submit', e => {
    const form = e.target;
    if (form.querySelector('input[name="cam"]')) return;
    const i = document.createElement('input');
    i.type = 'hidden'; i.name = 'cam'; i.value = cam;
    form.appendChild(i);
  }, true);
})();

/* WolfTV Panel — shared browser helpers (loaded on every page). */
'use strict';

/** HTML-escape any value. */
function esc(s) {
  return (s == null ? '' : String(s)).replace(/[&<>"']/g, c =>
    ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
}

/**
 * ET colour table, as in the engine (ET 2.55 / 2.60 / 2.60b and ET:Legacy):
 * "^" + any printable character except "^" is a colour code, index
 * (char - '0') & 31 -- so ^1 is red, but ^o, ^m, ^h ... are colours too.
 * ^0-^9 are softened for a dark page, very dark entries lifted.
 */
const ET_COLORS = ['#6b6b6b','#e0685a','#4bcf7a','#e8b53f','#4a9fd5','#4ad5d5','#b98cff','#e8e6dd','#e08a3c','#9c987f','#bfbfbf','#bfbfbf','#2e9e4f','#9e9e3a','#5a5ac8','#b04545','#a0601c','#ff991a','#1f9e9e','#a64ca6','#3a8fff','#9a4dff','#3399cc','#ccffcc','#1f8a55','#ff3355','#c43d3d','#b0521a','#cc9933','#a8a840','#ffffbf','#ffff80'];

/**
 * Render ET colour codes as spans. Parses the RAW string and escapes text as
 * it is emitted (escaping first would make the parser walk over "&lt;").
 * ^* (ET:Legacy) resets to the default colour; "\n" (literal or real) from
 * centre prints becomes a space.
 */
function etColor(s) {
  if (s == null || s === '') return '';
  s = String(s).replace(/\\n|\r?\n/g, ' ');
  const def = ET_COLORS[7];
  let out = '', cur = def, buf = '';
  const flush = () => { if (buf) { out += '<span style="color:' + cur + '">' + esc(buf) + '</span>'; buf = ''; } };
  for (let i = 0; i < s.length; i++) {
    const ch = s[i];
    if (ch === '^' && i + 1 < s.length) {
      const n = s.charCodeAt(i + 1);
      if (s[i + 1] === '*') { flush(); cur = def; i++; continue; }
      if (n > 32 && n < 127 && s[i + 1] !== '^') { flush(); cur = ET_COLORS[(n - 48) & 31]; i++; continue; }
    }
    buf += ch;
  }
  flush();
  return out;
}

/** CSRF token of this page (set by the layout). */
const CSRF = document.querySelector('meta[name="csrf"]')?.content || '';

/** GET JSON; never throws — failures come back as {error}. */
async function getJSON(url) {
  try {
    const r = await fetch(url, {cache: 'no-store', credentials: 'same-origin'});
    const t = await r.text();
    try { return JSON.parse(t); } catch (e) { return {error: 'HTTP ' + r.status + ': ' + t.slice(0, 120)}; }
  } catch (e) {
    return {error: 'network error'};
  }
}

/** POST form fields (+ CSRF) and read JSON; never throws. */
async function postForm(url, fields) {
  const fd = new FormData();
  fd.append('csrf', CSRF);
  for (const [k, v] of Object.entries(fields || {})) fd.append(k, v == null ? '' : v);
  try {
    const r = await fetch(url, {method: 'POST', body: fd, credentials: 'same-origin'});
    const t = await r.text();
    try { return JSON.parse(t); } catch (e) { return {error: 'HTTP ' + r.status + ': ' + t.slice(0, 120)}; }
  } catch (e) {
    return {error: 'network error'};
  }
}

/** POST a JSON body (+ CSRF) and read JSON; never throws. */
async function postJSON(url, body) {
  try {
    const r = await fetch(url, {
      method: 'POST', credentials: 'same-origin',
      headers: {'Content-Type': 'application/json'},
      body: JSON.stringify(Object.assign({csrf: CSRF}, body || {}))
    });
    const t = await r.text();
    try { return JSON.parse(t); } catch (e) { return {error: 'HTTP ' + r.status + ': ' + t.slice(0, 120)}; }
  } catch (e) {
    return {error: 'network error'};
  }
}

/**
 * Poll fn every ms milliseconds, but only while the tab is visible, so a
 * forgotten background tab doesn't keep hammering the agent.
 */
function poll(fn, ms) {
  let t = null;
  const run = async () => {
    t = null;
    if (!document.hidden) { try { await fn(); } catch (e) {} }
    t = setTimeout(run, ms);
  };
  document.addEventListener('visibilitychange', () => {
    if (!document.hidden && t) { clearTimeout(t); run(); }
  });
  run();
}

/** "12s ago" / "3m 05s ago" from a unix timestamp (seconds). */
function fmtAgo(ts) {
  if (!ts) return '—';
  const s = Math.max(0, Math.floor(Date.now() / 1000 - ts));
  if (s < 60) return s + 's ago';
  if (s < 3600) return Math.floor(s / 60) + 'm ' + String(s % 60).padStart(2, '0') + 's ago';
  return Math.floor(s / 3600) + 'h ' + String(Math.floor(s % 3600 / 60)).padStart(2, '0') + 'm ago';
}

/* menu: drawer on a phone, icon rail on demand on a PC */
document.addEventListener('DOMContentLoaded', () => {
  const b = document.querySelector('.navtoggle');
  const root = document.documentElement;
  const close = () => { document.body.classList.remove('navopen'); b && b.setAttribute('aria-expanded', 'false'); };
  if (b) {
    b.addEventListener('click', () => {
      const open = document.body.classList.toggle('navopen');
      b.setAttribute('aria-expanded', open ? 'true' : 'false');
    });
  }
  document.querySelector('.sideclose')?.addEventListener('click', close);
  document.querySelector('.scrim')?.addEventListener('click', close);
  document.addEventListener('keydown', e => { if (e.key === 'Escape') close(); });
  document.querySelector('.side .collapse')?.addEventListener('click', () => {
    const mini = root.classList.toggle('sidemini');
    try { localStorage.setItem('wtv.side', mini ? 'mini' : 'full'); } catch (e) {}
  });
  // keep the active menu entry in view (long menu, short screen)
  document.querySelector('.sidenav a.active')?.scrollIntoView({block: 'nearest'});

  // on-air pill + camera dots
  const pill = document.getElementById('airpill');
  if (!pill) return;
  const cls = {live: 'live', et: 'on', off: 'off', down: 'off', disabled: 'off'};
  const tick = async () => {
    let d;
    try { d = await getJSON('action.php?ajax=air'); } catch (e) { return; }
    const c = d.cur || {};
    pill.hidden = false;
    pill.className = 'airpill s-' + (c.state || 'off');
    pill.querySelector('.dot').className = 'dot ' + (cls[c.state] || 'off');
    pill.querySelector('.airtext').textContent = c.label || '';
    pill.title = [c.server, c.map].filter(Boolean).join(' · ');
    for (const [id, st] of Object.entries(d.cams || {})) {
      const el = document.querySelector('[data-camdot="' + id + '"]');
      if (el) { el.className = 'camdot s-' + st; el.title = st; }
    }
  };
  poll(tick, 15000);
});
