'use strict';
/* Page projet : état JSON → rendu des vues, fiche, actions, polling. */

const SLUG = document.body.dataset.slug;
const LABEL = { done: 'Finie', can: 'Faisable', todo: 'Bloquée' };
const VIEWS = ['tree', 'table', 'mine', 'history', 'settings'];
const EVENT_TYPES = {
  'task.taken': 'Prise', 'task.dropped': 'Lâchée', 'task.reserved': 'Réservée', 'task.unreserved': 'Réservation annulée',
  'reservation.promoted': 'Réservation → en cours', 'reservation.cancelled': 'Réservation supprimée',
  'task.done': 'Finie', 'task.undone': 'Décochée', 'note.added': 'Note ajoutée', 'note.edited': 'Note modifiée',
  'note.deleted': 'Note supprimée', 'task.created': 'Tâche créée', 'task.updated': 'Tâche modifiée', 'task.deleted': 'Tâche supprimée',
  'phase.added': 'Phase ajoutée', 'phase.renamed': 'Phase renommée', 'phase.moved': 'Phase déplacée', 'phase.deleted': 'Phase supprimée',
  'member.added': 'Membre ajouté', 'member.updated': 'Membre modifié', 'member.removed': 'Membre retiré',
  'project.created': 'Projet créé', 'project.updated': 'Projet modifié', 'import.applied': 'Import',
  'reservations.enabled': 'Réservation activée', 'reservations.disabled': 'Réservation désactivée',
};

let S = null, D = null;
let view = VIEWS.includes(location.hash.slice(1)) ? location.hash.slice(1) : 'tree';
let openCode = null, lastFocus = null;
const ui = { sort: null, f: { state: '', phase: '', member: '' }, hist: { member: '', task: '', type: '' }, editingNote: null, preview: null, whoAsked: false };

// ---------- état dérivé ----------
function derive(S) {
  const byCode = Object.fromEntries(S.tasks.map(t => [t.code, t]));
  const rdeps = Object.fromEntries(S.tasks.map(t => [t.code, []]));
  for (const t of S.tasks) for (const d of t.deps) rdeps[d].push(t.code);
  const members = Object.fromEntries(S.members.map(m => [m.id, m]));
  const stateOf = t => t.done ? 'done' : t.deps.every(d => byCode[d].done) ? 'can' : 'todo';
  // Orange : finie avec un prérequis non fini, ou en cours alors que la tâche est redevenue bloquée.
  const warn = t => (t.done && !t.deps.every(d => byCode[d].done)) || (stateOf(t) === 'todo' && t.workers.length > 0);
  const label = t => LABEL[stateOf(t)] + (warn(t) ? (t.done ? ' (prérequis non finis)' : ' (en cours alors que bloquée)') : '');
  const member = id => members[id] || { id, pseudo: '?', color: '#777777', active: false };
  const current = S.me ? S.tasks.find(t => t.workers.some(w => w.member_id === S.me)) : null;
  const reserved = S.me ? S.tasks.find(t => t.reservation?.member_id === S.me) : null;
  const isMine = t => t === current || t === reserved;
  return { S, byCode, rdeps, stateOf, warn, label, member, current, reserved, isMine };
}

// ---------- chargement + temps réel ----------
async function load() {
  S = await api('state', undefined, { project: SLUG });
  D = derive(S);
  render();
}

async function poll() {
  if (document.hidden || !S) return;   // pause quand l'onglet est caché
  try {
    const r = await api('rev', undefined, { project: SLUG });
    if (r.rev !== S.project.rev) await load();
  } catch { /* réseau coupé : on réessaie au prochain tour */ }
}
setInterval(poll, 5000);
document.addEventListener('visibilitychange', poll);

/** Action POST puis rechargement de l'état. Renvoie la réponse, ou null en cas d'erreur (toast). */
async function act(action, body = {}) {
  if (!S.me && action !== 'identify') { openWho(); return null; }
  try {
    const r = await api(action, body, { project: SLUG });
    await load();
    return r;
  } catch (e) {
    toastError(e);
    return null;
  }
}

// ---------- rendu général ----------
function render() {
  document.title = S.project.name + ' : tâches';
  $('#p-name').textContent = S.project.name;
  const n = S.tasks.length, done = S.tasks.filter(t => t.done).length, can = S.tasks.filter(t => D.stateOf(t) === 'can').length;
  $('#prog').style.width = (n ? 100 * done / n : 0) + '%';
  $('#count').textContent = `${done} / ${n} finies · ${can} faisables · ${n - done - can} bloquées`;
  const me = S.me && D.member(S.me);
  $('#who').innerHTML = me ? `${chip(me)} ${esc(me.pseudo)} ▾` : 'Qui es-tu ?';
  $('#who').title = 'Changer d\'identité';
  $$('#tabs button').forEach(b => { b.classList.toggle('on', b.dataset.view === view); b.setAttribute('aria-pressed', b.dataset.view === view); });
  VIEWS.forEach(v => $('#v-' + v).classList.toggle('hidden', v !== view));

  const scroll = $('#wrap').scrollLeft;
  Tree.render(D);
  $('#wrap').scrollLeft = scroll;
  renderTable();
  renderMine();
  if (view === 'history') renderHistory();
  if (!$('#v-settings').contains(document.activeElement) || view !== 'settings') renderSettings();
  if (openCode) D.byCode[openCode] ? renderFiche() : closeFiche();
  if (!S.me && !ui.whoAsked && S.members.some(m => m.active)) { ui.whoAsked = true; openWho(); }
}

