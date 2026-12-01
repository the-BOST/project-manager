<?php
declare(strict_types=1);

/**
 * API JSON. GET : rev, state, events, export. POST (JSON + en-tête X-CSRF-Token) : toutes les actions.
 * Erreurs : {"error": "message en français"}.
 */
require dirname(__DIR__) . '/src/Http.php';
Http::headers();

try {
    $action = (string)($_GET['action'] ?? '');
    $post = $_SERVER['REQUEST_METHOD'] === 'POST';
    $in = [];
    if ($post) {
        Http::checkCsrf();
        $raw = file_get_contents('php://input', false, null, 0, Import::MAX_BYTES * 2 + 65536);
        $in = json_decode($raw ?: '{}', true);
        if (!is_array($in)) throw new UserError('Requête invalide.');
    }

    if ($action === 'project.create' && $post) {
        $slug = Projects::create((string)($in['name'] ?? ''), (string)($in['description'] ?? ''),
            (array)($in['members'] ?? []), isset($in['template']) ? (string)$in['template'] : null);
        Http::json(['slug' => $slug]);
    }

    $p = Projects::bySlug((string)($_GET['project'] ?? '')) ?? throw new UserError('Projet introuvable.');
    $pid = (int)$p['id'];
    $me = Http::me($pid);

    if (!$post) {
        switch ($action) {
            case 'rev':
                Http::json(['rev' => (int)$p['rev']]);
            case 'state':
                Http::json(Projects::state($p, $me));
            case 'events':
                $f = array_intersect_key($_GET, ['member' => 1, 'task' => 1, 'type' => 1]);
                if (($_GET['format'] ?? '') === 'csv') {
                    header('Content-Type: text/csv; charset=utf-8');
                    header('Content-Disposition: attachment; filename="historique-' . $p['slug'] . '.csv"');
                    echo Events::csv($pid, $f);
                    exit;
                }
                Http::json(['events' => Events::list($pid, $f)]);
            case 'export':
                header('Content-Disposition: attachment; filename="' . $p['slug'] . '.template.json"');
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(Import::export($pid), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
                exit;
        }
        throw new UserError('Action inconnue.');
    }

    // Choisir son identité ne demande pas d'être identifié.
    if ($action === 'identify') {
        $m = isset($in['member_id']) ? (int)$in['member_id'] : null;
        if ($m && !Members::get($pid, $m)) throw new UserError('Membre introuvable.');
        Http::setMe($pid, $m ?: null);
        Http::json(['ok' => true]);
    }
    if ($me === null) throw new UserError("Choisis d'abord qui tu es (bouton « Qui es-tu ? »).");

    $code = (string)($in['code'] ?? '');
    if ($action === 'import.preview') {
        Http::json(Import::diff($pid, Import::parse((string)($in['template'] ?? ''))));
    }
    if ($action === 'project.delete') {
        Projects::delete($pid, (string)($in['confirm'] ?? ''));
        Http::json(['ok' => true]);
    }

    $ops = [
        'task.take' => fn() => Tasks::take($pid, $me, $code),
        'task.drop' => fn() => Tasks::drop($pid, $me, $code),
        'task.reserve' => fn() => Tasks::reserve($pid, $me, $code),
        'task.unreserve' => fn() => Tasks::unreserve($pid, $me),
        'task.done' => fn() => Tasks::finish($pid, $me, $code),
        'task.undone' => fn() => Tasks::unfinish($pid, $me, $code),
        'task.save' => fn() => Editor::saveTask($pid, $me, isset($in['orig']) ? (string)$in['orig'] : null, $in),
        'task.delete' => fn() => Editor::deleteTask($pid, $me, $code),
        'phase.add' => fn() => Editor::addPhase($pid, $me, (string)($in['name'] ?? '')),
        'phase.rename' => fn() => Editor::renamePhase($pid, $me, (int)($in['id'] ?? 0), (string)($in['name'] ?? '')),
        'phase.move' => fn() => Editor::movePhase($pid, $me, (int)($in['id'] ?? 0), (int)($in['dir'] ?? 0)),
        'phase.delete' => fn() => Editor::deletePhase($pid, $me, (int)($in['id'] ?? 0)),
        'note.add' => fn() => Editor::addNote($pid, $me, $code, (string)($in['body'] ?? '')),
        'note.edit' => fn() => Editor::changeNote($pid, $me, (int)($in['id'] ?? 0), (string)($in['body'] ?? '')),
        'note.delete' => fn() => Editor::changeNote($pid, $me, (int)($in['id'] ?? 0), null),
        'member.add' => fn() => ['id' => Members::add($pid, $me, (string)($in['pseudo'] ?? ''), (string)($in['color'] ?? '') ?: null)],
        'member.update' => fn() => Members::update($pid, $me, (int)($in['id'] ?? 0), (string)($in['pseudo'] ?? ''), (string)($in['color'] ?? '')),
        'member.remove' => fn() => Members::remove($pid, $me, (int)($in['id'] ?? 0)),
        'project.update' => fn() => Projects::update($pid, $me, (string)($in['name'] ?? ''), (string)($in['description'] ?? '')),
        'project.reservations' => fn() => Projects::setReservations($pid, $me, (bool)($in['enabled'] ?? false)),
        'import.apply' => fn() => Import::apply($pid, Import::parse((string)($in['template'] ?? '')), $me),
    ];
    if (!isset($ops[$action])) throw new UserError('Action inconnue.');
    $res = Db::write($pid, $ops[$action]);

    // Après une clôture : où en est l'utilisateur (tâche suivante ou suggestions) ?
    if ($action === 'task.done') {
        $cur = Tasks::current($me);
        $resv = Tasks::reservation($me);
        $res = [
            'code' => $code,
            'current' => $cur['code'] ?? null,
            'reservation' => $resv ? ['code' => $resv['code'], 'waiting' => Tasks::missing((int)$resv['id'])] : null,
            'suggestions' => $cur ? [] : Tasks::suggestions($pid, $me, $res['unblocked']),
        ];
    }
    Http::json(['ok' => true] + $res);
} catch (UserError $e) {
    Http::json(['error' => $e->getMessage()], 400);
} catch (Throwable $e) {
    error_log('gestion-projet : ' . $e);
    Http::json(['error' => 'Erreur interne du serveur.'], 500);
}
