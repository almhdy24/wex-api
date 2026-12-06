#!/usr/bin/env bash
# Builds wex-deploy-<version>.zip: the exact web-root layout for single-directory hosting.
# CI ONLY (builds the web app and installs composer deps) — never run on the phone.
#
# Usage: scripts/package-deploy.sh <path-to-wex-web> [version] [core-dir-name]
set -euo pipefail

API_DIR="$(cd "$(dirname "$0")/.." && pwd)"
WEB_DIR="$(cd "${1:?path to wex-web}" && pwd)"
VERSION="${2:-$(git -C "$API_DIR" describe --tags --always 2>/dev/null || date +%Y%m%d)}"
CORE="${3:-_wex_core}"
OUT="$API_DIR/build/deploy"
ROOT="$OUT/webroot"
ZIP="$API_DIR/build/wex-technology-release-${VERSION}.zip"

[[ "$CORE" =~ ^[A-Za-z0-9_-]{3,64}$ ]] || { echo "invalid core dir name: $CORE" >&2; exit 1; }

rm -rf "$OUT" "$ZIP"
mkdir -p "$ROOT"

echo "==> web build"
( cd "$WEB_DIR" && npm ci --no-audit --no-fund && VITE_API_BASE_URL=/api/v1 npm run build )
cp -R "$WEB_DIR/dist/." "$ROOT/"

echo "==> api core ($CORE)"
mkdir -p "$ROOT/$CORE"
rsync -a --delete \
  --exclude '.git' --exclude 'tests' --exclude 'build' --exclude 'docs' --exclude 'scripts' \
  --exclude 'deploy' --exclude 'public' --exclude 'node_modules' --exclude '.github' \
  --exclude '.env' --exclude 'env' --exclude 'phpunit*' --exclude '*.md' \
  --exclude 'writable/*.sqlite' --exclude 'writable/database/*.sqlite' --exclude 'writable/logs/*' --exclude 'writable/cache/*' \
  --exclude 'writable/session/*' --exclude 'writable/uploads/*' --exclude 'writable/debugbar/*' \
  --exclude 'writable/*.lock' --exclude 'writable/cron_state.json' \
  --exclude 'app/Database/Seeds/DevSeeder.php' --exclude 'app/Database/Seeds/AdminSeeder.php' \
  --exclude 'app/Database/Seeds/DatabaseSeeder.php' --exclude 'app/Database/Seeds/SettingsSeeder.php' \
  --exclude 'writable/database/*' --exclude 'writable/uploads/*' --exclude 'public/uploads/*' \
  "$API_DIR/" "$ROOT/$CORE/"
( cd "$ROOT/$CORE" && composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist --quiet )
mkdir -p "$ROOT/$CORE/writable/"{cache,logs,session,uploads/proofs,database}
cp "$API_DIR/deploy/heliohost/env.production.example" "$ROOT/$CORE/.env.example"
# Build stamp read by GET /api/v1/version (commit + date only, no secrets).
printf '{"commit":"%s","built_at":"%s"}\n' "$(git -C "$API_DIR" rev-parse --short=12 HEAD 2>/dev/null || echo unknown)" "$(date -u +%Y-%m-%dT%H:%M:%SZ)" > "$ROOT/$CORE/build-stamp.json"

echo "==> web-root files"
mkdir -p "$ROOT/api" "$ROOT/uploads/products" "$ROOT/snapshots"
sed "s/__WEX_CORE_DIR__/$CORE/g" "$API_DIR/deploy/heliohost/api/index.php" > "$ROOT/api/index.php"
cp "$API_DIR/deploy/heliohost/api/.htaccess" "$ROOT/api/.htaccess"
sed "s/__WEX_CORE_DIR__/$CORE/g" "$API_DIR/deploy/heliohost/root.htaccess" > "$ROOT/.htaccess"
cp "$API_DIR/deploy/heliohost/core/.htaccess" "$ROOT/$CORE/.htaccess"
cp "$API_DIR/deploy/heliohost/uploads/.htaccess" "$ROOT/uploads/.htaccess"
cp "$API_DIR/deploy/heliohost/snapshots/.htaccess" "$ROOT/snapshots/.htaccess"   # static JSON fallback, written by cron
[ -f "$API_DIR/public/robots.txt" ] && [ ! -f "$ROOT/robots.txt" ] && cp "$API_DIR/public/robots.txt" "$ROOT/robots.txt"