function setView(v) {
  view = v;
  history.replaceState(null, '', '#' + v);
  render();
  if (v === 'tree') Tree.drawLines();
}

// ---------- vue tableau ----------
const COLS = [['state', 'État'], ['code', 'ID'], ['title', 'Tâche'], ['phase', 'Phase'], ['deps', 'Prérequis'], ['rdeps', 'Débloque'],
  ['workers', 'En cours'], ['res', 'Réservée'], ['detail', 'Résumé']];

function sortValue(t, k) {
  switch (k) {
    case 'state': return ['todo', 'can', 'done'].indexOf(D.stateOf(t));
    case 'phase': return S.phases.findIndex(p => p.name === t.phase);
    case 'deps': return t.deps.length;
    case 'rdeps': return D.rdeps[t.code].length;
    case 'workers': return t.workers.length;
    case 'res': return t.reservation ? D.member(t.reservation.member_id).pseudo : '';
    default: return String(t[k] ?? '');
  }
}

function renderTable() {
  const f = ui.f;
  let rows = S.tasks.filter(t => (!f.state || D.stateOf(t) === f.state) && (!f.phase || t.phase === f.phase)
    && (!f.member || t.workers.some(w => w.member_id == f.member) || t.reservation?.member_id == f.member
      || t.participants.some(p => p.member_id == f.member)));
  if (ui.sort) {
    const { key, dir } = ui.sort;
    rows = [...rows].sort((a, b) => { const x = sortValue(a, key), y = sortValue(b, key);
      return dir * (typeof x === 'number' ? x - y : x.localeCompare(y, 'fr', { numeric: true })); });
  }
  const opt = (v, l, cur) => `<option value="${esc(v)}" ${String(cur) === String(v) ? 'selected' : ''}>${esc(l)}</option>`;
  $('#v-table').innerHTML = `
    <div class="filters" role="search">
      <label>État <select data-filter="state">${opt('', 'Tous', f.state)}${Object.entries(LABEL).map(([k, l]) => opt(k, l, f.state)).join('')}</select></label>
      <label>Phase <select data-filter="phase">${opt('', 'Toutes', f.phase)}${S.phases.map(p => opt(p.name, p.name, f.phase)).join('')}</select></label>
      <label>Membre <select data-filter="member">${opt('', 'Tous', f.member)}${S.members.filter(m => m.active).map(m => opt(m.id, m.pseudo, f.member)).join('')}</select></label>
      <span class="hint">${rows.length} tâche(s)</span>
      <button data-new-task>＋ Nouvelle tâche</button>
    </div>
    <table><thead><tr>${COLS.map(([k, l]) => `<th aria-sort="${ui.sort?.key === k ? (ui.sort.dir > 0 ? 'ascending' : 'descending') : 'none'}">
      <button data-sort="${k}">${l}${ui.sort?.key === k ? (ui.sort.dir > 0 ? ' ▲' : ' ▼') : ''}</button></th>`).join('')}</tr></thead>
    <tbody>${rows.map(t => {
      const s = D.stateOf(t), r = t.reservation && D.member(t.reservation.member_id);
      return `<tr class="${s}${D.isMine(t) ? ' mine' : ''}" data-code="${esc(t.code)}" tabindex="0">
        <td class="st"><input type="checkbox" data-done="${esc(t.code)}" ${t.done ? 'checked' : ''} ${S.me ? '' : 'disabled'} aria-label="Finie">
          ${esc(LABEL[s])}${D.warn(t) ? ' ⚠' : ''}</td>
        <td><b>${esc(t.code)}</b></td><td>${esc(t.title)}</td><td>${esc(t.phase)}</td>
        <td>${esc(t.deps.join(', ') || '—')}</td><td>${esc(D.rdeps[t.code].join(', ') || '—')}</td>
        <td>${t.done ? '' : t.workers.map(w => chip(D.member(w.member_id))).join(' ')}</td>
        <td>${r ? chip(r, { dash: true, title: r.pseudo + ' : réservée' }) + ' ' + esc(r.pseudo) : ''}</td>
        <td>${esc(t.detail)}</td></tr>`;
    }).join('')}</tbody></table>`;
}

// ---------- vue « Mes tâches » ----------
function suggestions(limit = 6) {
  return S.tasks.filter(t => D.stateOf(t) === 'can' && t !== D.current && (!t.reservation || t.reservation.member_id === S.me)).slice(0, limit);
}
const taskLink = t => `<button class="lnk" data-open="${esc(t.code)}">${esc(t.code)} · ${esc(t.title)}</button>`;

