#!/usr/bin/env bash
# Cutover Raki API: `php -S` (PM2, 127.0.0.1:8082) -> php-fpm + nginx (A1-007). Run ON SERVER 1 as `ubuntu` (needs passwordless sudo).
#
#   bash deploy/cutover-php-fpm.sh            # do it
#   bash deploy/cutover-php-fpm.sh --check    # only look: prints what it would change, touches nothing
#   bash deploy/cutover-php-fpm.sh --rollback <backup-dir>   # put the old nginx site file back and reload
#
# What it changes (and nothing else):
#   1. /etc/php/<ver>/fpm/pool.d/raki.conf          new pool "raki" (the default pool "www" is untouched)
#   2. /var/cache/nginx/raki_media                  media cache dir
#   3. /etc/nginx/conf.d/raki-api.conf              http-level: fastcgi_cache_path + limit_req_zone
#   4. /etc/nginx/snippets/raki-api-locations.conf  the location blocks from deploy/nginx-raki-api.conf
#   5. the `location /raki-api/ { ... proxy_pass http://127.0.0.1:8082/ ... }` block in getmovira.com.conf becomes an include of (4)
# The site file is shared with the other getmovira.com APIs, so: every change is backed up first, `nginx -t` must pass before
# any reload, and the smoke test (profile.php without a token = 401, //.env = 404) must pass after it, otherwise the old site
# file is restored automatically. The PM2 process `raki_api` is NOT stopped: it is the rollback path and the deploy workflow's
# smoke check still calls 127.0.0.1:8082. Run `pm2 delete raki_api` only after a few stable days (and change that smoke check first).
set -euo pipefail

APP="${APP_DIR:-/home/ubuntu/apps/raki_api}"
PHPV="${PHP_VERSION:-8.3}"
SITE="${NGINX_SITE:-/etc/nginx/sites-enabled/getmovira.com.conf}"
SITE_HOST="${SITE_HOST:-getmovira.com}"
SOCK=/run/php/raki-fpm.sock
SRC="$APP/deploy/nginx-raki-api.conf"
MODE="${1:-run}"

say() { printf '\n== %s\n' "$*"; }
die() { printf 'ABORT: %s\n' "$*" >&2; exit 1; }

restore_site() {
  local bk="$1"
  [ -f "$bk/site.conf" ] || die "no site.conf in $bk"
  sudo cp -p "$bk/site.conf" "$SITE"
  sudo nginx -t && sudo systemctl reload nginx
  echo "nginx site file restored from $bk and reloaded (PM2 raki_api on :8082 serves again)."
}

if [ "$MODE" = "--rollback" ]; then
  restore_site "${2:?usage: --rollback <backup-dir>}"
  exit 0
fi

