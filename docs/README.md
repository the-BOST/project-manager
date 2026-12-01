# Gestion de projet : graphe de tâches avec prérequis

Application web PHP autohébergée pour suivre des projets d'équipe sous forme de tâches reliées par des prérequis : vue arbre, vue tableau, prise et réservation de tâches, notes, historique. PHP 8.2+, SQLite, Apache. Sans framework, sans Composer, sans CDN : tout fonctionne hors ligne.

> ⚠️ **Pas de mot de passe applicatif.** N'importe qui atteignant le site peut choisir une identité et agir. À utiliser **uniquement** sur un réseau privé, derrière Tailscale, ou avec `--basic-auth` (authentification HTTP sur tout le site).

## Workflow

1. Donner à une IA le contenu de `docs/preprompt.txt`, suivi de la description du projet (ce qui est déjà fait, l'équipe, l'objectif).
2. L'IA répond avec un `template.json` (format : `docs/template.schema.json`, exemples dans `examples/`).
3. Sur le site : **Nouveau projet** → nom, membres (un pseudo par ligne), import du `template.json`.
4. Chacun choisit « Qui es-tu ? » (mémorisé un an dans un cookie, par projet), puis prend, réserve et termine des tâches.

Couleurs : **vert** = finie, **bleu** = faisable, **noir** = bloquée, **bordure orange** = finie alors qu'un prérequis ne l'est pas (ou en cours alors que la tâche est redevenue bloquée). Pastille pleine = membre en cours, pastille en pointillés = réservation.

## Installation sur Proxmox (conteneur LXC Debian 12 ou 13)

Sur l'hôte Proxmox :

```bash
# Gabarit Debian (une seule fois)
pveam update && pveam available | grep debian-1[23]
pveam download local debian-12-standard_12.7-1_amd64.tar.zst

# Conteneur non privilégié : 1 cœur, 512 Mo et 4 Go de disque suffisent
pct create 120 local:vztmpl/debian-12-standard_12.7-1_amd64.tar.zst \
  --hostname gestion-projet --unprivileged 1 --cores 1 --memory 512 --rootfs local-lvm:4 \
  --net0 name=eth0,bridge=vmbr0,ip=dhcp
pct start 120

# Envoyer le zip dans le conteneur
pct push 120 gestion-projet-v1.0.1.zip /root/gestion-projet-v1.0.1.zip
pct enter 120
```

(Ou `scp gestion-projet-v1.0.1.zip root@<IP du conteneur>:` si SSH est activé.)

Dans le conteneur :

```bash
apt-get update && apt-get install -y unzip
unzip gestion-projet-v1.0.1.zip
cd gestion-projet
bash install.sh                 # ou : bash install.sh --basic-auth
```

Le script installe Apache, PHP et SQLite, copie l'application dans `/opt/gestion-projet` (`--dir` pour un autre chemin), crée le vhost, initialise la base et affiche l'URL (`http://<IP du conteneur>/`).

Options :

| Option | Effet |
|---|---|
| `--dir /chemin` | Dossier d'installation (défaut `/opt/gestion-projet`) |
| `--basic-auth` | Demande un identifiant et un mot de passe et protège tout le site (`/etc/apache2/gestion-projet.htpasswd`). Relancer avec cette option ajoute ou modifie un compte. |

## Mise à jour

Envoyer le nouveau zip, le dézipper, puis relancer `bash install.sh` (avec le même `--dir` si besoin). Le script :

1. sauvegarde la base dans `data/backups/app-AAAAMMJJ-HHMM.sqlite` ;
2. remplace le code **sans toucher `data/`** ;
3. applique les migrations (`migrations/NNN_*.sql`, table `schema_version`).

La protection `--basic-auth` est conservée si elle était en place.

## Sauvegarde et restauration

Toutes les données sont dans `/opt/gestion-projet/data/app.sqlite`.

```bash
# Sauvegarde à chaud (cohérente même en mode WAL)
cd /opt/gestion-projet
runuser -u www-data -- php bin/migrate.php --backup=data/backups/manuel-$(date +%F).sqlite

# Restauration
systemctl stop apache2
cp data/backups/app-20261130-1200.sqlite data/app.sqlite
rm -f data/app.sqlite-wal data/app.sqlite-shm
chown www-data:www-data data/app.sqlite && chmod 640 data/app.sqlite
systemctl start apache2
```

Pensez aussi aux sauvegardes Proxmox (`vzdump`) du conteneur.

## Développement

```bash
php -S 127.0.0.1:8080 -t public        # base : data/app.sqlite (ou variable GP_DB)
php tests/run.php                      # tests CLI
./make-release.sh                      # php -l + tests + dist/gestion-projet-vX.Y.Z.zip
```

Arborescence : `public/` (seul dossier servi : `index.php`, `api.php`, `assets/`), `src/` (classes PHP), `migrations/`, `data/` (base, hors webroot), `docs/`, `examples/`, `tests/`, `bin/migrate.php`.

Pour ajouter une migration : créer `migrations/002_xxx.sql` ; elle est appliquée automatiquement au prochain accès et par `install.sh`.

## Sécurité

- Jeton CSRF (double soumission : cookie + en-tête `X-CSRF-Token`) sur toutes les requêtes POST.
- Requêtes préparées partout ; tout le texte (y compris le contenu importé) est échappé à l'affichage.
- `Content-Security-Policy` sans `unsafe-inline` pour les scripts.
- La base et le code PHP sont hors du dossier servi ; le vhost refuse tout accès hors de `public/`.
- L'identité (cookie) n'est **pas** une authentification : voir l'avertissement en haut.

## Dépannage

**Apache ne démarre pas dans le conteneur (`status=226/NAMESPACE`, « Failed to set up mount namespacing »).** Le conteneur LXC non privilégié n'autorise pas les espaces de noms utilisés par `apache2.service` (Debian 13). `install.sh` le détecte et ajoute `/etc/systemd/system/apache2.service.d/lxc.conf` (`PrivateTmp=false`). Autre solution, côté hôte Proxmox : `pct set <CTID> --features nesting=1` puis `pct reboot <CTID>`.
