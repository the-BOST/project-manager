#!/usr/bin/env bash
# Installation / mise à jour de gestion-projet sur Debian 12 ou 13 (conteneur LXC Proxmox).
# Usage (en root, depuis le dossier dézippé) : bash install.sh [--dir /opt/gestion-projet] [--basic-auth]
# Idempotent : relancer le script met à jour le code sans toucher à data/ (base sauvegardée avant).
set -euo pipefail

DIR=/opt/gestion-projet
BASIC_AUTH=0
while [ $# -gt 0 ]; do
  case "$1" in
    --dir) DIR=${2:?--dir demande un chemin}; shift 2 ;;
    --dir=*) DIR=${1#*=}; shift ;;
    --basic-auth) BASIC_AUTH=1; shift ;;
    -h|--help) sed -n '2,4p' "$0"; exit 0 ;;
    *) echo "Option inconnue : $1" >&2; exit 1 ;;
  esac
done
SRC=$(cd "$(dirname "$0")" && pwd)
DIR=$(realpath -m "$DIR")
HTPASSWD=/etc/apache2/gestion-projet.htpasswd
VHOST=/etc/apache2/sites-available/gestion-projet.conf

say() { printf '\n\033[1m== %s\033[0m\n' "$*"; }

# 1. Vérifications
[ "$(id -u)" -eq 0 ] || { echo "À lancer en root." >&2; exit 1; }
. /etc/os-release
if [ "${ID:-}" != debian ] || { [ "${VERSION_ID:-}" != 12 ] && [ "${VERSION_ID:-}" != 13 ]; }; then
  echo "Système non supporté : ${PRETTY_NAME:-inconnu} (Debian 12 ou 13 attendu)." >&2; exit 1
fi
[ -f "$SRC/public/index.php" ] || { echo "Lance le script depuis le dossier dézippé (public/ introuvable)." >&2; exit 1; }

# 2. Paquets
say "Paquets"
export DEBIAN_FRONTEND=noninteractive
apt-get update -q
apt-get install -y -q apache2 libapache2-mod-php php-sqlite3 php-mbstring unzip

# 3 + 7. Code (data/ n'est jamais touché ; sauvegarde de la base si elle existe)
mkdir -p "$DIR/data/backups"
if [ -f "$DIR/data/app.sqlite" ]; then
  say "Mise à jour : sauvegarde de la base"
  BK="$DIR/data/backups/app-$(date +%Y%m%d-%H%M).sqlite"
  [ -e "$BK" ] && BK="${BK%.sqlite}-$(date +%S).sqlite"
  php -r '$p = new PDO("sqlite:" . $argv[1]); $p->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $p->prepare("VACUUM INTO ?")->execute([$argv[2]]);' \
    "$DIR/data/app.sqlite" "$BK"
  echo "Sauvegarde : $BK"
fi
if [ "$SRC" != "$DIR" ]; then
  say "Copie du code dans $DIR"
  for d in public src bin migrations docs examples tests; do
    rm -rf "${DIR:?}/$d"
    cp -a "$SRC/$d" "$DIR/$d"
  done
  cp -a "$SRC/VERSION" "$SRC/install.sh" "$SRC/make-release.sh" "$DIR/"
fi
chown -R root:root "$DIR"
chmod -R u=rwX,go=rX "$DIR"
chown -R www-data:www-data "$DIR/data"
chmod 750 "$DIR/data" "$DIR/data/backups"
find "$DIR/data" -type f -exec chmod 640 {} +

# 6. Authentification HTTP optionnelle (conservée lors des mises à jour)
if [ "$BASIC_AUTH" = 1 ]; then
  say "Authentification HTTP (Basic)"
  read -rp "Identifiant : " AUSER
  [ -n "$AUSER" ] || { echo "Identifiant vide." >&2; exit 1; }
  # htpasswd -i lit le mot de passe sur l'entrée standard (il n'apparaît pas dans la liste des processus).
  read -rsp "Mot de passe : " APASS; echo
  read -rsp "Confirmation : " APASS2; echo
  [ -n "$APASS" ] && [ "$APASS" = "$APASS2" ] || { echo "Mots de passe vides ou différents." >&2; exit 1; }
  if [ -f "$HTPASSWD" ]; then printf '%s\n' "$APASS" | htpasswd -iB "$HTPASSWD" "$AUSER"
  else printf '%s\n' "$APASS" | htpasswd -iBc "$HTPASSWD" "$AUSER"; fi
  unset APASS APASS2
  chown root:www-data "$HTPASSWD"; chmod 640 "$HTPASSWD"
fi
AUTH_BLOCK="    Require all granted"
if [ -f "$HTPASSWD" ]; then
  AUTH_BLOCK="    AuthType Basic
    AuthName \"Gestion de projet\"
    AuthUserFile $HTPASSWD
    Require valid-user"
fi

# 4. Vhost Apache
say "Apache"
cat > "$VHOST" <<CONF
# Généré par install.sh (gestion-projet) : sera réécrit à la prochaine mise à jour.
<VirtualHost *:80>
  DocumentRoot $DIR/public
  DirectoryIndex index.php

  <Directory $DIR>
    Require all denied
    AllowOverride None
    Options None
  </Directory>
  <Directory $DIR/public>
    AllowOverride None
    Options -Indexes
$AUTH_BLOCK
  </Directory>
  <FilesMatch "^\.">
    Require all denied
  </FilesMatch>

  Header always set X-Content-Type-Options "nosniff"
  Header always set X-Frame-Options "DENY"
  Header always set Referrer-Policy "same-origin"
  Header always set Content-Security-Policy "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; frame-ancestors 'none'; base-uri 'none'; form-action 'self'"
  ServerSignature Off

  ErrorLog \${APACHE_LOG_DIR}/gestion-projet-error.log
  CustomLog \${APACHE_LOG_DIR}/gestion-projet-access.log combined
</VirtualHost>
CONF
a2enmod -q headers
a2ensite -q gestion-projet
a2dissite -q 000-default 2>/dev/null || true
apache2ctl configtest

# 5. Base de données (créée / migrée par www-data pour qu'il en soit propriétaire)
say "Base de données"
runuser -u www-data -- php "$DIR/bin/migrate.php"

if [ -d /run/systemd/system ]; then
  systemctl enable -q apache2
  if ! { systemctl reload apache2 2>/dev/null || systemctl restart apache2; }; then
    # LXC non privilégié (Proxmox) sans « nesting » : systemd ne peut pas créer le /tmp privé
    # d'apache2.service (erreur 226/NAMESPACE). On désactive ce cloisonnement pour ce service.
    if [ "$(systemd-detect-virt -c 2>/dev/null)" = lxc ]; then
      say "Conteneur LXC : désactivation de PrivateTmp pour apache2"
      mkdir -p /etc/systemd/system/apache2.service.d
      printf '[Service]\nPrivateTmp=false\nPrivateDevices=false\nProtectSystem=false\nProtectHome=false\n' \
        > /etc/systemd/system/apache2.service.d/lxc.conf
      systemctl daemon-reload
      systemctl restart apache2
    else
      exit 1
    fi
  fi
else
  service apache2 status >/dev/null 2>&1 && service apache2 reload || service apache2 start
fi

# 8. URL
IP=$(hostname -I 2>/dev/null | awk '{print $1}')
say "Terminé (version $(cat "$DIR/VERSION"))"
echo "URL : http://${IP:-<IP du conteneur>}/"
[ -f "$HTPASSWD" ] || echo "Attention : aucun mot de passe applicatif. Réseau privé, Tailscale ou --basic-auth uniquement."
