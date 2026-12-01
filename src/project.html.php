<?php
/** Coquille de la page projet ; tout le contenu est rendu par app.js à partir de l'état JSON. */
ob_start(); ?>
<header id="top">
  <a href="./" class="back" title="Tous les projets">←</a>
  <h1 id="p-name"><?= h($p['name']) ?></h1>
  <div class="legend" aria-label="Légende">
    <span><i class="lg done"></i>Finie</span>
    <span><i class="lg can"></i>Faisable</span>
    <span><i class="lg todo"></i>Bloquée</span>
    <span><i class="lg warn"></i>Prérequis non finis</span>
    <span><i class="lg dash"></i>Réservée</span>
  </div>
  <div class="bar" title="Avancement"><span id="prog"></span></div>
  <span id="count"></span>
  <button id="who" class="who"></button>
  <nav id="tabs" aria-label="Vues">
    <button data-view="tree">Vue arbre</button>
    <button data-view="table">Vue tableau</button>
    <button data-view="mine">Mes tâches</button>
    <button data-view="history">Historique</button>
    <button data-view="settings">Réglages</button>
  </nav>
</header>
<main id="views">
  <section id="v-tree" class="view"><div id="wrap"><svg id="lines" aria-hidden="true"></svg><div id="tree"></div></div></section>
  <section id="v-table" class="view hidden"></section>
  <section id="v-mine" class="view hidden pad"></section>
  <section id="v-history" class="view hidden pad"></section>
  <section id="v-settings" class="view hidden pad"></section>
</main>
<div id="info" role="status"></div>
<aside id="fiche" aria-label="Fiche de la tâche" tabindex="-1"></aside>
<div id="modal" class="modal hidden" role="dialog" aria-modal="true"><div class="modal-box"></div></div>
<?php View::page($p['name'] . ' : tâches', ob_get_clean(), ['common.js', 'tree.js', 'app.js'], 'data-page="project" data-slug="' . h($p['slug']) . '"');
