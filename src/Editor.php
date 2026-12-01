<?php
declare(strict_types=1);

/** Éditeur : tâches, phases et notes. */
final class Editor
{
    /** Crée ($orig null) ou modifie une tâche. Refuse les cycles en indiquant le cycle. */
    public static function saveTask(int $projectId, int $memberId, ?string $orig, array $in): array
    {
        $code = trim((string)($in['code'] ?? ''));
        if (!preg_match(Import::CODE_RE, $code)) throw new UserError('Code invalide (lettres, chiffres, _ ou -, 12 caractères max).');
        $title = trim((string)($in['title'] ?? ''));
        if ($title === '' || mb_strlen($title) > 200) throw new UserError('Titre obligatoire (200 caractères max).');
        $detail = trim((string)($in['detail'] ?? ''));
        if (mb_strlen($detail) > 1000) throw new UserError('Résumé trop long (1000 caractères max).');
        $desc = array_values(array_filter(array_map('trim', (array)($in['desc'] ?? [])), fn($l) => $l !== ''));
        if (count($desc) > 300) throw new UserError('Récap trop long (300 lignes max).');
        $phaseId = (int)($in['phase_id'] ?? 0);
        if (!Db::val('SELECT 1 FROM phases WHERE id = ? AND project_id = ?', [$phaseId, $projectId])) throw new UserError('Phase introuvable.');
        $deps = array_values(array_unique(array_map('strval', (array)($in['deps'] ?? []))));

        $old = $orig === null ? null : Tasks::find($projectId, $orig);
        $clash = Db::val('SELECT code FROM tasks WHERE project_id = ? AND lower(code) = lower(?) AND id <> ?', [$projectId, $code, $old['id'] ?? 0]);
        if ($clash) throw new UserError("Le code « $clash » existe déjà.");

        // Vérification du graphe complet avec la tâche modifiée.
        $graph = [];
        foreach (Tasks::load($projectId) as $t) {
            if ($old && $t['id'] === (int)$old['id']) continue;
            $graph[] = ['id' => $t['code'], 'deps' => array_map(fn($d) => $d === $orig ? $code : $d, $t['deps'])];
        }
        $graph[] = ['id' => $code, 'deps' => array_map(fn($d) => $d === $orig ? $code : $d, $deps)];
        Import::checkGraph($graph);

        $descJson = json_encode($desc, JSON_UNESCAPED_UNICODE);
        if ($old) {
            Db::run('UPDATE tasks SET code = ?, title = ?, detail = ?, desc_json = ?, phase_id = ? WHERE id = ?',
                [$code, $title, $detail, $descJson, $phaseId, $old['id']]);
            $id = (int)$old['id'];
        } else {
            $pos = (int)Db::val('SELECT COALESCE(MAX(position), 0) + 1 FROM tasks WHERE project_id = ?', [$projectId]);
            Db::run('INSERT INTO tasks (project_id, code, phase_id, title, detail, desc_json, position) VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$projectId, $code, $phaseId, $title, $detail, $descJson, $pos]);
            $id = Db::lastId();
        }
        Db::run('DELETE FROM task_deps WHERE task_id = ?', [$id]);
        foreach ($deps as $d) {
            $d = $d === $orig ? $code : $d;
            Db::run('INSERT INTO task_deps (task_id, dep_task_id) SELECT ?, id FROM tasks WHERE project_id = ? AND code = ?', [$id, $projectId, $d]);
        }
        Events::log($projectId, $old ? 'task.updated' : 'task.created', $id, $memberId,
            ['code' => $code, 'title' => $title] + ($old && $old['code'] !== $code ? ['old_code' => $old['code']] : []));
        return ['code' => $code];
    }

    public static function deleteTask(int $projectId, int $memberId, string $code): array
    {
        $t = Tasks::find($projectId, $code);
        Db::run('DELETE FROM tasks WHERE id = ?', [$t['id']]);  // liens, en cours, réservations : ON DELETE CASCADE
        Events::log($projectId, 'task.deleted', null, $memberId, ['code' => $code, 'title' => $t['title']]);
        return [];
    }

    private static function phaseName(string $name): string
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 120) throw new UserError('Nom de phase obligatoire (120 caractères max).');
        return $name;
    }

    private static function phaseExists(int $projectId, string $name, int $except = 0): void
    {
        if (Db::val('SELECT 1 FROM phases WHERE project_id = ? AND name = ? AND id <> ?', [$projectId, $name, $except])) {
            throw new UserError("La phase « $name » existe déjà.");
        }
    }

    public static function addPhase(int $projectId, int $memberId, string $name): array
    {
        $name = self::phaseName($name);
        self::phaseExists($projectId, $name);
        $pos = (int)Db::val('SELECT COALESCE(MAX(position), -1) + 1 FROM phases WHERE project_id = ?', [$projectId]);
        Db::run('INSERT INTO phases (project_id, name, position) VALUES (?, ?, ?)', [$projectId, $name, $pos]);
        Events::log($projectId, 'phase.added', null, $memberId, ['name' => $name]);
        return [];
    }

    public static function renamePhase(int $projectId, int $memberId, int $id, string $name): array
    {
        $old = Db::val('SELECT name FROM phases WHERE id = ? AND project_id = ?', [$id, $projectId]) ?: throw new UserError('Phase introuvable.');
        $name = self::phaseName($name);
        self::phaseExists($projectId, $name, $id);
        Db::run('UPDATE phases SET name = ? WHERE id = ?', [$name, $id]);
        Events::log($projectId, 'phase.renamed', null, $memberId, ['name' => $name, 'old' => $old]);
        return [];
    }

    /** Déplace une phase d'un cran ($dir = -1 ou +1). */
    public static function movePhase(int $projectId, int $memberId, int $id, int $dir): array
    {
        $ids = array_map('intval', array_column(Db::all('SELECT id FROM phases WHERE project_id = ? ORDER BY position, id', [$projectId]), 'id'));
        $i = array_search($id, $ids, true);
        if ($i === false) throw new UserError('Phase introuvable.');
        $j = $i + ($dir < 0 ? -1 : 1);
        if ($j < 0 || $j >= count($ids)) return [];
        [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
        foreach ($ids as $pos => $pid) Db::run('UPDATE phases SET position = ? WHERE id = ?', [$pos, $pid]);
        Events::log($projectId, 'phase.moved', null, $memberId, ['name' => Db::val('SELECT name FROM phases WHERE id = ?', [$id])]);
        return [];
    }

    public static function deletePhase(int $projectId, int $memberId, int $id): array
    {
        $name = Db::val('SELECT name FROM phases WHERE id = ? AND project_id = ?', [$id, $projectId]) ?: throw new UserError('Phase introuvable.');
        if (Db::val('SELECT 1 FROM tasks WHERE phase_id = ?', [$id])) throw new UserError("La phase « $name » contient des tâches : déplace-les d'abord.");
        Db::run('DELETE FROM phases WHERE id = ?', [$id]);
        Events::log($projectId, 'phase.deleted', null, $memberId, ['name' => $name]);
        return [];
    }

    // ---- notes (texte brut) ----

    private static function body(string $b): string
    {
        $b = trim(str_replace("\r\n", "\n", $b));
        if ($b === '' || mb_strlen($b) > 10000) throw new UserError('Note vide ou trop longue (10 000 caractères max).');
        return $b;
    }

    public static function addNote(int $projectId, int $memberId, string $code, string $body): array
    {
        $t = Tasks::find($projectId, $code);
        Db::run('INSERT INTO notes (task_id, member_id, body, created_at, updated_at) VALUES (?, ?, ?, ?, ?)',
            [$t['id'], $memberId, self::body($body), Db::now(), Db::now()]);
        Events::log($projectId, 'note.added', (int)$t['id'], $memberId, ['code' => $code]);
        return [];
    }

    /** Modifie ($body) ou supprime ($body null) une note dont on est l'auteur. */
    public static function changeNote(int $projectId, int $memberId, int $noteId, ?string $body): array
    {
        $n = Db::one('SELECT n.*, t.code FROM notes n JOIN tasks t ON t.id = n.task_id WHERE n.id = ? AND t.project_id = ?', [$noteId, $projectId]);
        if (!$n) throw new UserError('Note introuvable.');
        if ((int)$n['member_id'] !== $memberId) throw new UserError('Tu ne peux modifier que tes propres notes.');
        if ($body === null) Db::run('DELETE FROM notes WHERE id = ?', [$noteId]);
        else Db::run('UPDATE notes SET body = ?, updated_at = ? WHERE id = ?', [self::body($body), Db::now(), $noteId]);
        Events::log($projectId, $body === null ? 'note.deleted' : 'note.edited', (int)$n['task_id'], $memberId, ['code' => $n['code']]);
        return [];
    }
}
