<?php
declare(strict_types=1);

/** Routeur : « / » = accueil, « ?p=slug » = page projet. */
require dirname(__DIR__) . '/src/Http.php';
require dirname(__DIR__) . '/src/View.php';
Http::headers();

$slug = (string)($_GET['p'] ?? '');
if ($slug !== '') {
    $p = Projects::bySlug($slug);
    if (!$p) {
        http_response_code(404);
        View::page('Projet introuvable', '<main class="home"><h1>Projet introuvable</h1><p><a href="./">← Retour à l\'accueil</a></p></main>', []);
        exit;
    }
    require dirname(__DIR__) . '/src/project.html.php';
    exit;
}

ob_start(); ?>
<main class="home">
  <header class="home-head">
    <h1>Projets</h1>
    <button id="new-btn" class="primary">Nouveau projet</button>
  </header>
  <form id="new-form" class="card-form hidden" autocomplete="off">
    <h2>Nouveau projet</h2>
    <label>Nom <input name="name" maxlength="120" placeholder="Laisser vide pour reprendre celui du template"></label>
    <label>Description <textarea name="description" rows="2" maxlength="5000"></textarea></label>
    <label>Membres initiaux (un pseudo par ligne, couleurs attribuées automatiquement)
      <textarea name="members" rows="4" placeholder="Alice&#10;Bob"></textarea></label>
    <label>Template (optionnel) <input type="file" name="template" accept=".json,application/json"></label>
    <p class="hint">Sans template, le projet démarre vide. Voir <code>docs/preprompt.txt</code> pour générer un template avec une IA.</p>
    <div class="row"><button class="primary">Créer</button> <button type="button" id="new-cancel">Annuler</button></div>
  </form>
  <ul class="projects">
  <?php $list = Projects::summaries(); if (!$list): ?>
    <li class="empty">Aucun projet pour l'instant.</li>
  <?php endif; foreach ($list as $p): $c = $p['counts']; $pct = $p['total'] ? round(100 * $c['done'] / $p['total']) : 0; ?>
    <li><a href="?p=<?= h(rawurlencode($p['slug'])) ?>">
      <b><?= h($p['name']) ?></b>
      <span class="desc"><?= h(mb_strimwidth($p['description'], 0, 160, '…')) ?></span>
      <span class="bar" title="Avancement <?= $pct ?> %"><span data-pct="<?= $pct ?>"></span></span>
      <span class="counts"><?= $c['done'] ?> finies · <?= $c['can'] ?> faisables · <?= $c['todo'] ?> bloquées · <?= $p['total'] ?> tâches</span>
      <span class="chips"><?php foreach ($p['members'] as $m) echo View::chip($m); ?></span>
    </a></li>
  <?php endforeach; ?>
  </ul>
</main>
<?php View::page('Gestion de projet', ob_get_clean(), ['common.js', 'home.js']);
