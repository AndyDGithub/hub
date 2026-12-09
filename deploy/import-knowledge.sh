#!/usr/bin/env bash
# Importe la megadoc et les cours dans la base de la bêta, depuis ton PC, par un tunnel SSH.
# (pdftotext n'existe pas sur o2switch ; la base n'est jamais exposée sur Internet.)
#
#   deploy/import-knowledge.sh           simulation : affiche ce qui serait créé
#   deploy/import-knowledge.sh --write   écrit
set -euo pipefail

HOST="${DEPLOY_HOST:-andy-server}"
APP_DIR="${DEPLOY_DIR:-apps/hub}"
PORT="${TUNNEL_PORT:-3310}"
SKILLS="${MEGADOC_SKILLS:-$HOME/hesso/megadoc_skills.md}"
MEGADOC="${MEGADOC_DIR:-$HOME/megadoc}"
COURSES="${COURSES_DIR:-$HOME/hesso_courses}"
WRITE="${1:-}"

die() { echo "ERREUR : $*" >&2; exit 1; }
[ -z "$WRITE" ] || [ "$WRITE" = --write ] || die "usage : deploy/import-knowledge.sh [--write]"
for p in "$SKILLS" "$MEGADOC" "$COURSES"; do [ -e "$p" ] || die "introuvable : $p"; done

cd "$(git rev-parse --show-toplevel)"
docker image inspect hub-importer >/dev/null 2>&1 || docker build -q -t hub-importer -f deploy/importer.Dockerfile deploy >/dev/null

# Identifiants lus dans le .env du serveur, gardés en mémoire : jamais écrits sur disque ni affichés.
envfile="$(ssh -o BatchMode=yes "$HOST" "grep -E '^DB_(DATABASE|USERNAME|PASSWORD)=' '$APP_DIR/shared/.env'")" \
    || die "impossible de lire $APP_DIR/shared/.env sur le serveur (deploy/deploy.sh init fait ?)"
val() { sed -n "s/^$1=//p" <<<"$envfile" | sed -e 's/^"\(.*\)"$/\1/' -e "s/^'\(.*\)'$/\1/"; }
export DB_DATABASE DB_USERNAME DB_PASSWORD
DB_DATABASE="$(val DB_DATABASE)"; DB_USERNAME="$(val DB_USERNAME)"; DB_PASSWORD="$(val DB_PASSWORD)"
[ -n "$DB_PASSWORD" ] || die "DB_PASSWORD vide dans le .env du serveur."

# Tunnel : 127.0.0.1:$PORT sur ton PC → MariaDB du serveur. Fermé à la sortie, même en cas d'erreur.
sock="$(mktemp -u)"
ssh -o BatchMode=yes -o ExitOnForwardFailure=yes -M -S "$sock" -fN -L "127.0.0.1:$PORT:127.0.0.1:3306" "$HOST"
empty="$(mktemp)"
trap 'ssh -S "$sock" -O exit "$HOST" 2>/dev/null; rm -f "$empty"' EXIT

artisan() {
    # .env du dépôt masqué par un fichier vide : seule la base du tunnel est joignable.
    # Mots de passe passés par -e NOM (valeur prise dans l'environnement), pas sur la ligne de commande.
    docker run --rm --network host -u "$(id -u):$(id -g)" \
        -v "$PWD":/app -v "$empty":/app/.env:ro -w /app \
        -v "$SKILLS":/megadoc/megadoc_skills.md:ro -v "$MEGADOC":/megadoc/pages:ro -v "$COURSES":/courses:ro \
        -e HOME=/tmp -e APP_ENV=production -e APP_KEY="base64:$(head -c32 /dev/urandom | base64)" -e CACHE_STORE=array \
        -e DB_CONNECTION=mariadb -e DB_HOST=127.0.0.1 -e DB_PORT="$PORT" -e DB_DATABASE -e DB_USERNAME -e DB_PASSWORD \
        hub-importer php artisan "$@"
}

artisan hub:knowledge:import /megadoc/megadoc_skills.md /megadoc/pages ${WRITE:+--write}
artisan hub:courses:import /courses ${WRITE:+--write}
