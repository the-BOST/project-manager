'use strict';
/* Vue arbre : une colonne par niveau, courbes SVG, survol amont/aval. */

const Tree = (() => {
  const tree = $('#tree'), svg = $('#lines'), wrap = $('#wrap'), info = $('#info');
  let D = null;           // données dérivées fournies par app.js
  let hovered = null;     // tâche survolée, conservée entre deux rendus
  const edges = [];

  function closure(id, next, acc = new Set()) {
    for (const n of next(id)) if (!acc.has(n)) { acc.add(n); closure(n, next, acc); }
    return acc;
  }

  /** Pastilles d'une carte : en cours (pleines) + réservation (pointillés). Rien sur une tâche finie. */
  function chips(t) {
    if (t.done) return '';
    const out = t.workers.map(w => { const m = D.member(w.member_id); return chip(m, { title: `${m.pseudo} : en cours depuis ${fmtTime(w.started_at)}` }); });
    if (t.reservation) { const m = D.member(t.reservation.member_id); out.push(chip(m, { dash: true, title: `${m.pseudo} : réservée` })); }
    return out.length ? `<div class="chips">${out.join('')}</div>` : '';
  }

  function render(d) {
    D = d;
    const tasks = D.S.tasks;
    const levels = tasks.length ? Math.max(...tasks.map(t => t.lvl)) + 1 : 0;
    let html = '';
    for (let l = 0; l < levels; l++) {
      html += `<div class="col"><h2>${l === 0 ? 'Niveau 0 · sans prérequis' : 'Niveau ' + l}</h2>`;
      for (const t of tasks.filter(t => t.lvl === l)) {
        const s = D.stateOf(t), cls = ['card', s, D.warn(t) ? 'warn' : '', D.isMine(t) ? 'mine' : ''].join(' ');
        html += `<div class="${cls}" id="c-${esc(t.code)}" data-code="${esc(t.code)}" tabindex="0" title="${esc(D.label(t))}">
          <div class="top"><input type="checkbox" data-done="${esc(t.code)}" ${t.done ? 'checked' : ''} ${D.S.me ? '' : 'disabled'}
            aria-label="Marquer ${esc(t.code)} comme finie" title="Marquer comme finie">
          <span><span class="id">${esc(t.code)}</span>${esc(t.title)}<div class="ph">${esc(t.phase)}</div></span></div>
          ${chips(t)}</div>`;
      }
      html += '</div>';
    }
    tree.innerHTML = html || '<p class="hint">Aucune tâche. Importe un template.json dans les réglages ou crée une tâche.</p>';
    drawLines();
    focus(hovered && D.byCode[hovered] ? hovered : null);
  }

  function drawLines() {
    if (!D || wrap.offsetParent === null) return;   // vue masquée : on redessinera à l'affichage
    const w = wrap.getBoundingClientRect(), sl = wrap.scrollLeft;
    svg.setAttribute('width', tree.scrollWidth + 40);
    svg.setAttribute('height', tree.scrollHeight + 40);
    svg.innerHTML = ''; edges.length = 0;
    for (const t of D.S.tasks) for (const d of t.deps) {
      const a = document.getElementById('c-' + d)?.getBoundingClientRect(), b = document.getElementById('c-' + t.code)?.getBoundingClientRect();
      if (!a || !b) continue;
      const x1 = a.right - w.left + sl, y1 = a.top + a.height / 2 - w.top;
      const x2 = b.left - w.left + sl, y2 = b.top + b.height / 2 - w.top, mx = (x1 + x2) / 2;
      const p = document.createElementNS('http://www.w3.org/2000/svg', 'path');
      p.setAttribute('d', `M${x1},${y1} C${mx},${y1} ${mx},${y2} ${x2},${y2}`);
      svg.appendChild(p); edges.push({ from: d, to: t.code, p });
    }
  }

  /** Survol / focus : met en évidence les tâches amont et aval, grise le reste, affiche l'encart. */
  function focus(id) {
    hovered = id;
    const up = id ? closure(id, i => D.byCode[i].deps) : new Set(), down = id ? closure(id, i => D.rdeps[i]) : new Set();
    for (const c of tree.querySelectorAll('.card')) {
      const code = c.dataset.code;
      c.classList.toggle('dim', !!id && code !== id && !up.has(code) && !down.has(code));
      c.classList.toggle('focus', code === id);
    }
    up.add(id); down.add(id);
    for (const e of edges) e.p.classList.toggle('hl', !!id && (up.has(e.from) && up.has(e.to) || down.has(e.from) && down.has(e.to)));
    if (!id) { info.style.display = 'none'; return; }
    const t = D.byCode[id], missing = t.deps.filter(d => !D.byCode[d].done);
    const who = t.workers.map(w => D.member(w.member_id).pseudo);
    info.innerHTML = `<b>${esc(t.code)} · ${esc(t.title)}</b>${t.detail ? esc(t.detail) + '<br>' : ''}
      <small>${esc(D.label(t))}<br>Prérequis : ${esc(t.deps.join(', ') || 'aucun')}${missing.length ? ' (manque ' + esc(missing.join(', ')) + ')' : ''}<br>
      Débloque : ${esc(D.rdeps[id].join(', ') || 'rien (tâche finale)')}<br>
      ${who.length && !t.done ? 'En cours : ' + esc(who.join(', ')) + '<br>' : ''}Clic ou Entrée = fiche détaillée</small>`;
    info.style.display = 'block';
  }

  tree.addEventListener('mouseover', e => { const c = e.target.closest('.card'); if (c && c.dataset.code !== hovered) focus(c.dataset.code); });
  tree.addEventListener('focusin', e => { const c = e.target.closest('.card'); if (c) focus(c.dataset.code); });
  tree.addEventListener('mouseleave', () => focus(null));
  tree.addEventListener('focusout', e => { if (!tree.contains(e.relatedTarget)) focus(null); });
  addEventListener('resize', drawLines);

  return { render, drawLines };
})();
