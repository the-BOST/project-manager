# project-manager

Application web PHP autohébergée pour suivre un projet d'équipe sous forme de tâches reliées par des prérequis : vue arbre, vue tableau, prise et réservation de tâches, notes, historique. Les tâches s'importent depuis un `template.json` (générable par une IA avec `docs/preprompt.txt`). Sans framework, sans Composer, sans CDN.

> Pas de mot de passe applicatif : à utiliser sur un réseau privé, derrière un VPN, ou avec `--basic-auth`.

![Vue arbre : les tâches rangées par niveau de prérequis](docs/screenshots/arbre.png)

## Comment ça marche

1. **Générer le plan.** Donner à une IA le contenu de [`docs/preprompt.txt`](docs/preprompt.txt) suivi de la description du projet (ce qui est déjà fait, l'équipe, l'objectif). Elle répond avec un `template.json` : phases, tâches, prérequis et fiche pratique de chaque tâche (format : [`docs/template.schema.json`](docs/template.schema.json), exemples dans [`examples/`](examples/)).
2. **Créer le projet.** Accueil → **Nouveau projet** : nom, membres (un pseudo par ligne, couleur attribuée automatiquement) et import du `template.json`. L'import refuse les prérequis inexistants, les auto-dépendances et les cycles.
3. **Choisir son identité.** Chacun clique sur « Qui es-tu ? » et choisit son pseudo (mémorisé un an dans un cookie, par projet).
4. **Avancer.** On prend une tâche bleue, on la marque finie : les tâches qu'elle bloquait deviennent bleues à leur tour et l'app propose la suite. La page se met à jour toute seule toutes les 5 secondes, pour tous les membres.

### État d'une tâche

L'état est calculé à partir des prérequis, jamais saisi à la main :

| Couleur | Signification |
|---|---|
| 🟩 vert | Finie |
| 🟦 bleu | Faisable : tous ses prérequis sont finis, on peut la prendre |
| ⬛ noir | Bloquée : au moins un prérequis n'est pas fini |
| 🟧 bordure orange | Incohérente : finie (ou en cours) alors qu'un prérequis ne l'est plus |

Pastille pleine = membre en cours sur la tâche, pastille en pointillés = réservation.

### Règles de prise et de réservation

- Seules les tâches **bleues** peuvent être prises. Un membre n'a **qu'une tâche en cours** à la fois : en prendre une autre lâche la précédente. Plusieurs membres peuvent travailler sur la même tâche.
- Un membre peut **réserver une tâche** (une seule), même bloquée, pour annoncer qu'il la fera ensuite. Personne d'autre ne peut alors la prendre ni la réserver.
- **Promotion automatique** : quand la tâche réservée devient bleue et que le membre est libre, la réservation passe toute seule « en cours ».
- Marquer une tâche finie libère tous les membres qui étaient dessus, les inscrit comme participants et propose en priorité les tâches qu'elle vient de débloquer.
- La réservation peut être désactivée par projet (Réglages).

## Fonctionnalités

### Accueil : liste des projets

Avancement de chaque projet (finies / faisables / bloquées) et membres.

![Accueil](docs/screenshots/accueil.png)

### Vue arbre

Les tâches sont rangées en colonnes par **niveau** (niveau 0 = sans prérequis, niveau N = dépend d'au moins une tâche du niveau N−1), reliées par leurs prérequis. Cocher la case d'une tâche la marque finie, la décocher la rouvre (même chose dans la vue tableau).

### Fiche d'une tâche

Clic sur une tâche : phase, état, prérequis et tâches débloquées (liens cliquables), qui est dessus et depuis quand, boutons Prendre / Réserver / Lâcher / Marquer comme finie / Modifier. La fiche pratique affiche les commandes (`$ …`) dans des blocs avec bouton **Copier**. En dessous : participants, **notes** partagées (ajout, modification, suppression) et historique de la tâche.

![Fiche d'une tâche](docs/screenshots/fiche.png)

### Vue tableau

Toutes les tâches avec prérequis, tâches débloquées, membres en cours, réservation et résumé. Filtres par état, phase et membre ; bouton **Nouvelle tâche** pour en créer à la main.

![Vue tableau](docs/screenshots/tableau.png)

### Mes tâches

Ma tâche en cours, ma réservation (avec les prérequis qu'elle attend encore) et les tâches faisables libres que je peux prendre.

![Mes tâches](docs/screenshots/mes-taches.png)

### Historique

Journal de toutes les actions (prise, abandon, fin, réservation, notes, modifications, imports, membres), filtrable par membre, tâche et type, exportable en **CSV**.

![Historique](docs/screenshots/historique.png)

### Réglages

- Nom et description du projet.
- Membres : ajout, renommage, couleur, retrait (le retrait libère sa tâche et sa réservation ; son historique et ses notes restent).
- Activer / désactiver les réservations.
- Phases : ajout, renommage, ordre, suppression (si vide).
- **Export** du projet en `template.json` et **réimport** avec aperçu des différences (tâches ajoutées / modifiées / supprimées) avant application. Les états, notes et l'historique des tâches conservées sont gardés.
- Suppression du projet (confirmation en retapant son nom).

![Réglages](docs/screenshots/reglages.png)

### Sous le capot

- PHP 8.2+ et SQLite, sans framework ni dépendance : tout fonctionne hors ligne.
- Jeton CSRF sur toutes les écritures, requêtes préparées, texte importé toujours échappé, CSP stricte.
- Base hors du dossier servi, migrations SQL automatiques, sauvegarde avant chaque mise à jour par `install.sh`.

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
