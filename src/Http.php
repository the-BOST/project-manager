<?php
declare(strict_types=1);

/** Amorçage commun à index.php et api.php : en-têtes, CSRF, identité, échappement. */

foreach (['Db', 'Graph', 'Events', 'Tasks', 'Members', 'Editor', 'Import', 'Projects'] as $c) require_once __DIR__ . "/$c.php";

final class Http
{
    public static function headers(): void
    {
        header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: same-origin');
        header('X-Frame-Options: DENY');
    }

    private static function cookie(string $name, string $value, int $ttl): void
    {
        setcookie($name, $value, [
            'expires' => $ttl ? time() + $ttl : 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
            'secure' => ($_SERVER['HTTPS'] ?? '') === 'on',
        ]);
    }

    /** Jeton CSRF « double soumission » : cookie HttpOnly + même valeur dans la page (balise meta). */
    public static function csrfToken(): string
    {
        $t = $_COOKIE['gp_csrf'] ?? '';
        if (!preg_match('/^[0-9a-f]{64}$/', $t)) {
            $t = bin2hex(random_bytes(32));
            self::cookie('gp_csrf', $t, 0);
            $_COOKIE['gp_csrf'] = $t;
        }
        return $t;
    }

    public static function checkCsrf(): void
    {
        $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        $t = $_COOKIE['gp_csrf'] ?? '';
        if ($t === '' || !hash_equals($t, $sent)) throw new UserError('Jeton de sécurité invalide : recharge la page.');
    }

    /** Identité choisie dans ce projet (membre actif) ou null. */
    public static function me(int $projectId): ?int
    {
        $id = (int)($_COOKIE["gp_who_$projectId"] ?? 0);
        return $id && Members::get($projectId, $id) ? $id : null;
    }

    public static function setMe(int $projectId, ?int $memberId): void
    {
        self::cookie("gp_who_$projectId", (string)($memberId ?? ''), $memberId ? 365 * 86400 : -3600);
    }

    public static function json(mixed $data, int $code = 200): never
    {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}

/** Échappement HTML (toujours, y compris pour le contenu importé). */
function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
