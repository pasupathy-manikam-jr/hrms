#!/usr/bin/env bash
#
# Staging deploy (run ON the server): https://ui.staging.oriclabdev.com/hrms
#
#   Usage:  cd ~/hrms && bash scripts/deploy.sh
#           The branch follows APP_URL (domain root -> deploy-root); DEPLOY_BRANCH=... overrides it.
#           ~/bin goes first on PATH; dev packages are skipped unless APP_ENV is local/staging.
#
# Pulls a CI-built branch (main + compiled public/build, see
# .github/workflows/deploy-assets.yml): `deploy` is built for the /hrms
# subfolder, `deploy-root` for a domain root. Migrates and refreshes caches.
# No npm/node on the server.
#
set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/.."

# Pick the build from APP_URL: a subfolder (…/hrms) needs `deploy`, a domain root needs `deploy-root`.
APP_URL="$(grep -E '^APP_URL=' .env | cut -d= -f2- | tr -d '"'"'"'')"
if [[ "${APP_URL%/}" =~ ^https?://[^/]+$ ]]; then DEFAULT_BRANCH=deploy-root; else DEFAULT_BRANCH=deploy; fi
BRANCH="${DEPLOY_BRANCH:-$DEFAULT_BRANCH}"

# cPanel hosts keep the CLI php and composer in ~/bin (plain `php` there can be php-cgi).
if [ -d "$HOME/bin" ]; then export PATH="$HOME/bin:$PATH"; fi

# Dev packages (faker for demo seeding) only on local/staging.
APP_ENV="$(grep -E '^APP_ENV=' .env | cut -d= -f2- | tr -d '"'"'"'')"
if [[ "$APP_ENV" != local && "$APP_ENV" != staging ]]; then export COMPOSER_NO_DEV=1; fi

# Stash hand-edits instead of silently destroying them with the reset below.
if [ -n "$(git status --porcelain --untracked-files=no)" ]; then
    STAMP="pre-deploy-$(date +%Y%m%d-%H%M%S)"
    echo "==> Local changes found; stashing as '$STAMP'"
    git stash push -m "$STAMP"
fi

echo "==> Fetching $BRANCH branch"
git fetch origin "$BRANCH"

# public/build is untracked until the first switch to the deploy branch, which tracks it.
if [ "$(git branch --show-current)" != "$BRANCH" ]; then
    rm -rf public/build
fi

# The deploy branches are force-pushed by CI each build, so reset rather than pull/merge.
git checkout -B "$BRANCH" "origin/$BRANCH"
git reset --hard "origin/$BRANCH"

echo "==> Installing PHP dependencies"
composer install --no-interaction --no-progress --optimize-autoloader

echo "==> Migrating"
php artisan migrate --force

echo "==> Refreshing caches"
php artisan optimize:clear
php artisan config:cache
php artisan view:cache
php artisan event:cache

# A separate docroot named after the domain (cPanel addon/subdomain) gets its own copy of the assets.
DOCROOT="$HOME/public_html/$(echo "$APP_URL" | sed -E 's#^https?://([^/]+).*#\1#')"
if [ -d "$DOCROOT" ]; then
    echo "==> Copying assets to $DOCROOT"
    cp -r public/build "$DOCROOT/"
fi

echo "==> Deployed $(git log --oneline -1)"
