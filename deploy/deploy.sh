#!/usr/bin/env bash
# Déploie le hub sur l'hébergement o2switch (bêta). À lancer sur ton PC, depuis le dépôt.
#
#   deploy/deploy.sh init       1re fois : dossiers + .env (secrets générés SUR le serveur, jamais affichés)
#   deploy/deploy.sh            déploie le commit HEAD (doit être celui d'origin/main, CI verte)
#   deploy/deploy.sh rollback   revient à la version précédente (< 1 min)
#
# Sur le serveur :
#   ~/apps/hub/releases/<date>-<commit>/   une version complète par déploiement (5 gardées)
#   ~/apps/hub/shared/.env, shared/storage partagés entre versions
#   ~/apps/hub/current -> releases/…       lien changé en une seule opération : jamais de site à moitié copié
# Racine web du sous-domaine (cPanel) : apps/hub/current/public — le reste du code n'est pas servi.
set -euo pipefail

HOST="${DEPLOY_HOST:-andy-server}"
APP_DIR="${DEPLOY_DIR:-apps/hub}"                      # relatif au home du compte
URL="${DEPLOY_URL:-https://beta-api.andy-montaru.fr}"
DB_NAME="${DEPLOY_DB:-viyo8618_DOCS_BDD}"
DB_USER="${DEPLOY_DB_USER:-viyo8618_ADMIN}"
# Lanceur PHP 8.4 créé par `init` sur le serveur (`php` en SSH = 8.1, trop vieux). DEPLOY_PHP : autre PHP (tests).
PHP="${DEPLOY_PHP:-}"
# PHP 8.4 de CloudLinux. Sans PHP_INI_SCAN_DIR il démarre sans mbstring, intl, dom…, qui sont dans la
# configuration du compte (cPanel → Select PHP Version → 8.4) : /etc/cl.php.d/alt-php84.
ALT_PHP=/opt/alt/php84/usr/bin/php
ALT_INI=/etc/cl.php.d/alt-php84
KEEP=5

die() { echo "ERREUR : $*" >&2; exit 1; }
remote() { ssh -o BatchMode=yes -o ConnectTimeout=15 "$HOST" "$@"; }

cd "$(git rev-parse --show-toplevel)"
remote true 2>/dev/null || die "SSH vers $HOST impossible : IP autorisée dans cPanel (Autorisation SSH) ? clé chargée (ssh-add ~/.ssh/id_rsa_mcp_access) ?"

check() {
    local code
    code=$(curl -s -o /dev/null -m 20 -w '%{http_code}' "$URL/up" || true)
    [ "$code" = 200 ] || die "$URL/up répond « $code ». Revenir en arrière : deploy/deploy.sh rollback ; logs : ssh $HOST 'tail -50 $APP_DIR/shared/storage/logs/laravel-*.log'"
    echo "OK : $URL/up répond 200"
}

init() {
    remote "APP_DIR='$APP_DIR' PHP='$PHP' ALT_PHP='$ALT_PHP' ALT_INI='$ALT_INI' URL='$URL' DB_NAME='$DB_NAME' DB_USER='$DB_USER' bash -s" <<'REMOTE'
set -euo pipefail
cd ~
mkdir -p "$APP_DIR"/releases "$APP_DIR"/shared/storage/{app/public,framework/{cache/data,sessions,views},logs}

if [ -z "$PHP" ]; then
    PHP="$HOME/$APP_DIR/php"
    printf '%s\n' '#!/bin/bash' \
        "# PHP 8.4 + extensions du compte (cPanel → Select PHP Version). Usage : ~/$APP_DIR/php artisan …" \
        "export PHP_INI_SCAN_DIR=$ALT_INI" \
        "exec $ALT_PHP \"\$@\"" > "$PHP"
    chmod 700 "$PHP"
fi
missing=""
for m in pdo_mysql mbstring openssl tokenizer xml ctype fileinfo dom filter session; do
    "$PHP" -m </dev/null | grep -qix "$m" || missing="$missing $m"
done
[ -z "$missing" ] || { echo "ERREUR : extensions PHP manquantes :$missing (cPanel → Select PHP Version → 8.4 → les cocher)." >&2; exit 1; }
echo "PHP $("$PHP" -r 'echo PHP_VERSION;' </dev/null), extensions OK : $PHP"

ENV="$APP_DIR/shared/.env"
if [ -e "$ENV" ]; then echo "$ENV existe déjà : rien changé."; exit 0; fi

umask 077                                    # .env lisible par toi seul
hex() { "$PHP" -r 'echo bin2hex(random_bytes(32));' </dev/null; }
cat > "$ENV" <<EOF
APP_NAME=Hub
APP_ENV=production
APP_KEY=base64:$("$PHP" -r 'echo base64_encode(random_bytes(32));' </dev/null)
APP_DEBUG=false
APP_URL=$URL
APP_LOCALE=fr

LOG_CHANNEL=stack
LOG_STACK=daily
LOG_DAILY_DAYS=14
LOG_LEVEL=warning

DB_CONNECTION=mariadb
DB_HOST=localhost
DB_PORT=3306
DB_DATABASE=$DB_NAME
DB_USERNAME=$DB_USER
DB_PASSWORD=

SESSION_DRIVER=database
CACHE_STORE=file
QUEUE_CONNECTION=sync
MAIL_MAILER=log

JWT_SECRET=$(hex)
JWT_TTL=60
JWT_REFRESH_TTL=10080
TEMP_PASSWORD_TTL_HOURS=72
PASSWORD_PEPPER=$(hex)
EOF
echo "Créé : ~/$ENV (APP_KEY, JWT_SECRET, PASSWORD_PEPPER générés ici, jamais affichés)."
echo "À faire : nano ~/$ENV  → renseigner DB_PASSWORD (et vérifier DB_USERNAME)."
REMOTE
}

