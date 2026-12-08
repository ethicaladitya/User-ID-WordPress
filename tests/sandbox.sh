#!/usr/bin/env bash
# Release gate for User ID: throwaway WordPress (latest, SQLite, php -S), no Docker, downloads only from wordpress.org.
#   tests/sandbox.sh [plugin-dir|zip]   default: this repo
# 1. Plugin Check on the plugin (errors and warnings fail).
# 2. Single site: Login as User round trip (banner, return link, back to admin), admin targets refused,
#    capability-subset rule, admin assets served, no PHP notices from the plugin.
# 3. Multisite: a site administrator can't impersonate; a super admin can, and returns.
# 4. Upgrade from 2.0.1 leftovers: legacy meta flag and expiration-less session rows are removed.
set -euo pipefail
HERE="$(cd "$(dirname "$0")/.." && pwd)"
SRC="${1:-$HERE}"
SB="$HERE/.sandbox"
PORT="${PORT:-8897}"
U="http://localhost:$PORT"
export WP_CLI_PHP_ARGS='-d error_reporting=0'
wpq() { # wp-cli in the sandbox, without the phar's PHP 8.6 deprecation lines; keeps wp's exit code
  local o rc=0; o=$(cd "$SB/wordpress" && wp "$@" 2>/dev/null) || rc=$?
  printf '%s\n' "$o" | grep -v -E '^(Deprecated: .*phar://|$)' || true; return $rc; }
pass() { echo "  ok  $*"; }
fail() { echo "FAIL  $*" >&2; exit 1; }
command -v wp >/dev/null || fail "wp-cli missing"

! lsof -nP -iTCP:"$PORT" -sTCP:LISTEN >/dev/null 2>&1 || fail "port $PORT busy (PORT=... to pick another)"
rm -rf "$SB"; mkdir -p "$SB/dl"
curl -fsSLo "$SB/dl/wp.tar.gz" https://wordpress.org/latest.tar.gz
tar -xzf "$SB/dl/wp.tar.gz" -C "$SB"
for p in sqlite-database-integration plugin-check; do
  curl -fsSLo "$SB/dl/$p.zip" "https://downloads.wordpress.org/plugin/$p.latest-stable.zip"
  unzip -q -o "$SB/dl/$p.zip" -d "$SB/wordpress/wp-content/plugins/"
done
P="$SB/wordpress/wp-content/plugins/sqlite-database-integration"
sed -e "s|{SQLITE_IMPLEMENTATION_FOLDER_PATH}|$P|" -e "s|{SQLITE_PLUGIN}|sqlite-database-integration/load.php|g" \
  "$P/db.copy" > "$SB/wordpress/wp-content/db.php"
wpq config create --dbname=wp --dbuser=x --dbpass=x --skip-check --quiet
wpq config set WP_DEBUG true --raw --quiet
wpq config set WP_DEBUG_LOG true --raw --quiet
wpq config set DISABLE_WP_CRON true --raw --quiet
AP="$(openssl rand -hex 12)"
wpq core install --url="$U" --title=UserID-sandbox --admin_user=admin --admin_email=admin@example.test \
  --skip-email --admin_password="$AP" >/dev/null
echo "  sandbox: WordPress $(wpq core version) on SQLite"

DEST="$SB/wordpress/wp-content/plugins/user-id"
if [[ "$SRC" == *.zip ]]; then unzip -q -o "$SRC" -d "$SB/wordpress/wp-content/plugins/"
else
  mkdir -p "$DEST"
  (cd "$SRC" && git ls-files -co --exclude-standard 2>/dev/null || find . -type f | sed 's|^\./||') | grep -v -E '^(tests/|\.|build/|build\.sh)' | while read -r f; do
    mkdir -p "$DEST/$(dirname "$f")"; cp "$SRC/$f" "$DEST/$f"; done
fi
wpq plugin activate plugin-check >/dev/null
wpq plugin activate user-id >/dev/null || fail "activation"
pass "activates ($(wpq plugin get user-id --field=version))"

