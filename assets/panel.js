/* WolfTV Panel — shared browser helpers (loaded on every page). */
'use strict';

/** HTML-escape any value. */
function esc(s) {
  return (s == null ? '' : String(s)).replace(/[&<>"']/g, c =>
    ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
}

/**
 * Render ET colour codes (^0-^9) as spans. Parses the RAW string: only ^0-^9
 * is a colour code, everything else is literal text and is escaped as it is
 * emitted (escaping first would make the parser walk over "&lt;").
 */
function etColor(s) {
  if (!s) return '';
  s = String(s);
  const c = {'0': '#6b6b6b', '1': '#e0685a', '2': '#4bcf7a', '3': '#e8b53f', '4': '#4a9fd5',
             '5': '#4ad5d5', '6': '#b98cff', '7': '#e8e6dd', '8': '#e08a3c', '9': '#9c987f'};
  let out = '', cur = c['7'], buf = '';
  const flush = () => { if (buf) { out += '<span style="color:' + cur + '">' + esc(buf) + '</span>'; buf = ''; } };
  for (let i = 0; i < s.length; i++) {
    if (s[i] === '^' && i + 1 < s.length && s[i + 1] >= '0' && s[i + 1] <= '9') {
      flush(); cur = c[s[i + 1]]; i++;
    } else {
      buf += s[i];
    }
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
