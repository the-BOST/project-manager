<?php
declare(strict_types=1);

/** Gabarits HTML (le rendu dynamique de la page projet est fait par assets/app.js). */
final class View
{
    public static function page(string $title, string $body, array $scripts, string $bodyAttrs = ''): void
    {
        $csrf = Http::csrfToken();
        $v = rawurlencode(trim((string)@file_get_contents(dirname(__DIR__) . '/VERSION')));
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html lang="fr"><head><meta charset="utf-8">',
            '<meta name="viewport" content="width=device-width, initial-scale=1">',
            '<meta name="csrf" content="', h($csrf), '">',
            '<title>', h($title), '</title>',
            '<link rel="stylesheet" href="assets/app.css?v=', $v, '"></head>',
            '<body ', $bodyAttrs, '>', $body, '<div id="toasts" aria-live="polite"></div>';
        foreach ($scripts as $s) echo '<script src="assets/', h($s), '?v=', $v, '"></script>';
        echo '</body></html>';
    }

    /** Pastille ronde : initiale du pseudo sur la couleur du membre. */
    public static function chip(array $m): string
    {
        return '<span class="chip" data-color="' . h($m['color']) . '" title="' . h($m['pseudo']) . '">'
            . h(mb_strtoupper(mb_substr($m['pseudo'], 0, 1))) . '</span>';
    }
}