out="$(cd "$SB/wordpress" && wp plugin check user-id --format=csv --fields=file,line,type,code,message \
  --include-low-severity-errors --include-low-severity-warnings 2>&1 | grep -v -i deprecat || true)"
if grep -qE ',(ERROR|WARNING),' <<<"$out" || ! grep -q "No errors found" <<<"$out"; then
  echo "$out" >&2; fail "Plugin Check found errors or warnings"; fi
pass "Plugin Check (no errors, no warnings, low severity included)"

# Router so php -S serves multisite sub-directory sites too.
cat > "$SB/router.php" <<'EOF'
<?php
$root = __DIR__ . '/wordpress';
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (!file_exists($root . $path) && preg_match('#^/[_0-9a-zA-Z-]+(/.*)$#', $path, $m) && file_exists($root . $m[1])) { $path = $m[1]; }
$file = $root . $path;
if (is_dir($file)) $file = rtrim($file, '/') . '/index.php';
if (is_file($file) && substr($file, -4) !== '.php') return false;
if (!is_file($file)) $file = $root . '/index.php';
$_SERVER['SCRIPT_FILENAME'] = $file; $_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = substr($file, strlen($root));
chdir(dirname($file)); require $file;
EOF
(cd "$SB" && exec php -S "localhost:$PORT" -t wordpress router.php >"$SB/server.log" 2>&1) &
SRV=$!; trap 'kill $SRV 2>/dev/null || true' EXIT; sleep 1

login() { # jar user pass
  rm -f "$1"; curl -s -c "$1" -b "$1" -o /dev/null "$U/wp-login.php"
  curl -s -c "$1" -b "$1" -o /dev/null --data-urlencode "log=$2" --data-urlencode "pwd=$3" \
    -d "wp-submit=Log+In&testcookie=1" "$U/wp-login.php"; }
get() { curl -s -c "$1" -b "$1" "$2"; }
code() { curl -s -c "$1" -b "$1" -o /dev/null -w '%{http_code}' "$2"; }
link_for() { grep -o "href=\"[^\"]*user_id_impersonate[^\"]*user=$2&[^\"]*\"" "$1" | head -1 | sed 's/href="//;s/"$//;s/&#038;/\&/g'; }
return_link() { grep -o 'href="[^"]*user_id_action=return_to_admin[^"]*"' "$1" | head -1 | sed 's/href="//;s/"$//;s/&#038;/\&/g'; }
whoami_() { get "$1" "$U/wp-admin/profile.php" | grep -o 'id="user_login" value="[^"]*"' | sed 's/.*value="//;s/"//' || true; }

# ---------- single site ----------
SP="$(openssl rand -hex 12)"
JANE=$(wpq user create jane jane@example.test --role=subscriber --porcelain)
ED=$(wpq user create sam sam@example.test --role=editor --porcelain)
ADM2=$(wpq user create admin2 admin2@example.test --role=administrator --porcelain)
POW=$(wpq user create powered powered@example.test --role=subscriber --porcelain)
wpq user add-cap "$POW" user_id_test_power_cap >/dev/null   # a capability the admin doesn't have
J="$SB/jar-admin"; login "$J" admin "$AP"
get "$J" "$U/wp-admin/users.php" > "$SB/users.html"
[ "$(code "$J" "$U/wp-content/plugins/user-id/assets/admin.js")" = 200 ] || fail "assets/admin.js not served"
[ "$(code "$J" "$U/wp-content/plugins/user-id/assets/admin.css")" = 200 ] || fail "assets/admin.css not served"
pass "admin CSS and JS ship with the plugin"
[ -n "$(link_for "$SB/users.html" "$JANE")" ] && [ -n "$(link_for "$SB/users.html" "$ED")" ] || fail "no Login as User link for subscriber/editor"
[ -z "$(link_for "$SB/users.html" "$ADM2")" ] || fail "Login as User offered for an administrator"
[ -z "$(link_for "$SB/users.html" "$POW")" ] || fail "Login as User offered for a user with a capability the admin lacks"
pass "links: subscriber and editor yes; administrator and higher-capability user no"

