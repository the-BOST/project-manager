<?php
declare(strict_types=1);

/** Tests CLI sans framework : php tests/run.php (base SQLite temporaire). */

$root = dirname(__DIR__);
$db = sys_get_temp_dir() . '/gp-test-' . getmypid() . '.sqlite';
putenv("GP_DB=$db");
require "$root/src/Http.php";

$fails = 0;
$count = 0;
function ok(bool $cond, string $msg): void
{
    global $fails, $count;
    $count++;
    if (!$cond) { $fails++; echo "ÉCHEC : $msg\n"; }
}
function throws(callable $fn, string $needle, string $msg): void
{
    try { $fn(); ok(false, "$msg (aucune erreur levée)"); }
    catch (UserError $e) { ok(str_contains($e->getMessage(), $needle), "$msg — message reçu : " . $e->getMessage()); }
}
function tpl(array $tasks, array $extra = []): string
{
    return json_encode(['schema_version' => 1, 'project' => ['name' => 'T', 'description' => '']] + $extra + ['tasks' => $tasks]);
}
function t(string $id, array $deps = [], bool $done = false, string $phase = 'P1'): array
{
    return ['id' => $id, 'phase' => $phase, 'title' => "Tâche $id", 'detail' => '', 'deps' => $deps, 'done' => $done, 'desc' => []];
}
function w(int $pid, callable $fn): array { return Db::write($pid, $fn); }
function st(int $pid): array { return Tasks::states($pid); }
function cur(int $m): ?string { return Tasks::current($m)['code'] ?? null; }
function resv(int $m): ?string { return Tasks::reservation($m)['code'] ?? null; }

// ---- graphe : états, niveaux, cycles ----
$deps = ['A' => [], 'B' => ['A'], 'C' => ['A', 'B'], 'D' => []];
ok(Graph::levels($deps) === ['A' => 0, 'B' => 1, 'C' => 2, 'D' => 0], 'niveaux = plus long chemin');
ok(Graph::states($deps, ['A' => true]) === ['A' => 'done', 'B' => 'can', 'C' => 'todo', 'D' => 'can'], 'états vert/bleu/noir');
ok(Graph::states($deps, ['C' => true])['C'] === 'done', 'finie même si prérequis non finis (avertissement orange côté UI)');
ok(Graph::findCycle($deps) === null, 'pas de cycle');
ok(Graph::findCycle(['A' => ['C'], 'B' => ['A'], 'C' => ['B']]) === ['A', 'C', 'B', 'A'], 'cycle détecté et renvoyé');

// ---- import : cas valides / invalides ----
$ok = Import::parse(tpl([t('A1'), t('A2', ['A1'], true, 'P2')]));
ok($ok['phases'] === ['P1', 'P2'], 'phases déduites dans l\'ordre d\'apparition');
throws(fn() => Import::parse('{'), 'JSON invalide', 'JSON cassé');
throws(fn() => Import::parse(tpl([t('A1'), t('A1')])), 'A1 : id en double', 'id en double');
throws(fn() => Import::parse(tpl([t('A 1')])), 'id invalide', 'format d\'id');
throws(fn() => Import::parse(tpl([t('A1', ['ZZ'])])), '« ZZ » n\'existe pas', 'prérequis inexistant');
throws(fn() => Import::parse(tpl([t('A1', ['A1'])])), 'elle-même', 'auto-dépendance');
throws(fn() => Import::parse(tpl([t('A', ['B']), t('B', ['A'])])), 'Cycle de prérequis : A → B → A', 'cycle à l\'import');
throws(fn() => Import::parse(tpl([t('A1', [], false, 'X')], ['phases' => ['P1']])), 'n\'est pas dans « phases »', 'phase inconnue');
throws(fn() => Import::parse(str_repeat(' ', Import::MAX_BYTES + 1)), '2 Mo', 'taille max');
throws(fn() => Import::parse(tpl([['id' => 'A1', 'phase' => 'P', 'title' => ['x']]])), 'texte attendu', 'type de champ');

// ---- exemples fournis : valides, niveaux de l'exemple supervision figés ----
foreach (glob("$root/examples/*.json") as $f) {
    try { Import::parse(file_get_contents($f)); ok(true, ''); } catch (UserError $e) { ok(false, basename($f) . ' : ' . $e->getMessage()); }
}
$sup = Import::parse(file_get_contents("$root/examples/supervision.template.json"));
$gdeps = array_column($sup['tasks'], 'deps', 'id');
ok(Graph::levels($gdeps) == json_decode(file_get_contents("$root/tests/fixtures/supervision-levels.json"), true), 'supervision : niveaux attendus');