function renderMine() {
  const el = $('#v-mine');
  if (!S.me) { el.innerHTML = '<p>Choisis d\'abord qui tu es pour voir tes tâches.</p><button data-who>Qui es-tu ?</button>'; return; }
  const c = D.current, r = D.reserved, waiting = r ? r.deps.filter(d => !D.byCode[d].done) : [];
  el.innerHTML = `
    <section class="block"><h2>Ma tâche en cours</h2>${c ? `<p>${taskLink(c)}</p><p class="hint">Depuis ${fmtDate(c.workers.find(w => w.member_id === S.me).started_at)}</p>
      <div class="actions"><button class="primary" data-act="task.done" data-code="${esc(c.code)}">Marquer comme finie</button>
      <button data-act="task.drop" data-code="${esc(c.code)}">Lâcher</button></div>` : '<p class="hint">Aucune.</p>'}</section>
    ${S.project.reservations_enabled ? `<section class="block"><h2>Ma réservation</h2>${r ? `<p>${taskLink(r)}</p>
      <p class="hint">${waiting.length ? 'En attente de : ' + esc(waiting.join(', ')) : 'Faisable : elle deviendra ta tâche en cours quand tu auras fini la tienne.'}</p>
      <button data-act="task.unreserve">Annuler la réservation</button>` : '<p class="hint">Aucune. Ouvre une tâche (bleue ou noire) et clique sur « Réserver ».</p>'}</section>` : ''}
    <section class="block"><h2>Tâches faisables libres</h2>${suggestions().map(t => `<p>${taskLink(t)}</p>`).join('') || '<p class="hint">Aucune pour l\'instant.</p>'}</section>`;
}

// ---------- historique ----------
function eventText(e) {
  const p = e.payload, code = p.code ? `<button class="lnk" data-open="${esc(p.code)}">${esc(p.code)}</button>` : '';
  const why = { switch: ' (pour une autre tâche)', member_removed: ' (membre retiré)', done: ' (tâche finie)', replaced: ' (remplacée)' }[p.reason] || '';
  switch (e.type) {
    case 'task.taken': return `a pris ${code}${p.from_reservation ? ' (sa réservation)' : ''}`;
    case 'task.dropped': return `a lâché ${code}${why}`;
    case 'task.reserved': return `a réservé ${code}`;
    case 'task.unreserved': return `a annulé sa réservation de ${code}${why}`;
    case 'reservation.promoted': return `passe automatiquement sur ${code} (réservation devenue faisable)`;
    case 'reservation.cancelled': return `réservation de ${code} supprimée${why}`;
    case 'task.done': return `a marqué ${code} comme finie`;
    case 'task.undone': return `a décoché ${code}`;
    case 'note.added': return `a ajouté une note sur ${code}`;
    case 'note.edited': return `a modifié une note sur ${code}`;
    case 'note.deleted': return `a supprimé une note sur ${code}`;
    case 'task.created': return `a créé la tâche ${code} « ${esc(p.title)} »`;
    case 'task.updated': return `a modifié la tâche ${code}${p.old_code ? ' (ancien code ' + esc(p.old_code) + ')' : ''}`;
    case 'task.deleted': return `a supprimé la tâche ${esc(p.code)} « ${esc(p.title)} »`;
    case 'phase.added': return `a ajouté la phase « ${esc(p.name)} »`;
    case 'phase.renamed': return `a renommé la phase « ${esc(p.old)} » en « ${esc(p.name)} »`;
    case 'phase.moved': return `a déplacé la phase « ${esc(p.name)} »`;
    case 'phase.deleted': return `a supprimé la phase « ${esc(p.name)} »`;
    case 'member.added': return `a ajouté le membre ${esc(p.pseudo)}`;
    case 'member.updated': return `a modifié le membre ${esc(p.old)}${p.old !== p.pseudo ? ' → ' + esc(p.pseudo) : ''}`;
    case 'member.removed': return `a retiré le membre ${esc(p.pseudo)}`;
    case 'project.created': return `a créé le projet « ${esc(p.name)} »`;
    case 'project.updated': return 'a modifié le nom ou la description du projet';
    case 'import.applied': return `a importé un template (${p.added} ajoutée(s), ${p.modified} modifiée(s), ${p.removed} supprimée(s))`;
    case 'reservations.enabled': return 'a activé la réservation de la tâche suivante';
    case 'reservations.disabled': return `a désactivé la réservation (${p.cancelled} réservation(s) supprimée(s))`;
    default: return esc(e.type);
  }
}

function eventsHtml(list) {
  if (!list.length) return '<p class="hint">Aucun événement.</p>';
  return `<ul class="events">${list.map(e => {
    const m = e.member_id ? D.member(e.member_id) : null;
    return `<li><time datetime="${esc(e.at)}">${fmtDate(e.at)}</time>${m ? chip(m) + ' <b>' + esc(m.pseudo) + '</b>' : '<b>Système</b>'} ${eventText(e)}</li>`;
  }).join('')}</ul>`;
}