# The rule itself, as admin: administrators and higher-capability users refused.
R=$(wpq eval "wp_set_current_user(1); \$i = new User_ID_Impersonation(); foreach (array($JANE,$ED,$ADM2,$POW) as \$id) echo (int) \$i->can_impersonate(get_userdata(\$id));")
[ "$R" = 1100 ] || fail "can_impersonate for jane,sam,admin2,powered = $R (want 1100)"
# A request with a nonce from another session is refused and changes nothing.
N=$(wpq eval "wp_set_current_user(1); echo wp_create_nonce('user_id_impersonate_$JANE');")
[ "$(code "$J" "$U/wp-admin/users.php?action=user_id_impersonate&user=$JANE&_wpnonce=$N")" = 403 ] || fail "foreign nonce not refused"
[ "$(whoami_ "$J")" = admin ] || fail "foreign-nonce request changed the user"
pass "can_impersonate rule holds; a foreign nonce is refused (403), still admin"

L=$(link_for "$SB/users.html" "$JANE")
[ "$(code "$J" "$L")" = 302 ] || fail "switch did not redirect"
[ "$(whoami_ "$J")" = jane ] || fail "not logged in as jane after switch"
get "$J" "$U/" > "$SB/front.html"
grep -q 'id="user-id-impersonation-banner"' "$SB/front.html" || fail "no impersonation banner on the front end"
get "$J" "$U/wp-admin/profile.php" > "$SB/prof.html"
grep -q 'Return to Admin Account' "$SB/prof.html" || fail "no Return to Admin link in wp-admin"
pass "logged in as jane, banner and Return link shown"
[ -z "$(wpq user meta get "$JANE" _user_id_impersonated_by)" ] || fail "legacy meta flag written"
RL=$(return_link "$SB/front.html"); [ -n "$RL" ] || fail "no return link"
[ "$(code "$J" "$RL")" = 302 ] || fail "return did not redirect"
[ "$(whoami_ "$J")" = admin ] || fail "not back to admin"
get "$J" "$U/" | grep -q 'user-id-impersonation-banner' && fail "banner still shown after return"
pass "Return to Admin: back as admin, banner gone"
# The old impersonation session is gone: replaying the return link must not work.
[ "$(code "$J" "$RL")" = 403 ] || fail "return link replay not refused"
pass "return link can't be replayed"
# Admin sessions revoked while impersonating (password reset, "log out everywhere"): no way back.
get "$J" "$U/wp-admin/users.php" > "$SB/users-b.html"
code "$J" "$(link_for "$SB/users-b.html" "$ED")" >/dev/null; [ "$(whoami_ "$J")" = sam ] || fail "switch to sam failed"
LIFE=$(wpq eval "\$m = 0; foreach ((array) get_user_meta($ED, 'session_tokens', true) as \$x) if (!empty(\$x['user_id_original_admin_id'])) \$m = \$x['expiration'] - \$x['login']; echo \$m;")
[ "$LIFE" -gt 0 ] && [ "$LIFE" -le 7200 ] || fail "impersonation session lifetime $LIFE s (want <= 2 h)"
pass "impersonation session lasts $LIFE s"
RL=$(return_link <(get "$J" "$U/"))
wpq eval "WP_Session_Tokens::get_instance(1)->destroy_all();" >/dev/null
[ "$(code "$J" "$RL")" = 403 ] || fail "return after admin sessions were revoked not refused"
W=$(whoami_ "$J"); [ -z "$W" ] || fail "after a refused return the browser is still logged in as '$W'"
pass "admin sessions revoked: Return refused and the impersonation session ends (logged out)"
login "$J" admin "$AP"
# Jane's own normal login never sees a return link.
JP="$(openssl rand -hex 12)"; wpq user update "$JANE" --user_pass="$JP" >/dev/null
JJ="$SB/jar-jane"; login "$JJ" jane "$JP"
get "$JJ" "$U/" | grep -q 'user_id_action=return_to_admin' && fail "jane's own login shows a return link"
pass "the impersonated user's own login shows no return link"

