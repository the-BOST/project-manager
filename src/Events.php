<?php
declare(strict_types=1);

/** Historique du projet. */
final class Events
{
    public static function log(int $projectId, string $type, ?int $taskId, ?int $memberId, array $payload = []): void
    {
        Db::run('INSERT INTO events (project_id, task_id, member_id, type, payload_json, created_at) VALUES (?, ?, ?, ?, ?, ?)',
            [$projectId, $taskId, $memberId, $type, json_encode($payload, JSON_UNESCAPED_UNICODE), Db::now()]);
    }

    /** Filtres optionnels : member (id), task (code), type ; du plus récent au plus ancien. */
    public static function list(int $projectId, array $f = [], int $limit = 500): array
    {
        $where = ['e.project_id = ?'];
        $args = [$projectId];
        if (!empty($f['member'])) { $where[] = 'e.member_id = ?'; $args[] = (int)$f['member']; }
        if (!empty($f['type'])) { $where[] = 'e.type = ?'; $args[] = (string)$f['type']; }
        if (!empty($f['task'])) {
            // Code dans le payload : l'historique d'une tâche supprimée reste filtrable.
            $where[] = "json_extract(e.payload_json, '$.code') = ?";
            $args[] = (string)$f['task'];
        }
        $args[] = $limit;
        $rows = Db::all('SELECT e.id, e.type, e.member_id, e.payload_json, e.created_at FROM events e
            WHERE ' . implode(' AND ', $where) . ' ORDER BY e.id DESC LIMIT ?', $args);
        return array_map(fn($r) => [
            'id' => (int)$r['id'], 'type' => $r['type'], 'member_id' => $r['member_id'] === null ? null : (int)$r['member_id'],
            'payload' => json_decode($r['payload_json'], true) ?: [], 'at' => $r['created_at'],
        ], $rows);
    }

    /** Export CSV (séparateur « ; » pour Excel/LibreOffice en français). */
    public static function csv(int $projectId, array $f): string
    {
        $pseudo = array_column(Db::all('SELECT id, pseudo FROM members WHERE project_id = ?', [$projectId]), 'pseudo', 'id');
        $h = fopen('php://temp', 'w+');
        fwrite($h, "\xEF\xBB\xBF");
        fputcsv($h, ['date', 'membre', 'type', 'tâche', 'détails'], ';', '"', '');
        foreach (array_reverse(self::list($projectId, $f, 100000)) as $e) {
            $p = $e['payload'];
            $row = [$e['at'], $pseudo[$e['member_id']] ?? '', $e['type'], $p['code'] ?? '', json_encode($p, JSON_UNESCAPED_UNICODE)];
            // Neutralise les formules (=, +, -, @) qu'un tableur exécuterait.
            fputcsv($h, array_map(fn($v) => preg_match('/^[=+\-@\t\r]/', (string)$v) ? "'" . $v : $v, $row), ';', '"', '');
        }
        rewind($h);
        return stream_get_contents($h);
    }
}