async function renderHistory() {
  const h = ui.hist, el = $('#v-history');
  const params = Object.fromEntries(Object.entries(h).filter(([, v]) => v));
  const opt = (v, l, cur) => `<option value="${esc(v)}" ${String(cur) === String(v) ? 'selected' : ''}>${esc(l)}</option>`;
  let list;
  try { list = (await api('events', undefined, { project: SLUG, ...params })).events; } catch (e) { toastError(e); return; }
  if (document.activeElement?.closest('#v-history select')) return;   // ne pas fermer une liste ouverte
  el.innerHTML = `<div class="row">
      <label>Membre <select data-hist="member">${opt('', 'Tous', h.member)}${S.members.map(m => opt(m.id, m.pseudo + (m.active ? '' : ' (retiré)'), h.member)).join('')}</select></label>
      <label>Tâche <select data-hist="task">${opt('', 'Toutes', h.task)}${S.tasks.map(t => opt(t.code, t.code, h.task)).join('')}</select></label>
      <label>Type <select data-hist="type">${opt('', 'Tous', h.type)}${Object.entries(EVENT_TYPES).map(([k, l]) => opt(k, l, h.type)).join('')}</select></label>
      <a class="btn" href="api.php?${new URLSearchParams({ action: 'events', project: SLUG, format: 'csv', ...params })}">Exporter en CSV</a>
    </div><p class="hint">500 derniers événements affichés (l'export CSV contient tout).</p>${eventsHtml(list)}`;
}

