#!/usr/bin/env bash
# Update-Smoke-Test: spielt ein neues Release-ZIP über den ECHTEN Updater der
# Vorversion ein, so wie der Update-Knopf es tut.
#
#   scripts/update-smoke.sh <von.zip> <nach.zip> [ftp]
#
# Mit "ftp" wird nicht der Updater benutzt, sondern das ZIP wie nach einem
# manuellen FTP-Upload über die Installation entpackt; die offenen Migrationen
# muß dann der Admin im Browser (/schema-update) auslösen.
#
# Warum es das gibt: 1.2.1 lief durch 945 Tests und eine frische Installation
# und endete trotzdem bei jedem Nutzer, der von 1.2.0 aktualisierte, in 503 —
# der Updater migriert mit den alten, schon geladenen Klassen. Das sieht nur
# ein Lauf, der wirklich von der Vorversion aus aktualisiert.
#
# Exit 0 = Update sauber. Alles andere = nicht veröffentlichen.
set -euo pipefail

FROM_ZIP="$(realpath "$1")"
TO_ZIP="$(realpath "$2")"
HERE="$(cd "$(dirname "$0")" && pwd)"
RUNNER="$HERE/update-smoke-runner.php"
MODE="${3:-updater}"

WORK="$(mktemp -d "${TMPDIR:-/tmp}/schneespur-smoke.XXXXXX")"
trap 'rm -rf "$WORK"' EXIT
APP="$WORK/app"

TO_VERSION="$(unzip -p "$TO_ZIP" VERSION | tr -d '[:space:]')"
FROM_VERSION="$(unzip -p "$FROM_ZIP" VERSION | tr -d '[:space:]')"
echo "▸ Smoke: ${FROM_VERSION} → ${TO_VERSION}"

fail() { echo "  ✗ $*"; exit 1; }

# Zahl offener Migrationen; scheitert migrate:status, bricht der Smoke ab,
# statt still 0 zu melden.
pending_count() {
    local out
    out="$(cd "$APP" && php artisan migrate:status --no-interaction 2>&1)" \
        || { echo "  ✗ migrate:status gescheitert: $(echo "$out" | tail -3 | tr '\n' ' ')" >&2; exit 1; }
    echo "$out" | grep -c Pending || true
}

# ── Vorversion so aufsetzen, wie der Installer sie hinterläßt ──
unzip -q "$FROM_ZIP" -d "$APP"
touch "$APP/database/smoke.sqlite"
cat > "$APP/.env" <<EOF
APP_NAME=Schneespur
APP_ENV=production
APP_KEY=base64:$(head -c32 /dev/urandom | base64)
APP_DEBUG=false
APP_URL=http://localhost
APP_LOCALE=de
DB_CONNECTION=sqlite
DB_DATABASE=$APP/database/smoke.sqlite
SESSION_DRIVER=file
CACHE_STORE=file
QUEUE_CONNECTION=sync
LOG_CHANNEL=single
EOF
(cd "$APP" && php artisan migrate --force --no-interaction >/dev/null) || fail "Vorversion ließ sich nicht migrieren"
touch "$APP/storage/app/installed.lock"

# ── Update über den alten Updater ──
# OPcache an wie bei einem Webhoster: Die Kommandozeile hat es sonst aus, und
# genau das verbarg den 500er nach 1.2.0 → 1.2.2 — der alte Updater baute
# config:cache/route:cache im selben Prozeß aus den alten, gecachten
# PHP-Dateien. revalidate_freq hält die Dateien für die Laufzeit des Prozesses fest.
PHP_HOSTING=(php -d opcache.enable_cli=1 -d opcache.validate_timestamps=1 -d opcache.revalidate_freq=60)
if [[ "$MODE" == "ftp" ]]; then
    # FTP-Upload: alles überschreiben, auch storage/app/schneespur_update_state.json.
    unzip -o -q "$TO_ZIP" -d "$APP"
    # Gibt es neue Migrationen, muß die Middleware auf /schema-update umleiten.
    STATUS="$(php "$RUNNER" http "$APP" /login 2>&1 | tail -1)"
    FTP_PENDING="$(pending_count)" || exit 1
    if [[ "$FTP_PENDING" != "0" ]]; then
        [[ "$STATUS" == "302" ]] || fail "nach FTP-Upload liefert /login $STATUS statt 302 auf /schema-update"
        RES="$(php "$RUNNER" schema-update "$APP" 2>&1 | tail -2 | tr '\n' ' ')"
        echo "  POST /schema-update: $RES"
        [[ "$RES" == 302\ * && "$RES" == *"/admin"* && "$RES" != *"/schema-update"* ]] \
            || fail "POST /schema-update liefert $RES statt 302 in den Admin-Bereich"
    fi
else
    OUT="$("${PHP_HOSTING[@]}" "$RUNNER" update "$APP" "$TO_ZIP" "$TO_VERSION" 2>&1 || true)"
    echo "  $(echo "$OUT" | tail -1)"
    case "$OUT" in
        *STAGED*)
            OUT2="$("${PHP_HOSTING[@]}" "$RUNNER" finalize "$APP" 2>&1 || true)"
            echo "  $(echo "$OUT2" | tail -1)"
            [[ "$OUT2" == *"FINALIZE OK"* ]] || fail "Stufe 2 gescheitert"
            ;;
        *INSTALLED*) ;;
        *) fail "Update gescheitert" ;;
    esac
fi

# ── Ergebnis prüfen ──
[[ ! -e "$APP/storage/framework/down" ]] || fail "Wartungsmodus aktiv (jede Seite 503)"

PENDING="$(pending_count)" || exit 1
[[ "$PENDING" == "0" ]] || fail "$PENDING Migration(en) offen"

[[ "$(tr -d '[:space:]' < "$APP/VERSION")" == "$TO_VERSION" ]] || fail "VERSION ist nicht $TO_VERSION"
grep -q "\"current_version\": *\"$TO_VERSION\"" "$APP/storage/app/schneespur_update_state.json" \
    || fail "update_state steht nicht auf $TO_VERSION"

STATUS="$(php "$RUNNER" http "$APP" /login 2>&1 | tail -1)"
[[ "$STATUS" == "200" ]] || fail "GET /login liefert $STATUS"

# Eine angemeldete Seite, deren View Routen der NEUEN Version benutzt — ein
# veralteter Route-Cache fällt nur dort auf, /login ist dafür blind.
for ADMIN_PATH in /admin/settings/update /admin/dashboard /admin/customers /admin/jobs /driver; do
    STATUS="$(php "$RUNNER" http-admin "$APP" "$ADMIN_PATH" 2>&1 | tail -2 | tr '\n' ' ')"
    [[ "$STATUS" == 200* || "$STATUS" == 302* ]] || fail "GET $ADMIN_PATH (Admin) liefert $STATUS"
done

echo "  ✓ ${FROM_VERSION} → ${TO_VERSION} sauber (kein down, 0 offene Migrationen, /login 200, Admin-Seiten ok)"
