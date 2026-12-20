#!/usr/bin/env bash
# Installs or updates the Ta'allam backend on Hostinger shared hosting. Safe to run again.
#
#   bash deploy/hostinger/deploy.sh
#
# Environment (all optional):
#   PHP       PHP 8.3 or newer, command line (default: php)
#   COMPOSER  composer.phar path, run with $PHP (default: the composer on PATH)
#   BRANCH    git branch to deploy (default: the branch checked out now)
#   NO_PULL=1 deploy the code as it is, without git pull
set -euo pipefail

PHP="${PHP:-php}"
COMPOSER="${COMPOSER:-$(command -v composer || true)}"
APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$APP_DIR"

say() { printf '\n== %s\n' "$*"; }
fail() { printf '\n!! %s\n' "$*" >&2; exit 1; }
on_error() {
    printf '\n!! The deploy stopped at line %s. If the site is in maintenance mode, fix the cause and run this again,\n' "$1" >&2
    printf '!! or go back to the previous version (see "Rollback" in DEPLOY-HOSTINGER.ar.md), then: %s artisan up\n' "$PHP" >&2
}
trap 'on_error $LINENO' ERR

# The value of KEY in .env as Laravel reads it: the last assignment that is not a comment, without the CR of a Windows
# line end, the spaces around it or the quotes around it ('...' or "..."). An "=" inside the value is kept.
env_value() {
    sed -e 's/\r$//' .env \
        | { grep -E "^[[:space:]]*(export[[:space:]]+)?$1[[:space:]]*=" || true; } \
        | tail -n 1 \
        | sed -E -e "s/^[^=]*=//" -e 's/^[[:space:]]+//' -e 's/[[:space:]]+$//' \
                 -e "s/^'(.*)'\$/\\1/" -e 's/^"(.*)"$/\1/'
}

say "Checks"
"$PHP" -r 'exit(PHP_VERSION_ID >= 80300 ? 0 : 1);' || fail "$PHP is $("$PHP" -r 'echo PHP_VERSION;'); PHP 8.3 or newer is needed (set PHP=...)"
missing=$("$PHP" -r '$m=[]; foreach (["pdo_mysql","mbstring","openssl","sodium","fileinfo","zip","xmlreader","dom","tokenizer","ctype","iconv"] as $e) { if (!extension_loaded($e)) $m[]=$e; } echo implode(" ", $m);')
[ -z "$missing" ] || fail "PHP extensions missing: $missing (hPanel → Advanced → PHP Configuration → PHP Extensions)"
[ -n "$COMPOSER" ] && [ -f "$COMPOSER" ] || fail "composer not found; set COMPOSER=/path/to/composer.phar"
[ -f .env ] || fail ".env is missing: copy deploy/hostinger/.env.production.example to .env and fill it"
[ "$(env_value APP_ENV)" = production ] || fail ".env must have APP_ENV=production"

installed=0
[ -f vendor/autoload.php ] && installed=1
if [ "$installed" = 1 ]; then
    say "Maintenance mode on"
    "$PHP" artisan down --retry=30 || true
fi

if [ "${NO_PULL:-0}" != 1 ]; then
    say "git pull"
    branch="${BRANCH:-$(git rev-parse --abbrev-ref HEAD)}"
    git fetch origin "$branch"
    git checkout "$branch"
    git merge --ff-only "origin/$branch"
fi
echo "Deploying $(git log -1 --format='%h %s' 2>/dev/null || echo 'the code as it is')"

say "composer install (no test tools: --no-dev)"
# composer may be a .phar (run it with $PHP) or a wrapper script of the host (run it as it is).
if head -n 1 "$COMPOSER" | grep -q 'php'; then
    "$PHP" "$COMPOSER" install --no-dev --optimize-autoloader --no-interaction --no-progress
else
    "$COMPOSER" install --no-dev --optimize-autoloader --no-interaction --no-progress
fi

say "Folders"
mkdir -p storage/framework/cache/data storage/framework/views storage/framework/sessions storage/logs bootstrap/cache data/files
chmod -R u+rwX,g+rwX storage bootstrap/cache data

if [[ "$(env_value APP_KEY)" != base64:* ]]; then
    say "APP_KEY"
    "$PHP" artisan key:generate --force
fi
[[ "$(env_value TAALLAM_JWT_JWK)" == '{'*'}' ]] || fail "TAALLAM_JWT_JWK is empty: $PHP artisan identity:generate-jwk, then paste the line into .env in single quotes"
[[ "$(env_value TAALLAM_FIELD_KEY)" =~ ^[A-Za-z0-9+/]{43}=$ ]] || fail "TAALLAM_FIELD_KEY is empty or not 32 bytes in base64: openssl rand -base64 32"

say "Old file caches cleared"
# Not optimize:clear: it also empties the database cache (locks, limits), whose table does not exist before the first migrate.
"$PHP" artisan config:clear
"$PHP" artisan route:clear
"$PHP" artisan event:clear
"$PHP" artisan view:clear

say "Database"
"$PHP" artisan migrate --force
"$PHP" artisan platform:bootstrap

say "Caches"
"$PHP" artisan config:cache
"$PHP" artisan route:cache
"$PHP" artisan event:cache

say "Queue workers restart after their current job"
"$PHP" artisan queue:restart

say "Maintenance mode off"
"$PHP" artisan up

say "Done: $(git log -1 --format='%h %s' 2>/dev/null || echo 'deployed')"
