# project-manager

Application web PHP autohébergée pour suivre un projet d'équipe sous forme de tâches reliées par des prérequis : vue arbre, vue tableau, prise et réservation de tâches, notes, historique. Les tâches s'importent depuis un `template.json` (générable par une IA avec `docs/preprompt.txt`). Sans framework, sans Composer, sans CDN.

> Pas de mot de passe applicatif : à utiliser sur un réseau privé, derrière un VPN, ou avec `--basic-auth`.

## Installation

Prérequis : Debian 12 ou 13 (conteneur LXC Proxmox ou VM), accès root. Le script installe Apache 2, PHP 8.2+ (`php-sqlite3`, `php-mbstring`) et configure le vhost.

```bash
git clone https://github.com/the-BOST/project-manager.git
cd project-manager
sudo bash install.sh                 # ou : sudo bash install.sh --basic-auth
```

En local (développement, PHP 8.2+ avec `pdo_sqlite`) :

```bash
php -S 127.0.0.1:8080 -t public
```

Documentation complète (Proxmox, mise à jour, sauvegarde) : [`docs/README.md`](docs/README.md).

## Commandes

| Commande | Description |
|---|---|
| `bash install.sh` | Installe ou met à jour l'app dans `/opt/gestion-projet` (sauvegarde la base avant) |
| `bash install.sh --dir <chemin>` | Choisit le dossier d'installation |
| `bash install.sh --basic-auth` | Protège tout le site par authentification HTTP Basic |
| `php bin/migrate.php` | Applique les migrations SQL |
| `php bin/migrate.php --backup=<fichier>` | Sauvegarde à chaud de la base puis migre |
| `php tests/run.php` | Lance les tests |
| `./make-release.sh` | Vérifie la syntaxe, lance les tests et construit `dist/gestion-projet-vX.Y.Z.zip` |
| `GP_DB=<fichier>` | Variable d'environnement : chemin de la base SQLite (défaut `data/app.sqlite`) |

## Compatibilité

| OS / Appareil | Version | Supporté |
|---|---|---|
| Debian (LXC Proxmox, VM, serveur) | 12, 13 | ✅ |
| Autres Linux (Ubuntu…) | — | ⚠️ app OK, `install.sh` refuse : installation manuelle |
| macOS / Windows | — | ⚠️ serveur de dev PHP uniquement |
| Navigateurs récents (Firefox, Chrome, Edge, Safari) | — | ✅ |

## Licence

MIT — voir [LICENSE](LICENSE).
