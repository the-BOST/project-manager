<?php
declare(strict_types=1);

/** Validation, aperçu et application d'un template.json (contenu non fiable). */
final class Import
{
    public const MAX_BYTES = 2 * 1024 * 1024;
    public const CODE_RE = '/^[A-Za-z0-9_-]{1,12}$/';

    /** Valide le texte JSON et renvoie la structure normalisée. Lève UserError sinon. */
    public static function parse(string $json): array
    {
        if (strlen($json) > self::MAX_BYTES) throw new UserError('Fichier trop gros (2 Mo maximum).');
        try {
            $d = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new UserError('JSON invalide : ' . $e->getMessage());
        }
        if (!is_array($d) || array_is_list($d)) throw new UserError('Le JSON doit être un objet { … }.');
        if (($d['schema_version'] ?? 1) !== 1) throw new UserError('schema_version non supportée (attendu : 1).');

        $p = $d['project'] ?? [];
        if (!is_array($p)) throw new UserError('« project » doit être un objet.');
        $project = [
            'name' => self::str($p['name'] ?? '', 'project.name', 120),
            'description' => self::str($p['description'] ?? '', 'project.description', 5000),
        ];

        $tasks = $d['tasks'] ?? null;
        if (!is_array($tasks) || !array_is_list($tasks)) throw new UserError('« tasks » doit être une liste.');
        if (count($tasks) > 2000) throw new UserError('Trop de tâches (2000 maximum).');

        $phases = null;
        if (isset($d['phases'])) {
            if (!is_array($d['phases']) || !array_is_list($d['phases'])) throw new UserError('« phases » doit être une liste de noms.');
            $phases = [];
            foreach ($d['phases'] as $i => $ph) {
                $ph = self::str($ph, "phases[$i]", 120, true);
                if (in_array($ph, $phases, true)) throw new UserError("Phase en double : « $ph ».");
                $phases[] = $ph;
            }
        }

        $out = [];
        $seen = [];
        foreach ($tasks as $i => $t) {
            if (!is_array($t)) throw new UserError("tasks[$i] doit être un objet.");
            $id = $t['id'] ?? null;
            if (!is_string($id) || !preg_match(self::CODE_RE, $id)) {
                throw new UserError("tasks[$i] : id invalide (lettres, chiffres, _ ou -, 12 caractères max).");
            }
            $lk = strtolower($id);
            if (isset($seen[$lk])) throw new UserError("Tâche $id : id en double.");
            $seen[$lk] = true;
            $phase = self::str($t['phase'] ?? '', "Tâche $id : phase", 120, true);
            if ($phases !== null && !in_array($phase, $phases, true)) {
                throw new UserError("Tâche $id : la phase « $phase » n'est pas dans « phases ».");
            }
            $deps = $t['deps'] ?? [];
            if (!is_array($deps) || !array_is_list($deps)) throw new UserError("Tâche $id : « deps » doit être une liste.");
            foreach ($deps as $dep) if (!is_string($dep)) throw new UserError("Tâche $id : chaque prérequis doit être un ID (texte).");
            $desc = $t['desc'] ?? [];
            if (is_string($desc)) $desc = [$desc];
            if (!is_array($desc) || !array_is_list($desc) || count($desc) > 300) throw new UserError("Tâche $id : « desc » doit être une liste de lignes (300 max).");
            foreach ($desc as $k => $line) $desc[$k] = self::str($line, "Tâche $id : desc[$k]", 5000);
            if (isset($t['done']) && !is_bool($t['done'])) throw new UserError("Tâche $id : « done » doit valoir true ou false.");
            $out[] = [
                'id' => $id,
                'phase' => $phase,
                'title' => self::str($t['title'] ?? '', "Tâche $id : title", 200, true),
                'detail' => self::str($t['detail'] ?? '', "Tâche $id : detail", 1000),
                'deps' => array_values(array_unique($deps)),
                'done' => (bool)($t['done'] ?? false),
                'desc' => $desc,
            ];
        }
        self::checkGraph($out);
        if ($phases === null) $phases = array_values(array_unique(array_column($out, 'phase')));
        return ['project' => $project, 'phases' => $phases, 'tasks' => $out];
    }

    /** Prérequis existants, pas d'auto-dépendance, pas de cycle. $tasks : [{id, deps}]. */
    public static function checkGraph(array $tasks): void
    {
        $deps = [];
        foreach ($tasks as $t) $deps[$t['id']] = $t['deps'];
        foreach ($tasks as $t) {
            foreach ($t['deps'] as $d) {
                if ($d === $t['id']) throw new UserError("Tâche {$t['id']} : elle ne peut pas dépendre d'elle-même.");
                if (!array_key_exists($d, $deps)) throw new UserError("Tâche {$t['id']} : le prérequis « $d » n'existe pas.");
            }
        }
        if ($c = Graph::findCycle($deps)) {
            throw new UserError('Cycle de prérequis : ' . implode(' → ', $c) . '.');
        }
    }

    private static function str(mixed $v, string $what, int $max, bool $required = false): string
    {
        if (!is_string($v)) throw new UserError("$what : texte attendu.");
        $v = trim($v);
        if ($required && $v === '') throw new UserError("$what : champ obligatoire.");
        if (mb_strlen($v) > $max) throw new UserError("$what : trop long ($max caractères max).");
        return $v;
    }