say "preflight"
[ -f "$SRC" ] || die "$SRC missing (deploy the API first)"
[ -f "$APP/deploy/php-fpm-raki.conf" ] || die "php-fpm pool file missing"
[ -f "$SITE" ] || die "$SITE not found (set NGINX_SITE=...)"
command -v "php-fpm$PHPV" >/dev/null || sudo test -x "/usr/sbin/php-fpm$PHPV" || die "php-fpm$PHPV not installed"
sudo -n true || die "needs passwordless sudo"
curl -fsS -o /dev/null -m 5 -w 'pm2 :8082 profile.php -> HTTP %{http_code} (expect 401)\n' http://127.0.0.1:8082/account/profile.php || true
# Migrations 013/014/015 must be in: without 015 the transaction DELETE is refused (fail-closed), without 014 there is no per-account rate limit.
( cd "$APP" && php -r '
  require "vendor/autoload.php"; Dotenv\Dotenv::createImmutable(getcwd())->safeLoad();
  $c = new mysqli($_ENV["DB_HOST"], $_ENV["DB_USER"], $_ENV["DB_PASS"], "", (int)$_ENV["DB_PORT"]);
  $need = [["raki","auth_throttle"],["raki","transaction_audit"],["raki","pos_sync_rejected"],["raki","audit_log"]];
  $miss = [];
  foreach ($need as [$s,$t]) { $r=$c->query("SELECT 1 FROM information_schema.tables WHERE table_schema=\"$s\" AND table_name=\"$t\""); if (!$r->num_rows) $miss[]="$s.$t"; }
  $r=$c->query("SELECT 1 FROM information_schema.columns WHERE table_schema=\"movira_core\" AND table_name=\"app_user\" AND column_name=\"session_valid_after\""); if (!$r->num_rows) $miss[]="movira_core.app_user.session_valid_after";
  if ($miss) { fwrite(STDERR, "missing migration objects: ".implode(", ",$miss)."\n"); exit(1); }
  echo "migrations 013-016: all objects present\n";
' ) || die "run migrations 013, 014, 015, 016 first (php scripts/migrate.php ...), see migrations/README.md"

# The two halves of nginx-raki-api.conf: the part for the `http` block and the part for the `server` block.
HTTP_PART="$(awk '/^# ---- blok `http`/{f=1;next} /^# ---- di dalam blok `server`/{f=0} f' "$SRC")"
SERVER_PART="$(awk '/^# ---- di dalam blok `server`/{f=1;next} f' "$SRC")"
[ -n "$HTTP_PART" ] && [ -n "$SERVER_PART" ] || die "could not split $SRC into http/server parts"

if [ "$MODE" = "--check" ]; then
  say "check only: nothing will be changed"
  echo "would install: /etc/php/$PHPV/fpm/pool.d/raki.conf, /etc/nginx/conf.d/raki-api.conf, /etc/nginx/snippets/raki-api-locations.conf"
  echo "would replace the /raki-api/ proxy_pass block in $SITE with an include. Current block:"
  sudo awk '/location \/raki-api\/ *\{/{f=1} f{print} f&&/^\t?\}/{exit}' "$SITE"
  exit 0
fi

BK="/home/ubuntu/backups/cutover-$(date +%Y%m%d-%H%M%S)"
mkdir -p "$BK"
sudo cp -p "$SITE" "$BK/site.conf"
for f in /etc/nginx/conf.d/raki-api.conf /etc/nginx/snippets/raki-api-locations.conf "/etc/php/$PHPV/fpm/pool.d/raki.conf"; do
  [ -f "$f" ] && sudo cp -p "$f" "$BK/$(basename "$f").prev" || true
done
echo "backup: $BK   (rollback: bash $APP/deploy/cutover-php-fpm.sh --rollback $BK)"

say "1/5 php-fpm pool"
sudo cp "$APP/deploy/php-fpm-raki.conf" "/etc/php/$PHPV/fpm/pool.d/raki.conf"
sudo "php-fpm$PHPV" -t
sudo systemctl reload "php$PHPV-fpm"
for i in 1 2 3 4 5 6 7 8 9 10; do [ -S "$SOCK" ] && break; sleep 1; done
[ -S "$SOCK" ] || die "pool socket $SOCK did not appear (check: journalctl -u php$PHPV-fpm -n 30). nginx was not touched."

say "2/5 cache dir"
sudo mkdir -p /var/cache/nginx/raki_media
sudo chown www-data:www-data /var/cache/nginx/raki_media
mkdir -p "$APP/storage/cache" && chmod u+rwX "$APP/storage/cache"

say "3/5 http-level nginx settings"
printf '# Generated by deploy/cutover-php-fpm.sh from deploy/nginx-raki-api.conf\n%s\n' "$HTTP_PART" | sudo tee /etc/nginx/conf.d/raki-api.conf >/dev/null

say "4/5 location blocks snippet"
sudo mkdir -p /etc/nginx/snippets
printf '# Generated by deploy/cutover-php-fpm.sh from deploy/nginx-raki-api.conf\n%s\n' "$SERVER_PART" | sudo tee /etc/nginx/snippets/raki-api-locations.conf >/dev/null

say "5/5 swap the proxy_pass block for the include"
sudo python3 - "$SITE" <<'PY'
import re, sys
p = sys.argv[1]
s = open(p).read()
pat = re.compile(r'\n[ \t]*location /raki-api/ \{[^{}]*proxy_pass http://127\.0\.0\.1:8082/;[^{}]*\}\n')
m = pat.findall(s)
if len(m) != 1:
    sys.exit("expected exactly one `location /raki-api/ { ... proxy_pass http://127.0.0.1:8082/ ... }` block, found %d; nothing changed" % len(m))
s = pat.sub("\n\t# Raki API: php-fpm (deploy/cutover-php-fpm.sh). Old block (PM2 php -S :8082) is in the backup dir.\n\tinclude snippets/raki-api-locations.conf;\n", s)
open(p, 'w').write(s)
PY

say "nginx -t"
if ! sudo nginx -t; then restore_site "$BK"; die "nginx -t failed, old site file restored"; fi
sudo systemctl reload nginx

say "smoke test through nginx (real TLS vhost, locally resolved)"
sleep 1
base="https://$SITE_HOST/raki-api"
res() { curl -sk -o /dev/null -m 15 -w '%{http_code}' --resolve "$SITE_HOST:443:127.0.0.1" "$@"; }
c1="$(res "$base/account/profile.php" || true)"
c2="$(res --path-as-is "$base//.env" || true)"
c3="$(res "$base/migrations/014_auth_throttle.sql" || true)"
c4="$(res -X POST -H 'Content-Type: application/json' -d '{}' "$base/account/login.php" || true)"
echo "profile.php (no token) -> $c1 (want 401)"
echo "//.env                 -> $c2 (want 404)"
echo "migrations/*.sql       -> $c3 (want 404)"
echo "login.php (empty body) -> $c4 (want 422)"
if [ "$c1" != 401 ] || [ "$c2" != 404 ] || [ "$c3" != 404 ] || [ "$c4" != 422 ]; then
  restore_site "$BK"
  die "smoke test failed, old site file restored. Look at: sudo tail -n 40 /var/log/nginx/error.log; sudo journalctl -u php$PHPV-fpm -n 30"
fi

say "DONE"
echo "Raki API now runs on php-fpm ($SOCK). PM2 raki_api (:8082) is still running as the rollback path."
echo "Also check by hand: log in on the dashboard, open POS, end a session (WhatsApp goes out after the response)."
echo "Rollback any time:  bash $APP/deploy/cutover-php-fpm.sh --rollback $BK"