// ---- règles métier ----
$slug = Projects::create('Projet test', '', ['Alice', 'Bob', 'Carol'], tpl([t('A'), t('B', ['A']), t('C', ['B']), t('D'), t('E', ['A'])]));
$p = Projects::bySlug($slug);
$pid = (int)$p['id'];
[$al, $bo, $ca] = array_map(fn($m) => $m['id'], Members::all($pid));
ok(count(Projects::state($p, $al)['tasks']) === 5, 'projet créé avec import');
throws(fn() => Members::add($pid, null, 'alice'), 'déjà pris', 'pseudo unique insensible à la casse');

// prendre
throws(fn() => w($pid, fn() => Tasks::take($pid, $al, 'B')), 'pas faisable', 'on ne prend pas une tâche noire');
w($pid, fn() => Tasks::take($pid, $al, 'A'));
w($pid, fn() => Tasks::take($pid, $bo, 'A'));
ok(cur($al) === 'A' && cur($bo) === 'A', 'plusieurs membres en cours sur la même tâche');
w($pid, fn() => Tasks::take($pid, $al, 'D'));
ok(cur($al) === 'D', 'prendre une autre tâche libère la précédente (1 en cours max)');
w($pid, fn() => Tasks::drop($pid, $al, 'D'));
ok(cur($al) === null, 'lâcher');

// réserver
w($pid, fn() => Tasks::reserve($pid, $ca, 'D'));
throws(fn() => w($pid, fn() => Tasks::take($pid, $al, 'D')), 'réservée par Carol', 'tâche réservée par un autre : prise impossible');
throws(fn() => w($pid, fn() => Tasks::reserve($pid, $al, 'D')), 'déjà réservée', '1 réservation max par tâche');
w($pid, fn() => Tasks::take($pid, $ca, 'D'));
ok(cur($ca) === 'D' && resv($ca) === null, 'prendre sa tâche réservée consomme la réservation');
throws(fn() => w($pid, fn() => Tasks::reserve($pid, $ca, 'D')), 'déjà en cours', 'pas de réservation sur sa tâche en cours');

// clôture avec réservation bleue → passe en cours
w($pid, fn() => Tasks::reserve($pid, $bo, 'D'));          // Bob (en cours sur A) réserve D (bleue)
ok(resv($bo) === 'D' && cur($bo) === 'A', 'réserver une tâche bleue en étant en cours la laisse réservée');
w($pid, fn() => Tasks::reserve($pid, $al, 'C'));          // Alice (libre) réserve C (noire)
$r = w($pid, fn() => Tasks::finish($pid, $ca, 'A'));
ok(in_array($bo, $r['freed'], true) && in_array('B', $r['unblocked'], true) && in_array('E', $r['unblocked'], true), 'clôture : membres libérés + tâches débloquées');
ok(cur($bo) === 'D' && resv($bo) === null, 'clôture : la réservation bleue devient la tâche en cours');
$parts = array_column(Db::all('SELECT member_id FROM task_participants x JOIN tasks t ON t.id = x.task_id WHERE t.code = ? AND t.project_id = ?', ['A', $pid]), 'member_id');
ok(in_array($bo, $parts) && in_array($ca, $parts) && in_array($al, $parts), 'participants : en cours + celui qui coche + anciens');
ok(Db::val("SELECT COUNT(*) FROM task_workers w JOIN tasks t ON t.id = w.task_id WHERE t.code = 'A' AND t.project_id = ?", [$pid]) == 0, 'clôture : plus personne en cours sur A');

// réservation noire : attend, puis promotion auto quand elle devient bleue
ok(resv($al) === 'C' && Tasks::missing((int)Tasks::reservation($al)['id']) === ['B'], 'réservation noire : en attente de B');
w($pid, fn() => Tasks::take($pid, $ca, 'B'));
w($pid, fn() => Tasks::finish($pid, $ca, 'B'));
ok(cur($al) === 'C' && resv($al) === null, 'promotion auto de la réservation noire devenue bleue (membre libre)');
$sug = Tasks::suggestions($pid, $ca, ['E']);
ok(($sug[0]['code'] ?? '') === 'E', 'suggestions : tâches débloquées en tête');

// pas de promotion si le membre est déjà en cours
w($pid, fn() => Tasks::unfinish($pid, $ca, 'B'));         // C redevient noire (Alice reste en cours, avertissement)
ok(st($pid)['C'] === 'todo' && cur($al) === 'C', 'décocher : membres en cours conservés sur une tâche redevenue noire');
w($pid, fn() => Tasks::finish($pid, $bo, 'D'));
w($pid, fn() => Tasks::take($pid, $bo, 'E'));
w($pid, fn() => Tasks::reserve($pid, $ca, 'C'));
throws(fn() => w($pid, fn() => Tasks::reserve($pid, $ca, 'D')), 'déjà finie', 'pas de réservation sur une tâche finie');
w($pid, fn() => Tasks::finish($pid, $bo, 'B'));
ok(cur($ca) === 'C' && cur($al) === 'C', 'réservation noire devenue bleue (membre libre) : promotion, à côté d\'Alice déjà en cours');