// ---------- fiche détaillée ----------
function descHtml(desc) {
  const body = [];
  for (const l of desc) {
    if (l.startsWith('$ ')) {
      const last = body[body.length - 1];
      if (last && last.cmd) last.lines.push(l.slice(2)); else body.push({ cmd: true, lines: [l.slice(2)] });
    } else body.push({ cmd: false, text: l });
  }
  const inline = x => esc(x).replace(/`([^`]+)`/g, '<code>$1</code>').replace(/\*\*([^*]+)\*\*/g, '<b>$1</b>');
  return body.map(b => b.cmd ? `<pre><button class="copy">Copier</button><span>${esc(b.lines.join('\n'))}</span></pre>` : `<p>${inline(b.text)}</p>`).join('');
}

const links = codes => codes.map(c => `<button class="lnk" data-open="${esc(c)}">${esc(c)}</button>`).join(', ');

function actionsHtml(t) {
  if (!S.me) return '<p class="hint">Choisis qui tu es pour agir sur cette tâche. <button data-who>Qui es-tu ?</button></p>';
  const s = D.stateOf(t), mine = t.workers.some(w => w.member_id === S.me), res = t.reservation, resMine = res?.member_id === S.me;
  const b = (act, label, cls = '') => `<button class="${cls}" data-act="${act}" data-code="${esc(t.code)}">${label}</button>`;
  const out = [];
  if (mine) out.push(b('task.drop', 'Lâcher'));
  else if (s === 'can' && (!res || resMine)) out.push(b('task.take', 'Prendre', 'primary'));
  if (S.project.reservations_enabled && !t.done) {
    if (resMine) out.push(b('task.unreserve', 'Annuler la réservation'));
    else if (!res && !mine) out.push(b('task.reserve', 'Réserver'));
  }
  out.push(t.done ? b('task.undone', 'Décocher') : b('task.done', 'Marquer comme finie', mine ? 'primary' : ''));
  out.push(b('edit', 'Modifier la tâche'));
  return `<div class="actions">${out.join('')}</div>`;
}

function renderFiche() {
  const t = D.byCode[openCode], fiche = $('#fiche');
  const keep = Object.fromEntries($$('[data-keep]', fiche).map(x => [x.dataset.keep, x.value]));
  const scroll = fiche.scrollTop, s = D.stateOf(t), res = t.reservation && D.member(t.reservation.member_id);
  const finisher = t.done ? t.participants.filter(p => p.last_at >= (t.done_at || '')).map(p => D.member(p.member_id).pseudo) : [];
  const waiting = res ? t.deps.filter(d => !D.byCode[d].done) : [];
  fiche.innerHTML = `<button class="close" aria-label="Fermer la fiche">✕</button>
    <h3>${esc(t.code)} · ${esc(t.title)}</h3>
    <div class="meta">${esc(t.phase)} · <span class="badge ${s}">${esc(LABEL[s])}</span>${D.warn(t) ? ' <span class="badge warn">⚠ ' + (t.done ? 'prérequis non finis' : 'en cours mais bloquée') + '</span>' : ''}<br>
      Prérequis : ${links(t.deps) || 'aucun'} · Débloque : ${links(D.rdeps[t.code]) || 'rien'}
      ${t.workers.length && !t.done ? '<br>En cours : ' + t.workers.map(w => { const m = D.member(w.member_id); return chip(m) + ' ' + esc(m.pseudo) + ' depuis ' + fmtTime(w.started_at); }).join(', ') : ''}
      ${res ? '<br>Réservée par ' + chip(res, { dash: true }) + ' ' + esc(res.pseudo) + (waiting.length ? ' · en attente de : ' + esc(waiting.join(', ')) : '') : ''}</div>
    ${actionsHtml(t)}
    ${t.detail ? `<p><i>${esc(t.detail)}</i></p>` : ''}
    ${descHtml(t.desc)}
    <h4>Participants</h4>
    ${t.participants.length ? t.participants.map(p => { const m = D.member(p.member_id); return `<span class="who-chip${m.active ? '' : ' gone'}">${chip(m)} ${esc(m.pseudo)}</span>`; }).join('') : '<p class="hint">Personne pour l\'instant.</p>'}
    ${t.done ? `<p class="hint">Finie ${t.done_at ? fmtDate(t.done_at) : ''}${finisher.length ? ' par ' + esc(finisher.join(', ')) : ''}.</p>` : ''}
    <h4>Notes</h4>
    ${t.notes.map(n => { const m = D.member(n.member_id), own = n.member_id === S.me;
      return `<div class="note">${own ? `<span class="tools"><button data-note-edit="${n.id}">Modifier</button> <button data-note-del="${n.id}">Supprimer</button></span>` : ''}
        ${chip(m)} <b>${esc(m.pseudo)}</b> <small>${fmtDate(n.created_at)}${n.updated_at !== n.created_at ? ' (modifiée)' : ''}</small>
        ${ui.editingNote === n.id ? `<textarea rows="3" data-keep="edit-${n.id}">${esc(n.body)}</textarea><div class="row"><button class="primary" data-note-save="${n.id}">Enregistrer</button><button data-note-cancel>Annuler</button></div>`
          : `<div class="body">${esc(n.body)}</div>`}</div>`; }).join('') || '<p class="hint">Aucune note.</p>'}
    ${S.me ? `<textarea rows="3" placeholder="Ajouter une note (texte brut)" data-keep="new" aria-label="Nouvelle note"></textarea>
      <div class="row"><button data-note-add>Ajouter la note</button></div>` : ''}
    <h4>Historique de la tâche</h4><div id="f-events"><p class="hint">Chargement…</p></div>`;
  for (const [k, v] of Object.entries(keep)) { const x = $(`[data-keep="${k}"]`, fiche); if (x) x.value = v; }
  fiche.scrollTop = scroll;
  api('events', undefined, { project: SLUG, task: t.code })
    .then(r => { if (openCode === t.code) $('#f-events').innerHTML = eventsHtml(r.events); })
    .catch(() => {});
}

function openFiche(code) {
  if (!D.byCode[code]) return;
  if (!$('#fiche').classList.contains('open')) lastFocus = document.activeElement;
  openCode = code;
  ui.editingNote = null;
  renderFiche();
  $('#fiche').scrollTop = 0;
  $('#fiche').classList.add('open');
  $('#fiche .close').focus();
}

function closeFiche() {
  openCode = null;
  $('#fiche').classList.remove('open');
  const back = lastFocus?.dataset?.code && (document.getElementById('c-' + lastFocus.dataset.code) || $(`tr[data-code="${CSS.escape(lastFocus.dataset.code)}"]`));
  (back || lastFocus)?.focus?.();
}

async function copyText(text, btn) {
  try { await navigator.clipboard.writeText(text); }
  catch {   // HTTP sans TLS : l'API presse-papiers est indisponible, repli sur execCommand
    const ta = document.createElement('textarea'); ta.value = text; document.body.appendChild(ta); ta.select();
    document.execCommand('copy'); ta.remove();
  }
  btn.textContent = 'Copié';
}

// ---------- actions sur les tâches ----------
async function taskAction(action, code) {
  const t = D.byCode[code];
  if (action === 'edit') return openEditor(code);
  if (action === 'task.take' && D.current && D.current !== t
      && !confirm(`Tu es en cours sur ${D.current.code}. La lâcher pour prendre ${code} ?`)) return;
  if (action === 'task.reserve' && D.reserved && !confirm(`Tu as déjà réservé ${D.reserved.code}. La remplacer par ${code} ?`)) return;
  const r = await act(action, { code });
  if (r && action === 'task.done') doneToast(r);
}

function doneToast(r) {
  if (r.current) return toast(`Tâche <b>${esc(r.code)}</b> finie → tu passes sur <b>${esc(r.current)}</b>.`);
  let html = `Tâche <b>${esc(r.code)}</b> finie.`;
  if (r.reservation) html += ` Ta réservation <b>${esc(r.reservation.code)}</b> attend : ${esc(r.reservation.waiting.join(', '))}.`;
  else if (S.project.reservations_enabled) html += ' Réserve ta prochaine tâche :';
  else html += ' Prochaine tâche possible :';
  if (!r.reservation && r.suggestions.length) {
    html += `<div class="sugg">${r.suggestions.map(s => `<button data-open="${esc(s.code)}" title="${esc(s.title)}">${s.unblocked ? '🔓 ' : ''}${esc(s.code)} · ${esc(s.title)}</button>`).join('')}</div>`;
  }
  toast(html, { timeout: 12000 });
}

// ---------- modales : identité et éditeur ----------
function showModal(html) {
  const m = $('#modal');
  if (m.classList.contains('hidden')) m.returnFocus = document.activeElement;
  $('.modal-box', m).innerHTML = html;
  m.classList.remove('hidden');
  ($('[autofocus]', m) || $('input, select, textarea, button', m))?.focus();
}
function closeModal() {
  const m = $('#modal');
  if (m.classList.contains('hidden')) return false;
  m.classList.add('hidden');
  m.returnFocus?.focus?.();
  return true;
}

function openWho() {
  const act = S.members.filter(m => m.active);
  showModal(`<h2>Qui es-tu ?</h2>
    ${act.length ? `<div class="who-list">${act.map(m => `<button data-identify="${m.id}" class="${m.id === S.me ? 'on' : ''}">${chip(m)} ${esc(m.pseudo)}</button>`).join('')}</div>`
      : '<p>Aucun membre. Ajoute des membres dans les réglages.</p>'}
    <p class="hint">Choix mémorisé dans ce navigateur pour ce projet. Sans identité, tu peux consulter mais pas agir.</p>
    <div class="row">${S.me ? '<button data-identify="0">Ne plus être identifié</button>' : ''}<button data-close>Consulter sans identité</button></div>`);
}

function openEditor(code) {
  if (!S.me) return openWho();
  const t = code ? D.byCode[code] : null;
  if (!S.phases.length) return toastError(new Error('Crée d\'abord une phase dans les réglages.'));
  const phaseId = t ? S.phases.find(p => p.name === t.phase)?.id : S.phases[0].id;
  showModal(`<h2>${t ? 'Modifier la tâche ' + esc(t.code) : 'Nouvelle tâche'}</h2>
    <form id="editor" data-orig="${esc(t?.code ?? '')}">
      <label>Code <input name="code" required maxlength="12" pattern="[A-Za-z0-9_\\-]{1,12}" value="${esc(t?.code ?? '')}" autofocus></label>
      <label>Titre <input name="title" required maxlength="200" value="${esc(t?.title ?? '')}"></label>
      <label>Phase <select name="phase_id">${S.phases.map(p => `<option value="${p.id}" ${p.id === phaseId ? 'selected' : ''}>${esc(p.name)}</option>`).join('')}</select></label>
      <label>Résumé (une ligne) <input name="detail" maxlength="1000" value="${esc(t?.detail ?? '')}"></label>
      <fieldset><legend>Prérequis</legend><input type="search" placeholder="Rechercher…" data-dep-search aria-label="Rechercher un prérequis">
        <div class="deps-list">${S.tasks.filter(x => x !== t).map(x => `<label data-dep-label="${esc((x.code + ' ' + x.title).toLowerCase())}">
          <input type="checkbox" name="deps" value="${esc(x.code)}" ${t?.deps.includes(x.code) ? 'checked' : ''}> <b>${esc(x.code)}</b> ${esc(x.title)}</label>`).join('')}</div></fieldset>
      <label>Récap (une ligne par élément ; <code>$ commande</code> pour un bloc copiable, <code>\`code\`</code> et <code>**gras**</code> autorisés)
        <textarea name="desc" rows="8">${esc((t?.desc ?? []).join('\n'))}</textarea></label>
      <div class="row"><button class="primary">Enregistrer</button><button type="button" data-close>Annuler</button>
        ${t ? '<button type="button" class="danger" data-delete-task>Supprimer la tâche</button>' : ''}</div>
    </form>`);
}