# ---------- upgrade cleanup of 2.0.1 leftovers ----------
wpq user meta update "$ED" _user_id_impersonated_by 1 >/dev/null
wpq eval "\$s = get_user_meta($ED, 'session_tokens', true); if (!is_array(\$s)) \$s = array(); \$s['junk'] = array('user_id_original_admin_id' => 1); update_user_meta($ED, 'session_tokens', \$s);" >/dev/null
wpq eval "\$s = get_user_meta($ED, 'session_tokens', true); if (!is_array(\$s)) \$s = array(); \$s['old'] = array('expiration' => time() + 3600, 'login' => time(), 'user_id_original_admin_id' => 1); update_user_meta($ED, 'session_tokens', \$s);" >/dev/null
wpq option update user_id_db_version 2.0.1 >/dev/null
wpq option delete user_id_legacy_cleanup_202 >/dev/null || true
code "$J" "$U/wp-admin/" >/dev/null
[ -z "$(wpq user meta get "$ED" _user_id_impersonated_by)" ] || fail "legacy meta flag not removed on upgrade"
wpq eval "\$s = get_user_meta($ED, 'session_tokens', true); exit( is_array(\$s) && isset(\$s['junk']) ? 1 : 0 );" || fail "junk session row not removed"
wpq eval "\$s = get_user_meta($ED, 'session_tokens', true); exit( isset(\$s['old']) && !isset(\$s['old']['user_id_original_admin_id']) ? 0 : 1 );" || fail "2.0.1 marker not removed from a valid session"
pass "upgrade from 2.0.1 removes the meta flag, expiration-less rows and 2.0.1 markers on valid sessions"

LOG="$SB/wordpress/wp-content/debug.log"
if [ -f "$LOG" ] && grep -E 'PHP (Notice|Warning|Deprecated|Fatal)' "$LOG" | grep -q -E 'plugins/user-id/|class-wp-session-tokens'; then
  grep -E 'PHP (Notice|Warning|Deprecated|Fatal)' "$LOG" | sort | uniq -c >&2; fail "PHP notices during single-site tests"; fi
pass "no PHP notices from the plugin or session tokens"

# ---------- multisite ----------
wpq core multisite-convert --title=Network >/dev/null
wpq site create --slug=siteb --title="Site B" --email=admin@example.test >/dev/null
SAP="$(openssl rand -hex 12)"
wpq user create siteadmin siteadmin@example.test --role=administrator --user_pass="$SAP" >/dev/null
V=$(wpq user create victim victim@example.test --role=subscriber --porcelain)
wpq user set-role "$V" administrator --url="localhost:$PORT/siteb" >/dev/null
JS="$SB/jar-siteadmin"; login "$JS" siteadmin "$SAP"
[ "$(code "$JS" "$U/siteb/wp-admin/options-general.php")" = 403 ] || fail "test setup: siteadmin already has site B"
get "$JS" "$U/wp-admin/users.php" > "$SB/ms-users.html"
grep -q 'user_id_impersonate' "$SB/ms-users.html" && fail "multisite: site admin is offered Login as User"
N=$(grep -o "user-id-copy-btn" "$SB/ms-users.html" | wc -l | tr -d ' '); [ "$N" -gt 0 ] || fail "multisite: users table not rendered"
[ "$(code "$JS" "$U/siteb/wp-admin/options-general.php")" = 403 ] || fail "multisite: site B reachable"
pass "multisite: site administrator gets no Login as User; site B still 403"
J="$SB/jar-super"; login "$J" admin "$AP"
get "$J" "$U/wp-admin/users.php" > "$SB/ms-users2.html"
L=$(link_for "$SB/ms-users2.html" "$JANE"); [ -n "$L" ] || fail "multisite: super admin has no link for jane"
code "$J" "$L" >/dev/null; [ "$(whoami_ "$J")" = jane ] || fail "multisite: super admin switch failed"
RL=$(return_link <(get "$J" "$U/")); code "$J" "$RL" >/dev/null; [ "$(whoami_ "$J")" = admin ] || fail "multisite: return failed"
pass "multisite: super admin switches to jane and returns"
echo "all passed"
