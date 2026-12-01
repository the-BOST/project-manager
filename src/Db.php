<?php
declare(strict_types=1);

/** Erreur métier : son message (en français) est montré tel quel à l'utilisateur. */
final class UserError extends RuntimeException {}

/** Connexion SQLite + migrations + transactions d'écriture. */
final class Db
{
    private static ?PDO $pdo = null;

    public static function path(): string
    {
        return getenv('GP_DB') ?: dirname(__DIR__) . '/data/app.sqlite';
    }

    public static function pdo(): PDO
    {
        if (self::$pdo) return self::$pdo;
        $pdo = new PDO('sqlite:' . self::path(), null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA journal_mode=WAL; PRAGMA foreign_keys=ON; PRAGMA busy_timeout=5000');
        self::migrate($pdo);
        return self::$pdo = $pdo;
    }

    /** Pour les tests : repartir d'une connexion neuve. */
    public static function reset(): void { self::$pdo = null; }

    /** Applique les fichiers migrations/NNN_*.sql plus récents que schema_version. */
    public static function migrate(PDO $pdo): int
    {
        $pdo->exec('CREATE TABLE IF NOT EXISTS schema_version (version INTEGER NOT NULL)');
        $cur = (int)$pdo->query('SELECT MAX(version) FROM schema_version')->fetchColumn();
        $n = 0;
        foreach (glob(dirname(__DIR__) . '/migrations/*.sql') as $f) {
            $v = (int)basename($f);
            if ($v <= $cur) continue;
            $pdo->beginTransaction();
            $pdo->exec(file_get_contents($f));
            $pdo->prepare('INSERT INTO schema_version (version) VALUES (?)')->execute([$v]);
            $pdo->commit();
            $n++;
        }
        return $n;
    }

    public static function all(string $sql, array $args = []): array
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($args);
        return $st->fetchAll();
    }

    public static function one(string $sql, array $args = []): ?array
    {
        return self::all($sql, $args)[0] ?? null;
    }

    public static function val(string $sql, array $args = []): mixed
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($args);
        return $st->fetchColumn();
    }

    public static function run(string $sql, array $args = []): int
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($args);
        return $st->rowCount();
    }

    public static function lastId(): int { return (int)self::pdo()->lastInsertId(); }

    public static function now(): string { return date('c'); }

    /**
     * Une action d'écriture = une transaction. Après l'action : promotion automatique
     * des réservations dont la tâche vient de devenir faisable, puis rev++ du projet.
     */
    public static function write(int $projectId, callable $fn): mixed
    {
        $pdo = self::pdo();
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $before = Tasks::states($projectId);
            $res = $fn();
            Tasks::promoteReservations($projectId, $before, $res['freed'] ?? []);
            self::run('UPDATE projects SET rev = rev + 1, updated_at = ? WHERE id = ?', [self::now(), $projectId]);
            $pdo->exec('COMMIT');
            return $res;
        } catch (Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        }
    }
}
