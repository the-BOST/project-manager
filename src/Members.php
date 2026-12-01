<?php
declare(strict_types=1);

/** Membres d'un projet (pseudo + couleur, sans mot de passe). */
final class Members
{
    public const PALETTE = ['#e53935', '#fb8c00', '#fdd835', '#7cb342', '#00897b', '#00acc1',
        '#1e88e5', '#3949ab', '#8e24aa', '#d81b60', '#6d4c41', '#cfd8dc'];

    public static function all(int $projectId): array
    {
        return array_map(fn($m) => ['id' => (int)$m['id'], 'pseudo' => $m['pseudo'], 'color' => $m['color'], 'active' => (bool)$m['active']],
            Db::all('SELECT * FROM members WHERE project_id = ? ORDER BY active DESC, pseudo_key', [$projectId]));
    }

    public static function get(int $projectId, int $id, bool $activeOnly = true): ?array
    {
        return Db::one('SELECT * FROM members WHERE project_id = ? AND id = ?' . ($activeOnly ? ' AND active = 1' : ''), [$projectId, $id]);
    }

    private static function clean(int $projectId, string $pseudo, string $color, ?int $exceptId): array
    {
        $pseudo = trim(preg_replace('/\s+/u', ' ', $pseudo));
        if ($pseudo === '' || mb_strlen($pseudo) > 30) throw new UserError('Pseudo obligatoire (30 caractères max).');
        if (!preg_match('/^#[0-9a-f]{6}$/', $color = strtolower(trim($color)))) throw new UserError('Couleur invalide (format #rrggbb).');
        $key = mb_strtolower($pseudo);
        if (Db::val('SELECT 1 FROM members WHERE project_id = ? AND pseudo_key = ? AND active = 1 AND id <> ?', [$projectId, $key, $exceptId ?? 0])) {
            throw new UserError("Le pseudo « $pseudo » est déjà pris dans ce projet.");
        }
        return [$pseudo, $key, $color];
    }

    /** Couleur de la palette pas encore utilisée (ou la suivante en boucle). */
    public static function nextColor(int $projectId): string
    {
        $used = array_column(Db::all('SELECT color FROM members WHERE project_id = ? AND active = 1', [$projectId]), 'color');
        foreach (self::PALETTE as $c) if (!in_array($c, $used, true)) return $c;
        return self::PALETTE[count($used) % count(self::PALETTE)];
    }

    public static function add(int $projectId, ?int $by, string $pseudo, ?string $color = null): int
    {
        [$pseudo, $key, $color] = self::clean($projectId, $pseudo, $color ?: self::nextColor($projectId), null);
        Db::run('INSERT INTO members (project_id, pseudo, pseudo_key, color, created_at) VALUES (?, ?, ?, ?, ?)',
            [$projectId, $pseudo, $key, $color, Db::now()]);
        $id = Db::lastId();
        Events::log($projectId, 'member.added', null, $by, ['pseudo' => $pseudo, 'target' => $id]);
        return $id;
    }

    public static function update(int $projectId, ?int $by, int $id, string $pseudo, string $color): array
    {
        $old = self::get($projectId, $id) ?? throw new UserError('Membre introuvable.');
        [$pseudo, $key, $color] = self::clean($projectId, $pseudo, $color, $id);
        Db::run('UPDATE members SET pseudo = ?, pseudo_key = ?, color = ? WHERE id = ?', [$pseudo, $key, $color, $id]);
        Events::log($projectId, 'member.updated', null, $by, ['pseudo' => $pseudo, 'old' => $old['pseudo'], 'target' => $id]);
        return [];
    }

    /** Retrait : tâche en cours libérée, réservation annulée ; l'historique et les notes restent. */
    public static function remove(int $projectId, ?int $by, int $id): array
    {
        $m = self::get($projectId, $id) ?? throw new UserError('Membre introuvable.');
        if ($cur = Tasks::current($id)) {
            Db::run('DELETE FROM task_workers WHERE member_id = ?', [$id]);
            Events::log($projectId, 'task.dropped', (int)$cur['id'], $id, ['code' => $cur['code'], 'reason' => 'member_removed']);
        }
        if ($res = Tasks::reservation($id)) {
            Db::run('DELETE FROM reservations WHERE member_id = ?', [$id]);
            Events::log($projectId, 'reservation.cancelled', (int)$res['id'], $id, ['code' => $res['code'], 'reason' => 'member_removed']);
        }
        Db::run('UPDATE members SET active = 0 WHERE id = ?', [$id]);
        Events::log($projectId, 'member.removed', null, $by, ['pseudo' => $m['pseudo'], 'target' => $id]);
        return [];
    }
}
