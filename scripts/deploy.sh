#!/usr/bin/env bash
# Updates a running installation, in the same order every time:
#   backup -> maintenance mode -> new code -> composer (if needed) -> migrations
#   -> caches -> back up.
#
# Run it on the server, from the project folder (where artisan is):
#
#   bash scripts/deploy.sh git                 # host follows the `deploy` branch
#   bash scripts/deploy.sh zip /path/eleraky-abc1234.zip   # ZIP from the release workflow
#
# Options (environment variables):
#   SKIP_BACKUP=1      skip the database backup (not recommended)
#   DRY_RUN=1          print the steps without changing anything
#
# If the migrations fail the site STAYS in maintenance mode and the script
# stops: selling on code whose tables are not migrated breaks sales. Fix the
# problem (or restore the backup it just took) and run `php artisan up`.
#
# Never touched: .env, storage/ (logs, uploads, Passport keys, backups),
# public/storage. Upload folders under public/ (images, pwa_images,
# store_files) only receive files that do not exist there yet.

set -euo pipefail

MODE="${1:-}"
ZIP="${2:-}"
APP_DIR="$(pwd)"
PHP="${PHP:-php}"
DRY_RUN="${DRY_RUN:-0}"

say()  { printf '\n\033[1;32m==> %s\033[0m\n' "$*"; }
warn() { printf '\033[1;33m!! %s\033[0m\n' "$*" >&2; }
die()  { printf '\033[1;31mXX %s\033[0m\n' "$*" >&2; exit 1; }
run()  { if [ "$DRY_RUN" = "1" ]; then echo "[dry-run] $*"; else "$@"; fi; }
artisan() { run "$PHP" artisan "$@"; }

usage() {
    sed -n '2,12p' "$0" | sed 's/^# \{0,1\}//'
    exit 1
}

# ---------------------------------------------------------------- preflight
[ "$MODE" = "git" ] || [ "$MODE" = "zip" ] || usage
[ -f artisan ] || die "Run this from the project folder (no artisan file in $APP_DIR)."
[ -f .env ] || die ".env is missing. This script updates an existing install only."
command -v "$PHP" >/dev/null || die "PHP not found (set PHP=/path/to/php)."
"$PHP" -r 'exit(version_compare(PHP_VERSION, "8.3.0", ">=") ? 0 : 1);' \
    || die "PHP 8.3 or newer is required (found $("$PHP" -r 'echo PHP_VERSION;'))."
if [ "$MODE" = "zip" ]; then
    [ -n "$ZIP" ] && [ -f "$ZIP" ] || die "Give the path of the release ZIP: deploy.sh zip /path/file.zip"
    command -v unzip >/dev/null || die "unzip is not installed."
    command -v rsync >/dev/null || die "rsync is not installed."
fi
if [ "$MODE" = "git" ]; then
    command -v git >/dev/null || die "git is not installed."
    branch="$(git rev-parse --abbrev-ref HEAD)"
    [ "$branch" = "deploy" ] || die "This checkout is on '$branch'. Switch it once to the deploy branch: git fetch origin deploy && git checkout -B deploy origin/deploy (see docs/DEPLOY.md)."
    # The shop edits some tracked files through the UI (store images, module
    # switches), so a dirty tree is normal here. git merge --ff-only below
    # refuses by itself if an incoming change would overwrite one of them.
    if ! git diff --quiet; then
        warn "Files changed on the server (kept as they are):"
        git diff --name-only | sed 's/^/   /' >&2
    fi
fi

# ------------------------------------------------------------------ backup
if [ "${SKIP_BACKUP:-0}" != "1" ]; then
    say "Database backup (php artisan database:backup)"
    artisan database:backup || die "Backup failed; nothing was changed. Check DUMP_PATH in .env, or rerun with SKIP_BACKUP=1 if you have your own backup."
fi

# -------------------------------------------------------- maintenance mode
say "Maintenance mode on"
artisan down --retry=30 --refresh=15 || die "Could not enter maintenance mode; nothing was changed."

# ---------------------------------------------------------------- new code
if [ "$MODE" = "git" ]; then
    say "Pulling the deploy branch"
    before="$(git rev-parse HEAD)"
    run git fetch origin deploy
    run git merge --ff-only FETCH_HEAD || { artisan up; die "The update could not be applied (see git's message above: usually a file changed on the server that the update also changes). Nothing was changed; the site is back up."; }
    after="$(git rev-parse HEAD)"
    echo "code: ${before:0:7} -> ${after:0:7}"
    if command -v composer >/dev/null; then
        say "composer install --no-dev"
        run composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader
    else
        warn "Composer is not installed: vendor/ was not updated. Use the ZIP route if composer.lock changed."
    fi
else
    say "Unpacking $(basename "$ZIP")"
    tmp="$(mktemp -d)"
    trap 'rm -rf "$tmp"' EXIT
    run unzip -q "$ZIP" -d "$tmp"
    [ "$DRY_RUN" = "1" ] || [ -s "$tmp/artisan" ] || { artisan up; die "That ZIP has no artisan file at its top. Nothing was changed; the site is back up."; }
    # Code: copy over, never delete (old built JS stays valid for open tabs).
    run rsync -a \
        --exclude='.env' --exclude='storage/' --exclude='public/storage' \
        --exclude='public/images/' --exclude='public/pwa_images/' --exclude='public/store_files/' \
        --exclude='bootstrap/cache/*.php' \
        "$tmp/" "$APP_DIR/"
    # Upload folders: add new files, never overwrite what the shop uploaded.
    for d in public/images public/pwa_images public/store_files; do
        [ -d "$tmp/$d" ] && run rsync -a --ignore-existing "$tmp/$d/" "$APP_DIR/$d/"
    done
    [ -f "$tmp/RELEASE" ] && echo "release: $(head -1 "$tmp/RELEASE" | cut -c1-7)"
fi

run mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache

# -------------------------------------------------------------- migrations
say "Migrations"
if ! artisan migrate --force; then
    warn "MIGRATIONS FAILED. The site stays in maintenance mode on purpose."
    warn "Fix the error above and run: php artisan migrate --force && php artisan up"
    warn "Or restore the backup taken at the start (storage/app/backups or BACKUP_PATH)."
    exit 1
fi

# ------------------------------------------------------------ translations
say "UI translations (client-edited texts are kept)"
artisan translations:sync || warn "translations:sync failed; the site still works with the previous texts. Rerun it later."

# ------------------------------------------------------------------ caches
say "Caches"
artisan optimize:clear
# No config:cache on purpose: ~200 places in app/ read env() directly (SMS
# gateways, WooCommerce limits, SaaS...), and env() returns nothing once the
# config is cached. The SMS settings screen even clears the cache itself.
# Turn it on only after those reads move into config/ files.
artisan route:cache
artisan view:cache

say "Maintenance mode off"
artisan up

say "Done. Ask everyone to press Ctrl+F5 (the cashiers above all)."