deploy() {
    [ -z "$(git status --porcelain)" ] || die "modifications non commitées : on déploie un commit, pas un dossier de travail."
    git fetch -q origin main
    [ "$(git rev-parse HEAD)" = "$(git rev-parse origin/main)" ] || die "HEAD n'est pas origin/main : pousse d'abord et attends la CI verte."
    remote "grep -q '^DB_PASSWORD=..*' '$APP_DIR/shared/.env' && { [ -n '$PHP' ] || [ -x '$APP_DIR/php' ]; }" 2>/dev/null \
        || die "pas de .env complet sur le serveur : deploy/deploy.sh init, puis renseigne DB_PASSWORD."

    local rel build
    rel="$(date +%Y%m%d-%H%M%S)-$(git rev-parse --short HEAD)"
    build="$(mktemp -d)"
    # mktemp crée le dossier en 700 et rsync -a recopie ces droits : Apache ne pourrait pas entrer dans la version.
    chmod 755 "$build"
    # Chemin développé maintenant : à la sortie du script, la variable locale n'existe plus.
    trap "rm -rf '$build'" EXIT

    echo "→ Construction de $rel"
    git archive HEAD | tar -x -C "$build"
    composer install --working-dir="$build" --no-dev --optimize-autoloader --no-interaction --no-progress --quiet
    rm -rf "$build"/{tests,storage,deploy,.github,compose.yaml,phpunit.xml}   # storage → lien vers shared/

    echo "→ Envoi"
    rsync -az "$build"/ "$HOST:$APP_DIR/releases/$rel/"

    echo "→ Migrations, rôles, caches, bascule"
    remote "APP_DIR='$APP_DIR' PHP='$PHP' REL='$rel' KEEP='$KEEP' bash -s" <<'REMOTE'
set -euo pipefail
PHP="${PHP:-$HOME/$APP_DIR/php}"
cd ~/"$APP_DIR"
R="releases/$REL"
# Échec avant la bascule → version supprimée : un `rollback` ne doit jamais tomber sur une version jamais mise en ligne.
trap 'rm -rf "$HOME/$APP_DIR/$R"; echo "Échec : $REL supprimée, la version en ligne n a pas changé." >&2' ERR
ln -s ../../shared/storage "$R/storage"
ln -s ../../shared/.env "$R/.env"
# cPanel (MultiPHP) écrit le choix de version PHP dans le .htaccess de la racine web.
# On le reporte dans la nouvelle version, sinon le site retomberait sur le PHP par défaut.
if [ -f current/public/.htaccess ]; then
    sed -n '/# php -- BEGIN cPanel-generated handler/,/# php -- END cPanel-generated handler/p' current/public/.htaccess >> "$R/public/.htaccess"
fi
cd "$R"
# Si une étape échoue (set -e), on s'arrête AVANT la bascule : l'ancienne version reste en ligne.
# </dev/null : le script arrive par l'entrée standard de `bash -s` ; une commande qui la lirait avalerait la suite.
"$PHP" artisan migrate --force </dev/null
"$PHP" artisan db:seed --force </dev/null          # rôles et permissions (idempotent)
"$PHP" artisan optimize </dev/null
cd ~/"$APP_DIR"
ln -sfn "$R" current.tmp && mv -Tf current.tmp current   # rename = bascule atomique
trap - ERR                                               # en ligne : ne plus jamais la supprimer
ls -1d releases/* | head -n -"$KEEP" | xargs -r rm -rf
echo "En ligne : $REL"
REMOTE
    check
}

rollback() {
    remote "APP_DIR='$APP_DIR' bash -s" <<'REMOTE'
set -euo pipefail
cd ~/"$APP_DIR"
cur="$(readlink current)"
prev="$(ls -1d releases/* | awk -v c="$cur" '$0 == c { print p; exit } { p = $0 }')"
[ -n "$prev" ] || { echo "Aucune version précédente." >&2; exit 1; }
ln -sfn "$prev" current.tmp && mv -Tf current.tmp current
echo "Revenu à $prev (les migrations de la version annulée restent appliquées)."
REMOTE
    check
}

case "${1:-deploy}" in
    init) init ;;
    deploy) deploy ;;
    rollback) rollback ;;
    *) die "usage : deploy/deploy.sh [init|deploy|rollback]" ;;
esac
