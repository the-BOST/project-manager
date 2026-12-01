<?php
declare(strict_types=1);

/** Lecture des tâches et règles métier : prendre, lâcher, réserver, terminer. */
final class Tasks
{
    /** Toutes les tâches du projet, triées par phase puis position, avec leurs prérequis (codes). */
    public static function load(int $projectId): array
    {
        $rows = Db::all('SELECT t.*, p.name AS phase FROM tasks t JOIN phases p ON p.id = t.phase_id
            WHERE t.project_id = ? ORDER BY p.position, p.id, t.position, t.id', [$projectId]);
        $deps = [];
        foreach (Db::all('SELECT d.task_id, t.code FROM task_deps d JOIN tasks t ON t.id = d.dep_task_id
            WHERE t.project_id = ? ORDER BY t.position, t.id', [$projectId]) as $d) {
            $deps[$d['task_id']][] = $d['code'];
        }
        return array_map(fn($r) => [
            'id' => (int)$r['id'], 'code' => $r['code'], 'phase' => $r['phase'], 'phase_id' => (int)$r['phase_id'],
            'title' => $r['title'], 'detail' => $r['detail'], 'deps' => $deps[$r['id']] ?? [],
            'desc' => json_decode($r['desc_json'], true) ?: [], 'done' => (bool)$r['done'], 'done_at' => $r['done_at'],
        ], $rows);
    }

    /** [code => 'done'|'can'|'todo'] */
    public static function states(int $projectId): array
    {
        $deps = $done = [];
        foreach (Db::all('SELECT id, code, done FROM tasks WHERE project_id = ?', [$projectId]) as $t) {
            $deps[$t['code']] = [];
            $done[$t['code']] = (bool)$t['done'];
        }
        foreach (Db::all('SELECT a.code AS t, b.code AS d FROM task_deps x JOIN tasks a ON a.id = x.task_id
            JOIN tasks b ON b.id = x.dep_task_id WHERE a.project_id = ?', [$projectId]) as $r) {
            $deps[$r['t']][] = $r['d'];
        }
        return Graph::states($deps, $done);
    }

    public static function find(int $projectId, string $code): array
    {
        $t = Db::one('SELECT * FROM tasks WHERE project_id = ? AND code = ?', [$projectId, $code]);
        if (!$t) throw new UserError("Tâche « $code » introuvable.");
        return $t;
    }

    /** Prérequis non finis d'une tâche (pour « en attente de : X, Y »). */
    public static function missing(int $taskId): array
    {
        return array_column(Db::all('SELECT t.code FROM task_deps d JOIN tasks t ON t.id = d.dep_task_id
            WHERE d.task_id = ? AND t.done = 0 ORDER BY t.position', [$taskId]), 'code');
    }

    private static function participate(int $taskId, int $memberId): void
    {
        $now = Db::now();
        Db::run('INSERT INTO task_participants (task_id, member_id, first_at, last_at) VALUES (?, ?, ?, ?)
            ON CONFLICT (task_id, member_id) DO UPDATE SET last_at = excluded.last_at', [$taskId, $memberId, $now, $now]);
    }

    private static function startWork(int $projectId, int $taskId, int $memberId): void
    {
        Db::run('INSERT INTO task_workers (task_id, member_id, started_at) VALUES (?, ?, ?)', [$taskId, $memberId, Db::now()]);
        self::participate($taskId, $memberId);
    }

    /** Tâche en cours du membre (ligne tasks) ou null. */
    public static function current(int $memberId): ?array
    {
        return Db::one('SELECT t.* FROM task_workers w JOIN tasks t ON t.id = w.task_id WHERE w.member_id = ?', [$memberId]);
    }

    public static function reservation(int $memberId): ?array
    {
        return Db::one('SELECT t.* FROM reservations r JOIN tasks t ON t.id = r.task_id WHERE r.member_id = ?', [$memberId]);
    }

    public static function take(int $projectId, int $memberId, string $code): array
    {
        $t = self::find($projectId, $code);
        if ((self::states($projectId)[$code] ?? '') !== 'can') {
            throw new UserError("La tâche $code n'est pas faisable : seules les tâches bleues peuvent être prises.");
        }
        $res = Db::one('SELECT r.member_id, m.pseudo FROM reservations r JOIN members m ON m.id = r.member_id WHERE r.task_id = ?', [$t['id']]);
        if ($res && (int)$res['member_id'] !== $memberId) throw new UserError("La tâche $code est réservée par {$res['pseudo']}.");
        $cur = self::current($memberId);
        if ($cur && (int)$cur['id'] === (int)$t['id']) throw new UserError("Tu es déjà sur la tâche $code.");
        if ($cur) {
            Db::run('DELETE FROM task_workers WHERE member_id = ?', [$memberId]);
            Events::log($projectId, 'task.dropped', (int)$cur['id'], $memberId, ['code' => $cur['code'], 'reason' => 'switch']);
        }
        if ($res) Db::run('DELETE FROM reservations WHERE member_id = ?', [$memberId]);
        self::startWork($projectId, (int)$t['id'], $memberId);
        Events::log($projectId, 'task.taken', (int)$t['id'], $memberId, ['code' => $code, 'from_reservation' => (bool)$res]);
        return [];
    }

    public static function drop(int $projectId, int $memberId, string $code): array
    {
        $t = self::find($projectId, $code);
        if (!Db::run('DELETE FROM task_workers WHERE task_id = ? AND member_id = ?', [$t['id'], $memberId])) {
            throw new UserError("Tu n'es pas sur la tâche $code.");
        }
        Events::log($projectId, 'task.dropped', (int)$t['id'], $memberId, ['code' => $code]);
        return [];
    }

    public static function reserve(int $projectId, int $memberId, string $code): array
    {
        if (!Db::val('SELECT reservations_enabled FROM projects WHERE id = ?', [$projectId])) {
            throw new UserError('La réservation est désactivée pour ce projet.');
        }
        $t = self::find($projectId, $code);
        if ($t['done']) throw new UserError("La tâche $code est déjà finie.");
        $res = Db::one('SELECT r.member_id, m.pseudo FROM reservations r JOIN members m ON m.id = r.member_id WHERE r.task_id = ?', [$t['id']]);
        if ($res && (int)$res['member_id'] === $memberId) throw new UserError("Tu as déjà réservé la tâche $code.");
        if ($res) throw new UserError("La tâche $code est déjà réservée par {$res['pseudo']}.");
        $cur = self::current($memberId);
        if ($cur && (int)$cur['id'] === (int)$t['id']) throw new UserError("Tu es déjà en cours sur la tâche $code.");
        if ($old = self::reservation($memberId)) {
            Db::run('DELETE FROM reservations WHERE member_id = ?', [$memberId]);
            Events::log($projectId, 'task.unreserved', (int)$old['id'], $memberId, ['code' => $old['code'], 'reason' => 'replaced']);
        }
        Db::run('INSERT INTO reservations (member_id, task_id, reserved_at) VALUES (?, ?, ?)', [$memberId, $t['id'], Db::now()]);
        Events::log($projectId, 'task.reserved', (int)$t['id'], $memberId, ['code' => $code]);
        return [];
    }

    public static function unreserve(int $projectId, int $memberId): array
    {
        $old = self::reservation($memberId);
        if (!$old) throw new UserError("Tu n'as aucune réservation.");
        Db::run('DELETE FROM reservations WHERE member_id = ?', [$memberId]);
        Events::log($projectId, 'task.unreserved', (int)$old['id'], $memberId, ['code' => $old['code']]);
        return [];
    }

    /** Clôture : participants complétés, membres en cours libérés, réservations de la tâche annulées. */
    public static function finish(int $projectId, int $memberId, string $code): array
    {
        $t = self::find($projectId, $code);
        if ($t['done']) throw new UserError("La tâche $code est déjà finie.");
        $before = self::states($projectId);
        $workers = array_map('intval', array_column(Db::all('SELECT member_id FROM task_workers WHERE task_id = ?', [$t['id']]), 'member_id'));
        // done_at avant participate() : last_at >= done_at désigne ceux qui ont fini (« finie par … »).
        Db::run('UPDATE tasks SET done = 1, done_at = ? WHERE id = ?', [Db::now(), $t['id']]);
        foreach (array_unique([...$workers, $memberId]) as $m) self::participate((int)$t['id'], $m);
        Db::run('DELETE FROM task_workers WHERE task_id = ?', [$t['id']]);
        foreach (Db::all('SELECT member_id FROM reservations WHERE task_id = ?', [$t['id']]) as $r) {
            Db::run('DELETE FROM reservations WHERE task_id = ?', [$t['id']]);
            Events::log($projectId, 'reservation.cancelled', (int)$t['id'], (int)$r['member_id'], ['code' => $code, 'reason' => 'done']);
        }
        Events::log($projectId, 'task.done', (int)$t['id'], $memberId, ['code' => $code, 'workers' => $workers]);
        $after = self::states($projectId);
        $unblocked = array_values(array_filter(array_keys($after), fn($c) => $after[$c] === 'can' && ($before[$c] ?? '') === 'todo'));
        return ['freed' => $workers, 'unblocked' => array_map('strval', $unblocked)];
    }

    public static function unfinish(int $projectId, int $memberId, string $code): array
    {
        $t = self::find($projectId, $code);
        if (!$t['done']) throw new UserError("La tâche $code n'est pas finie.");
        Db::run('UPDATE tasks SET done = 0, done_at = NULL WHERE id = ?', [$t['id']]);
        Events::log($projectId, 'task.undone', (int)$t['id'], $memberId, ['code' => $code]);
        return [];
    }

    /**
     * Promotion automatique : une réservation passe « en cours » si sa tâche est bleue,
     * que le membre n'a rien en cours, et que la tâche vient de devenir bleue
     * (ou que le membre vient d'être libéré par une clôture).
     */
    public static function promoteReservations(int $projectId, array $before, array $freed): void
    {
        $after = self::states($projectId);
        $rows = Db::all('SELECT r.member_id, t.id, t.code FROM reservations r JOIN tasks t ON t.id = r.task_id
            JOIN members m ON m.id = r.member_id
            WHERE t.project_id = ? AND m.active = 1 AND r.member_id NOT IN (SELECT member_id FROM task_workers)
            ORDER BY r.reserved_at', [$projectId]);
        foreach ($rows as $r) {
            $code = $r['code'];
            if (($after[$code] ?? '') !== 'can') continue;
            if (($before[$code] ?? '') !== 'todo' && !in_array((int)$r['member_id'], $freed, true)) continue;
            Db::run('DELETE FROM reservations WHERE member_id = ?', [$r['member_id']]);
            self::startWork($projectId, (int)$r['id'], (int)$r['member_id']);
            Events::log($projectId, 'reservation.promoted', (int)$r['id'], (int)$r['member_id'], ['code' => $code]);
        }
    }

    /** Tâches bleues libres pour un membre, celles que la clôture vient de débloquer en tête. */
    public static function suggestions(int $projectId, int $memberId, array $priority = [], int $limit = 5): array
    {
        $states = self::states($projectId);
        $taken = array_column(Db::all('SELECT t.code FROM reservations r JOIN tasks t ON t.id = r.task_id
            WHERE t.project_id = ? AND r.member_id <> ?', [$projectId, $memberId]), 'code');
        $cur = self::current($memberId);
        $out = [];
        foreach (self::load($projectId) as $t) {
            if ($states[$t['code']] !== 'can' || in_array($t['code'], $taken, true)) continue;
            if ($cur && $cur['code'] === $t['code']) continue;
            $out[] = ['code' => $t['code'], 'title' => $t['title'], 'unblocked' => in_array($t['code'], $priority, true)];
        }
        usort($out, fn($a, $b) => $b['unblocked'] <=> $a['unblocked']);
        return array_slice($out, 0, $limit);
    }
}