async function saveEditor(form) {
  const orig = form.dataset.orig || null;
  const r = await act('task.save', {
    orig, code: form.elements.code.value, title: form.elements.title.value, phase_id: +form.elements.phase_id.value, detail: form.elements.detail.value,
    deps: $$('input[name=deps]:checked', form).map(i => i.value), desc: form.elements.desc.value.split('\n'),
  });
  if (!r) return;
  closeModal();
  toast(`Tâche <b>${esc(r.code)}</b> enregistrée.`);
  if (openCode === orig) openFiche(r.code);
}

async function deleteTask(code) {
  const deps = D.rdeps[code];
  const msg = deps.length ? `La tâche ${code} est un prérequis de : ${deps.join(', ')}. Ces liens seront retirés. Supprimer quand même ?`
    : `Supprimer la tâche ${code} ?`;
  if (!confirm(msg)) return;
  if (await act('task.delete', { code })) { closeModal(); closeFiche(); toast(`Tâche ${esc(code)} supprimée.`); }
}

// ---------- réglages ----------
function paletteHtml(sel, key) {
  return `<span class="palette">${S.palette.map(c => `<button type="button" data-pick="${key}" data-color="${c}" class="${c === sel ? 'sel' : ''}" style="background:${c}" aria-label="Couleur ${c}" title="${c}"></button>`).join('')}</span>
    <input type="color" value="${esc(sel)}" data-color-input="${key}" aria-label="Couleur libre">`;
}

