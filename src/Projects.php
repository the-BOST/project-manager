<?php
declare(strict_types=1);

/** Projets : création, réglages, état complet envoyé au navigateur. */
final class Projects
{
    public static function bySlug(string $slug): ?array
    {
        return Db::one('SELECT * FROM projects WHERE slug = ?', [$slug]);
    }

    public static function slugify(string $name): string
    {
        $s = strtr(mb_strtolower($name), ['à' => 'a', 'â' => 'a', 'ä' => 'a', 'ç' => 'c', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'ö' => 'o', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ÿ' => 'y', 'œ' => 'oe', 'æ' => 'ae']);
        $base = trim(preg_replace('/[^a-z0-9]+/', '-', $s), '-') ?: 'projet';
        $base = substr($base, 0, 40);
        $slug = $base;
        for ($i = 2; Db::val('SELECT 1 FROM projects WHERE slug = ?', [$slug]); $i++) $slug = "$base-$i";
        return $slug;
    }

    private static function name(string $n): string
    {
        $n = trim($n);
        if ($n === '' || mb_strlen($n) > 120) throw new UserError('Nom du projet obligatoire (120 caractères max).');
        return $n;
    }

    /** Crée le projet, ses membres et (optionnel) importe un template. Renvoie le slug. */
    public static function create(string $name, string $description, array $pseudos, ?string $template): string
    {
        $data = $template !== null && trim($template) !== '' ? Import::parse($template) : null;
        $name = trim($name) === '' && $data ? $data['project']['name'] : $name;
        $name = self::name($name);
        $description = trim($description) === '' && $data ? $data['project']['description'] : trim($description);
        if (mb_strlen($description) > 5000) throw new UserError('Description trop longue (5000 caractères max).');
        $pdo = Db::pdo();
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $now = Db::now();
            Db::run('INSERT INTO projects (slug, name, description, created_at, updated_at) VALUES (?, ?, ?, ?, ?)',
                [$slug = self::slugify($name), $name, $description, $now, $now]);
            $id = Db::lastId();
            Events::log($id, 'project.created', null, null, ['name' => $name]);
            foreach ($pseudos as $p) if (trim((string)$p) !== '') Members::add($id, null, (string)$p);
            if ($data) Import::apply($id, $data, null);
            $pdo->exec('COMMIT');
        } catch (Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        }
        return $slug;
    }

    public static function update(int $id, ?int $by, string $name, string $description): array
    {
        $name = self::name($name);
        if (mb_strlen($description = trim($description)) > 5000) throw new UserError('Description trop longue (5000 caractères max).');
        Db::run('UPDATE projects SET name = ?, description = ? WHERE id = ?', [$name, $description, $id]);
        Events::log($id, 'project.updated', null, $by, ['name' => $name]);
        return [];
    }

    /** Désactiver la réservation supprime toutes les réservations existantes. */
    public static function setReservations(int $id, ?int $by, bool $on): array
    {
        Db::run('UPDATE projects SET reservations_enabled = ? WHERE id = ?', [(int)$on, $id]);
        $n = 0;
        if (!$on) $n = Db::run('DELETE FROM reservations WHERE task_id IN (SELECT id FROM tasks WHERE project_id = ?)', [$id]);
        Events::log($id, $on ? 'reservations.enabled' : 'reservations.disabled', null, $by, $on ? [] : ['cancelled' => $n]);
        return [];
    }

    public static function delete(int $id, string $confirm): void
    {
        $name = Db::val('SELECT name FROM projects WHERE id = ?', [$id]);
        if (trim($confirm) !== $name) throw new UserError('Le nom saisi ne correspond pas : projet non supprimé.');
        Db::run('DELETE FROM projects WHERE id = ?', [$id]);
    }

    /** Liste de l'accueil avec les compteurs. */
    public static function summaries(): array
    {
        $out = [];
        foreach (Db::all('SELECT * FROM projects ORDER BY updated_at DESC') as $p) {
            $st = array_count_values(Tasks::states((int)$p['id'])) + ['done' => 0, 'can' => 0, 'todo' => 0];
            $out[] = $p + ['counts' => $st, 'total' => array_sum($st),
                'members' => array_values(array_filter(Members::all((int)$p['id']), fn($m) => $m['active']))];
        }
        return $out;
    }

    /** État complet du projet pour le rendu côté navigateur. */
    public static function state(array $p, ?int $me): array
    {
        $pid = (int)$p['id'];
        $tasks = Tasks::load($pid);
        $deps = [];
        foreach ($tasks as $t) $deps[$t['code']] = $t['deps'];
        $lvl = Graph::levels($deps);
        $byTask = fn(string $sql) => array_reduce(Db::all($sql, [$pid]), function ($acc, $r) {
            $acc[$r['task_id']][] = $r;
            return $acc;
        }, []);
        $workers = $byTask('SELECT w.task_id, w.member_id, w.started_at FROM task_workers w JOIN tasks t ON t.id = w.task_id WHERE t.project_id = ? ORDER BY w.started_at');
        $res = $byTask('SELECT r.task_id, r.member_id, r.reserved_at FROM reservations r JOIN tasks t ON t.id = r.task_id WHERE t.project_id = ?');
        $parts = $byTask('SELECT x.task_id, x.member_id, x.first_at, x.last_at FROM task_participants x JOIN tasks t ON t.id = x.task_id WHERE t.project_id = ? ORDER BY x.first_at');
        $notes = $byTask('SELECT n.id, n.task_id, n.member_id, n.body, n.created_at, n.updated_at FROM notes n JOIN tasks t ON t.id = n.task_id WHERE t.project_id = ? ORDER BY n.id');
        // PHP ≥ 8.1 : pdo_sqlite renvoie déjà des entiers natifs.
        $strip = fn(array $rows) => array_map(fn($r) => array_diff_key($r, ['task_id' => 1]), $rows);
        foreach ($tasks as &$t) {
            $id = $t['id'];
            $t['lvl'] = $lvl[$t['code']];
            $t['workers'] = $strip($workers[$id] ?? []);
            $t['reservation'] = $strip($res[$id] ?? [])[0] ?? null;
            $t['participants'] = $strip($parts[$id] ?? []);
            $t['notes'] = $strip($notes[$id] ?? []);
            unset($t['id']);
        }
        return [
            'project' => ['slug' => $p['slug'], 'name' => $p['name'], 'description' => $p['description'],
                'reservations_enabled' => (bool)$p['reservations_enabled'], 'rev' => (int)$p['rev']],
            'me' => $me,
            'members' => Members::all($pid),
            'palette' => Members::PALETTE,
            'phases' => array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name']],
                Db::all('SELECT id, name FROM phases WHERE project_id = ? ORDER BY position, id', [$pid])),
            'tasks' => $tasks,
        ];
    }
}
