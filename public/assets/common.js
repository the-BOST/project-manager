'use strict';
/* Outils communs : appels API, échappement, toasts, pastilles, dates. */

const $ = (sel, root = document) => root.querySelector(sel);
const $$ = (sel, root = document) => [...root.querySelectorAll(sel)];
const CSRF = document.querySelector('meta[name=csrf]').content;

/** Échappement HTML : tout texte venant du serveur ou du JSON importé passe par ici. */
const esc = x => String(x ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

/** Appel API : GET si body absent, sinon POST JSON. Lève Error(message en français). */
async function api(action, body, params = {}) {
  const q = new URLSearchParams({ action, ...params });
  const opt = body === undefined ? {} : {
    method: 'POST', body: JSON.stringify(body),
    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
  };
  let res, data;
  try {
    res = await fetch('api.php?' + q, { ...opt, credentials: 'same-origin' });
    data = await res.json();
  } catch {
    throw new Error('Serveur injoignable ou réponse invalide.');
  }
  if (!res.ok || data.error) throw new Error(data.error || 'Erreur ' + res.status);
  return data;
}

/** Toast : html déjà échappé par l'appelant. */
function toast(html, { error = false, timeout = 5000 } = {}) {
  const t = document.createElement('div');
  t.className = 'toast' + (error ? ' err' : '');
  t.setAttribute('role', error ? 'alert' : 'status');
  t.innerHTML = html;
  $('#toasts').appendChild(t);
  if (timeout) setTimeout(() => t.remove(), timeout);
  t.addEventListener('click', e => { if (!e.target.closest('button')) t.remove(); });
  return t;
}
const toastError = e => toast(esc(e.message || e), { error: true, timeout: 7000 });

/** Texte noir ou blanc selon la luminance du fond. */
function fgFor(hex) {
  const n = parseInt(hex.slice(1), 16), r = n >> 16 & 255, g = n >> 8 & 255, b = n & 255;
  return (0.299 * r + 0.587 * g + 0.114 * b) / 255 > 0.55 ? '#000' : '#fff';
}

/** Pastille ronde (initiale du pseudo). dash = réservation (pointillés). */
function chip(m, { dash = false, title = m.pseudo } = {}) {
  const st = dash ? `color:${m.color}` : `background:${m.color};color:${fgFor(m.color)}`;
  return `<span class="chip${dash ? ' dash' : ''}" style="${st}" title="${esc(title)}" aria-label="${esc(title)}">${esc((m.pseudo[0] || '?').toUpperCase())}</span>`;
}

/** Pastilles rendues côté serveur (accueil) : data-color → couleurs ; data-pct → barre. */
function paint(root = document) {
  $$('.chip[data-color]', root).forEach(c => { c.style.background = c.dataset.color; c.style.color = fgFor(c.dataset.color); });
  $$('[data-pct]', root).forEach(b => { b.style.width = b.dataset.pct + '%'; });
}

const pad = n => String(n).padStart(2, '0');
const fmtTime = iso => { const d = new Date(iso); return `${d.getHours()} h ${pad(d.getMinutes())}`; };
const fmtDate = iso => {
  const d = new Date(iso), today = new Date().toDateString() === d.toDateString();
  return (today ? "aujourd'hui" : `le ${pad(d.getDate())}/${pad(d.getMonth() + 1)}/${d.getFullYear()}`) + ' à ' + fmtTime(iso);
};

paint();
