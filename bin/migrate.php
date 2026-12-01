<?php
declare(strict_types=1);

/**
 * CLI : php bin/migrate.php [--backup=/chemin/sauvegarde.sqlite]
 * Sauvegarde optionnelle (VACUUM INTO : copie cohérente même en mode WAL), puis migrations.
 */
if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__) . '/src/Http.php';

$opt = getopt('', ['backup:']);
if (!empty($opt['backup'])) {
    if (!is_file(Db::path())) { echo "Pas de base existante : aucune sauvegarde.\n"; }
    else {
        $pdo = new PDO('sqlite:' . Db::path(), null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->prepare('VACUUM INTO ?')->execute([$opt['backup']]);
        echo "Sauvegarde : {$opt['backup']}\n";
    }
}
Db::reset();
$v = (int)Db::val('SELECT MAX(version) FROM schema_version');   // Db::pdo() applique les migrations
echo "Base à jour : schéma version $v (" . Db::path() . ")\n";