// désactivation des réservations
w($pid, fn() => Projects::setReservations($pid, $al, false));
ok(Db::val('SELECT COUNT(*) FROM reservations') == 0, 'désactiver supprime toutes les réservations');
ok(Db::val("SELECT COUNT(*) FROM events WHERE type = 'reservations.disabled'") == 1, 'événement de désactivation');
throws(fn() => w($pid, fn() => Tasks::reserve($pid, $al, 'D')), 'désactivée', 'réservation refusée quand désactivée');
w($pid, fn() => Projects::setReservations($pid, $al, true));

// retrait d'un membre
w($pid, fn() => Tasks::reserve($pid, $bo, 'C'));
throws(fn() => w($pid, fn() => Tasks::reserve($pid, $bo, 'C')), 'déjà réservé', 'double réservation');
w($pid, fn() => Editor::addNote($pid, $bo, 'E', "ligne 1\nligne 2"));
w($pid, fn() => Members::remove($pid, $al, $bo));
ok(cur($bo) === null && resv($bo) === null, 'retrait : tâche libérée et réservation annulée');
ok(Db::val('SELECT COUNT(*) FROM notes WHERE member_id = ?', [$bo]) == 1, 'retrait : notes conservées');
ok(Http::me($pid) === null, 'pas d\'identité sans cookie');
$_COOKIE["gp_who_$pid"] = (string)$bo;
ok(Http::me($pid) === null, 'un membre retiré ne peut plus agir');

// notes : seulement les siennes
$nid = (int)Db::val('SELECT id FROM notes');
throws(fn() => w($pid, fn() => Editor::changeNote($pid, $al, $nid, 'x')), 'propres notes', 'modifier la note d\'un autre');

// éditeur : cycle refusé, renommage
$ph = (int)Db::val('SELECT id FROM phases WHERE project_id = ?', [$pid]);
throws(fn() => w($pid, fn() => Editor::saveTask($pid, $al, 'A', ['code' => 'A', 'title' => 'A', 'phase_id' => $ph, 'deps' => ['C']])),
    'Cycle de prérequis', 'éditeur : cycle refusé');
w($pid, fn() => Editor::saveTask($pid, $al, 'A', ['code' => 'A0', 'title' => 'A renommée', 'phase_id' => $ph, 'deps' => []]));
ok(array_column(Tasks::load($pid), 'deps', 'code')['B'] === ['A0'], 'renommage : les liens suivent');

// réimport : fusion par ID
$before = Tasks::load($pid);
$new = tpl([t('A0'), t('B', ['A0']), array_merge(t('C', ['B']), ['title' => 'C modifiée']), t('F', [], true)]);
$diff = Import::diff($pid, Import::parse($new));
ok($diff['added'] === ['F'] && $diff['removed'] === ['D', 'E']
    && $diff['modified'] === [['code' => 'A0', 'fields' => ['title']], ['code' => 'C', 'fields' => ['title']]], 'aperçu du réimport');
w($pid, fn() => Import::apply($pid, Import::parse($new), $al));
$after = array_column(Tasks::load($pid), null, 'code');
ok($after['A0']['done'] === true && $after['B']['done'] === true, 'réimport : le done du JSON n\'écrase pas l\'état existant');
ok($after['F']['done'] === true && !isset($after['E']) && $after['C']['title'] === 'C modifiée', 'réimport : ajout, suppression, modification');
ok(count(Events::list($pid, ['task' => 'E'])) > 0, 'historique d\'une tâche supprimée conservé');

// export → réimport stable
$exp = json_encode(Import::export($pid));
ok(Import::diff($pid, Import::parse($exp)) === ['added' => [], 'modified' => [], 'removed' => []], 'export puis réimport : aucun changement');
ok(Projects::state($p, $al)['project']['rev'] < (int)Projects::bySlug($slug)['rev'] + 1, 'rev incrémenté');
ok(str_contains(Events::csv($pid, []), 'task.done'), 'export CSV');

// suppression du projet
throws(fn() => Projects::delete($pid, 'mauvais'), 'ne correspond pas', 'suppression : il faut retaper le nom');
Projects::delete($pid, 'Projet test');
ok(Projects::bySlug($slug) === null, 'projet supprimé');

@unlink($db); @unlink("$db-wal"); @unlink("$db-shm");
echo $fails ? "$fails échec(s) sur $count vérifications.\n" : "OK : $count vérifications.\n";
exit($fails ? 1 : 0);