# Second line of defence: an index stub in every non-public directory of the core.
find "$ROOT/$CORE" -type d -not -path '*/vendor/*' | while read -r d; do
  [ -e "$d/index.html" ] || [ -e "$d/index.php" ] || cp "$API_DIR/deploy/heliohost/stub-index.html" "$d/index.html"
done

echo "==> validate"
fail() { echo "LAYOUT ERROR: $*" >&2; exit 1; }
for f in index.html .htaccess .well-known/assetlinks.json api/index.php api/.htaccess "$CORE/.htaccess" "$CORE/.env.example" \
         "$CORE/app/Config/Paths.php" "$CORE/vendor/codeigniter4/framework/system/Boot.php" uploads/.htaccess snapshots/.htaccess; do
  [ -e "$ROOT/$f" ] || fail "missing $f"
done
[ -e "$ROOT/$CORE/.env" ] && fail ".env must not be shipped"
grep -q "__WEX_CORE_DIR__" "$ROOT/.htaccess" "$ROOT/api/index.php" && fail "unsubstituted core dir"
# Android App Links: the dot folder must be in the web root and the root .htaccess must serve it (wex-web script)
WEX_ROOT_HTACCESS="$ROOT/.htaccess" node "$WEB_DIR/scripts/check-assetlinks.mjs" "$ROOT" || fail "assetlinks.json or its .htaccess rules"
BAD=$(find "$ROOT" \( -name '*.sqlite' -o -name '*.sqlite3' -o -name '*.db' -o -name '*.log' -o -name '.git' -o -name 'phpunit*' -o -name '.env' \) \
  -not -path '*/vendor/*')
[ -n "$BAD" ] && { echo "$BAD" >&2; fail "dev/secret files present"; }
[ -d "$ROOT/$CORE/tests" ] && fail "tests shipped"
# no secret values in shipped env files (keys must be present but empty in the example)
SECRETS=$(grep -RHE "^(JWT_SECRET|encryption\.key|INSTALL_TOKEN|CRON_TOKEN|VAPID_PRIVATE_KEY|email\.SMTPPass|database\.default\.password) *= *[^[:space:]]" \
  "$ROOT/$CORE" --include='.env*' 2>/dev/null || true)
[ -n "$SECRETS" ] && { echo "$SECRETS" >&2; fail "secret value in a shipped env file"; }
php -l "$ROOT/api/index.php" >/dev/null

echo "==> verify-package (dev data, secrets, placeholders)"
"$API_DIR/scripts/verify-package.sh" "$ROOT" "$CORE"

echo "==> manifest + zip"
{
  echo "# Wex Technology release $VERSION"
  echo "# wex-api $(git -C "$API_DIR" rev-parse HEAD 2>/dev/null || echo unknown)"
  echo "# wex-web $(git -C "$WEB_DIR" rev-parse HEAD 2>/dev/null || echo unknown)"
  echo "# built $(date -u +%Y-%m-%dT%H:%M:%SZ) — sha256 of every file below"
  ( cd "$ROOT" && find . -type f -not -name MANIFEST.txt | LC_ALL=C sort | xargs sha256sum )
} > "$OUT/MANIFEST.txt"
mv "$OUT/MANIFEST.txt" "$ROOT/MANIFEST.txt"
( cd "$ROOT" && zip -qr9 "$ZIP" . )
# zip must carry the dot folder (some zip/copy steps skip hidden entries)
unzip -l "$ZIP" | awk '$4 == ".well-known/assetlinks.json" { f = 1 } END { exit !f }' || { echo "release zip lacks .well-known/assetlinks.json" >&2; exit 1; }
( cd "$(dirname "$ZIP")" && sha256sum "$(basename "$ZIP")" > "$(basename "$ZIP").sha256" )
echo "built $ZIP ($(du -h "$ZIP" | cut -f1)), $(grep -vc '^#' "$ROOT/MANIFEST.txt") files"
cat "$ZIP.sha256"