function renderSettings() {
  const p = S.project, pv = ui.preview;
  $('#v-settings').innerHTML = `
    <section class="block"><h2>Projet</h2><form data-form="project">
      <label>Nom <input name="name" value="${esc(p.name)}" maxlength="120" required></label>
      <label>Description <textarea name="description" rows="3">${esc(p.description)}</textarea></label>
      <button class="primary">Enregistrer</button></form></section>
    <section class="block"><h2>Membres</h2>
      ${S.members.filter(m => m.active).map(m => `<form class="member-row" data-form="member" data-id="${m.id}">${chip(m)}
        <input name="pseudo" value="${esc(m.pseudo)}" maxlength="30" required aria-label="Pseudo">
        ${paletteHtml(m.color, 'm' + m.id)}<input type="hidden" name="color" value="${esc(m.color)}">
        <button>Enregistrer</button><button type="button" class="danger" data-remove-member="${m.id}">Retirer</button></form>`).join('')}
      <form class="member-row" data-form="member-add"><input name="pseudo" placeholder="Nouveau pseudo" maxlength="30" required aria-label="Nouveau pseudo">
        ${paletteHtml(S.palette[S.members.filter(m => m.active).length % S.palette.length], 'new')}<input type="hidden" name="color" value="${S.palette[S.members.filter(m => m.active).length % S.palette.length]}">
        <button class="primary">Ajouter</button></form>
      <p class="hint">Retirer un membre libère sa tâche en cours et annule sa réservation ; son historique et ses notes restent visibles.</p></section>
    <section class="block"><h2>Réservation</h2>
      <label><input type="checkbox" data-reservations ${p.reservations_enabled ? 'checked' : ''}> Autoriser la réservation de la tâche suivante</label>
      <p class="hint">La désactiver supprime toutes les réservations existantes.</p></section>
    <section class="block"><h2>Phases</h2>
      ${S.phases.map((ph, i) => `<form class="phase-row" data-form="phase" data-id="${ph.id}">
        <input name="name" value="${esc(ph.name)}" maxlength="120" required aria-label="Nom de la phase">
        <button>Renommer</button><button type="button" data-phase-move="-1" ${i ? '' : 'disabled'} aria-label="Monter">↑</button>
        <button type="button" data-phase-move="1" ${i < S.phases.length - 1 ? '' : 'disabled'} aria-label="Descendre">↓</button>
        <button type="button" data-phase-del ${S.tasks.some(t => t.phase === ph.name) ? 'disabled title="Phase non vide"' : ''}>Supprimer</button></form>`).join('')}
      <form class="phase-row" data-form="phase-add"><input name="name" placeholder="Nouvelle phase" maxlength="120" required aria-label="Nouvelle phase"><button class="primary">Ajouter</button></form></section>
    <section class="block"><h2>Import / export</h2>
      <p><a class="btn" href="api.php?action=export&project=${encodeURIComponent(SLUG)}">Exporter en template.json</a></p>
      <label>Réimporter un template.json (fusion par ID) <input type="file" accept=".json,application/json" data-import></label>
      ${pv ? `<div class="diff"><p><b>Aperçu :</b></p>
        <p>Ajoutées (${pv.diff.added.length}) : ${esc(pv.diff.added.join(', ') || '—')}</p>
        <p>Modifiées (${pv.diff.modified.length}) : ${esc(pv.diff.modified.map(m => m.code + ' (' + m.fields.join(', ') + ')').join(' ; ') || '—')}</p>
        <p>Supprimées (${pv.diff.removed.length}) : ${esc(pv.diff.removed.join(', ') || '—')}</p>
        <p class="hint">Les états, notes, participants et l'historique des tâches conservées sont gardés ; le « done » du JSON n'écrase pas l'état existant.</p>
        <div class="row"><button class="primary" data-import-apply>Appliquer</button><button data-import-cancel>Annuler</button></div></div>` : ''}
    </section>
    <section class="block"><h2>Supprimer le projet</h2>
      <form data-form="delete" class="row"><input name="confirm" placeholder="Retape le nom du projet" aria-label="Nom du projet pour confirmer">
      <button class="danger">Supprimer définitivement</button></form></section>`;
}

const settingsForms = {
  project: f => act('project.update', { name: f.elements.name.value, description: f.elements.description.value }).then(r => r && toast('Projet enregistré.')),
  member: f => act('member.update', { id: +f.dataset.id, pseudo: f.elements.pseudo.value, color: f.elements.color.value }).then(r => r && toast('Membre enregistré.')),
  'member-add': f => act('member.add', { pseudo: f.elements.pseudo.value, color: f.elements.color.value }),
  phase: f => act('phase.rename', { id: +f.dataset.id, name: f.elements.name.value }),
  'phase-add': f => act('phase.add', { name: f.elements.name.value }),
  delete: async f => {
    if (!S.me) return openWho();
    if (!confirm('Supprimer définitivement ce projet et tout son historique ?')) return;
    try { await api('project.delete', { confirm: f.elements.confirm.value }, { project: SLUG }); location.href = './'; } catch (e) { toastError(e); }
  },
};