    /** Aperçu d'une fusion par ID : tâches ajoutées, modifiées (avec les champs) et supprimées. */
    public static function diff(int $projectId, array $data): array
    {
        $cur = [];
        foreach (Tasks::load($projectId) as $t) $cur[$t['code']] = $t;
        $added = $modified = [];
        $new = [];
        foreach ($data['tasks'] as $t) {
            $new[$t['id']] = true;
            $c = $cur[$t['id']] ?? null;
            if (!$c) { $added[] = $t['id']; continue; }
            $fields = [];
            foreach (['title', 'detail', 'phase', 'deps', 'desc'] as $f) {
                if ($c[$f] !== $t[$f]) $fields[] = $f;
            }
            if ($fields) $modified[] = ['code' => $t['id'], 'fields' => $fields];
        }
        $removed = array_values(array_filter(array_keys($cur), fn($k) => !isset($new[$k])));
        return ['added' => $added, 'modified' => $modified, 'removed' => array_map('strval', $removed)];
    }

    /**
     * Applique la fusion (à appeler dans Db::write). Les tâches conservées gardent état,
     * notes, participants et historique ; le « done » du JSON ne sert qu'aux nouvelles tâches.
     */
    public static function apply(int $projectId, array $data, ?int $memberId): array
    {
        $diff = self::diff($projectId, $data);
        // Phases : positions selon le JSON, les phases absentes du JSON passent à la fin.
        $phaseIds = [];
        foreach ($data['phases'] as $i => $name) {
            $id = Db::val('SELECT id FROM phases WHERE project_id = ? AND name = ?', [$projectId, $name]);
            if ($id) Db::run('UPDATE phases SET position = ? WHERE id = ?', [$i, $id]);
            else { Db::run('INSERT INTO phases (project_id, name, position) VALUES (?, ?, ?)', [$projectId, $name, $i]); $id = Db::lastId(); }
            $phaseIds[$name] = (int)$id;
        }
        Db::run('UPDATE phases SET position = position + 100000 WHERE project_id = ? AND name NOT IN (' . self::marks($data['phases']) . ')',
            [$projectId, ...$data['phases']]);

        foreach ($diff['removed'] as $code) {
            Db::run('DELETE FROM tasks WHERE project_id = ? AND code = ?', [$projectId, $code]);
        }
        $ids = [];
        foreach ($data['tasks'] as $pos => $t) {
            $args = [$phaseIds[$t['phase']], $t['title'], $t['detail'], json_encode($t['desc'], JSON_UNESCAPED_UNICODE), $pos];
            $id = Db::val('SELECT id FROM tasks WHERE project_id = ? AND code = ?', [$projectId, $t['id']]);
            if ($id) {
                Db::run('UPDATE tasks SET phase_id = ?, title = ?, detail = ?, desc_json = ?, position = ? WHERE id = ?', [...$args, $id]);
            } else {
                Db::run('INSERT INTO tasks (phase_id, title, detail, desc_json, position, project_id, code, done, done_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [...$args, $projectId, $t['id'], (int)$t['done'], $t['done'] ? Db::now() : null]);
                $id = Db::lastId();
            }
            $ids[$t['id']] = (int)$id;
        }
        foreach ($data['tasks'] as $t) {
            Db::run('DELETE FROM task_deps WHERE task_id = ?', [$ids[$t['id']]]);
            foreach ($t['deps'] as $d) Db::run('INSERT INTO task_deps (task_id, dep_task_id) VALUES (?, ?)', [$ids[$t['id']], $ids[$d]]);
        }
        // Phases devenues vides et absentes du JSON : supprimées.
        Db::run('DELETE FROM phases WHERE project_id = ? AND id NOT IN (SELECT phase_id FROM tasks WHERE project_id = ?) AND name NOT IN (' . self::marks($data['phases']) . ')',
            [$projectId, $projectId, ...$data['phases']]);
        Events::log($projectId, 'import.applied', null, $memberId, [
            'added' => count($diff['added']), 'modified' => count($diff['modified']), 'removed' => count($diff['removed']),
        ]);
        return ['diff' => $diff];
    }

    private static function marks(array $a): string
    {
        return $a ? implode(',', array_fill(0, count($a), '?')) : "''";
    }

    /** Export au format template.json, avec l'état « done » actuel. */
    public static function export(int $projectId): array
    {
        $p = Db::one('SELECT name, description FROM projects WHERE id = ?', [$projectId]);
        $tasks = array_map(fn($t) => [
            'id' => $t['code'], 'phase' => $t['phase'], 'title' => $t['title'], 'detail' => $t['detail'],
            'deps' => $t['deps'], 'done' => $t['done'], 'desc' => $t['desc'],
        ], Tasks::load($projectId));
        return [
            'schema_version' => 1,
            'project' => $p,
            'phases' => array_column(Db::all('SELECT name FROM phases WHERE project_id = ? ORDER BY position, id', [$projectId]), 'name'),
            'tasks' => $tasks,
        ];
    }
}