// ---------- délégation d'événements ----------
document.addEventListener('click', async e => {
  const el = e.target.closest('button, a, .card, tbody tr, .toast');
  if (!el) return;
  const d = el.dataset;
  if (el.closest('#tabs') && d.view) return setView(d.view);
  if (el.id === 'who' || d.who !== undefined) return openWho();
  if (d.close !== undefined) return closeModal();
  if (d.open) { el.closest('.toast')?.remove(); return openFiche(d.open); }
  if (el.classList.contains('close')) return closeFiche();
  if (el.classList.contains('copy')) return copyText(el.nextElementSibling.textContent, el);
  if (d.act) return d.act === 'task.unreserve' ? act('task.unreserve') : taskAction(d.act, d.code);
  if (d.identify !== undefined) {
    try { await api('identify', { member_id: +d.identify || null }, { project: SLUG }); closeModal(); await load(); } catch (err) { toastError(err); }
    return;
  }
  if (d.sort) { ui.sort = ui.sort?.key === d.sort ? { key: d.sort, dir: -ui.sort.dir } : { key: d.sort, dir: 1 }; return renderTable(); }
  if (d.newTask !== undefined) return openEditor(null);
  if (d.deleteTask !== undefined) return deleteTask($('#editor').dataset.orig);
  if (d.noteAdd !== undefined) {
    const ta = $('#fiche [data-keep="new"]'), body = ta.value;
    ta.value = '';   // vidé avant le re-rendu (qui conserve les brouillons) ; restauré si erreur
    if (!await act('note.add', { code: openCode, body })) $('#fiche [data-keep="new"]').value = body;
    return;
  }
  if (d.noteEdit) { ui.editingNote = +d.noteEdit; return renderFiche(); }
  if (d.noteCancel !== undefined) { ui.editingNote = null; return renderFiche(); }
  if (d.noteSave) {
    const id = +d.noteSave, body = $(`#fiche [data-keep="edit-${id}"]`).value;
    if (await act('note.edit', { id, body })) { ui.editingNote = null; renderFiche(); }
    return;
  }
  if (d.noteDel) { if (confirm('Supprimer cette note ?')) act('note.delete', { id: +d.noteDel }); return; }
  if (d.pick) {
    const f = el.closest('form'); f.elements.color.value = d.color;
    $$('.palette button', f).forEach(b => b.classList.toggle('sel', b === el));
    $('[data-color-input]', f).value = d.color;
    return;
  }
  if (d.removeMember) {
    const m = D.member(+d.removeMember);
    if (confirm(`Retirer ${m.pseudo} ? Sa tâche en cours est libérée et sa réservation annulée.`)) act('member.remove', { id: m.id });
    return;
  }
  if (d.phaseMove) return act('phase.move', { id: +el.closest('form').dataset.id, dir: +d.phaseMove });
  if (d.phaseDel !== undefined) return act('phase.delete', { id: +el.closest('form').dataset.id });
  if (d.importApply !== undefined) {
    const r = await act('import.apply', { template: ui.preview.text });
    if (r) { ui.preview = null; renderSettings(); toast('Import appliqué.'); }
    return;
  }
  if (d.importCancel !== undefined) { ui.preview = null; return renderSettings(); }
  // clic sur une carte ou une ligne : fiche (sauf sur la case à cocher)
  if ((el.classList.contains('card') || el.matches('tbody tr')) && !e.target.closest('input')) openFiche(el.dataset.code);
});

document.addEventListener('change', async e => {
  const x = e.target, d = x.dataset;
  if (d.done) {
    if (!S.me) { x.checked = !x.checked; return openWho(); }
    return taskAction(x.checked ? 'task.done' : 'task.undone', d.done);
  }
  if (d.filter) { ui.f[d.filter] = x.value; return renderTable(); }
  if (d.hist) { ui.hist[d.hist] = x.value; x.blur(); return renderHistory(); }
  if (d.colorInput) { const f = x.closest('form'); f.elements.color.value = x.value; $$('.palette button', f).forEach(b => b.classList.toggle('sel', b.dataset.color === x.value)); return; }
  if (d.reservations !== undefined) {
    if (!x.checked && !confirm('Désactiver la réservation supprime toutes les réservations existantes. Continuer ?')) { x.checked = true; return; }
    const r = await act('project.reservations', { enabled: x.checked });
    if (!r) x.checked = !x.checked;
    return;
  }
  if (d.import !== undefined && x.files[0]) {
    if (!S.me) return openWho();
    const text = await x.files[0].text();
    try { ui.preview = { text, diff: await api('import.preview', { template: text }, { project: SLUG }) }; renderSettings(); }
    catch (err) { toastError(err); x.value = ''; }
  }
});

document.addEventListener('input', e => {
  if (e.target.dataset.depSearch === undefined) return;
  const q = e.target.value.toLowerCase();
  $$('[data-dep-label]').forEach(l => l.classList.toggle('hidden', !l.dataset.depLabel.includes(q)));
});

document.addEventListener('submit', e => {
  const f = e.target;
  e.preventDefault();
  if (f.id === 'editor') return saveEditor(f);
  settingsForms[f.dataset.form]?.(f);
});

document.addEventListener('keydown', e => {
  if (e.key === 'Escape') { if (!closeModal() && openCode) closeFiche(); return; }
  if (e.key === 'Enter' && (e.target.classList.contains('card') || e.target.matches('tbody tr'))) {
    e.preventDefault();   // sinon Entrée « clique » aussi le bouton Fermer qui reçoit le focus
    openFiche(e.target.dataset.code);
  }
});
$('#modal').addEventListener('click', e => { if (e.target.id === 'modal') closeModal(); });

load().catch(toastError);
