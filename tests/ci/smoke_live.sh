#!/usr/bin/env bash
# Live-Prüfung nach dem Einspielen auf Hostinger.
#   1. wartet, bis /healthz.php den erwarteten Commit meldet (beweist: der neue Stand ist wirklich live)
#   2. ruft die öffentlichen Seiten auf (200, kein PHP-Fehlertext)
#   3. optional mit Demo-Zugang (DEMO_USER/DEMO_PASS): Login + wichtigste Seiten — nur LESEN, nichts ändern
# Aufruf: EXPECTED_COMMIT=<sha> [DEMO_USER=… DEMO_PASS=…] bash tests/ci/smoke_live.sh
set -uo pipefail

APP="${APP_URL:-https://app.therapano.de}"
EXPECTED="${EXPECTED_COMMIT:?EXPECTED_COMMIT fehlt}"
MAX_WAIT="${MAX_WAIT:-420}"
fail=0

echo "Warte auf Commit ${EXPECTED:0:7} unter $APP/healthz.php …"
waited=0
while :; do
  live=$(curl -fsS -m 15 "$APP/healthz.php?t=$(date +%s)" 2>/dev/null | sed -n 's/.*"commit":"\([0-9a-f]\{40\}\)".*/\1/p')
  if [ "$live" = "$EXPECTED" ]; then echo "✓ Live-Stand = ${EXPECTED:0:7} (nach ${waited}s)"; break; fi
  if [ "$waited" -ge "$MAX_WAIT" ]; then
    echo "✗ Nach ${MAX_WAIT}s läuft live noch ${live:-unbekannt} statt ${EXPECTED:0:7} — Einspielen hat nicht geklappt"; exit 1
  fi
  sleep 15; waited=$((waited + 15))
done

check_page() { # $1=URL $2=erwarteter Status $3=Cookie-Datei (optional)
  local url="$1" want="$2" jar="${3:-}" body status
  body=$(mktemp)
  if [ -n "$jar" ]; then status=$(curl -sS -m 30 -o "$body" -w '%{http_code}' -b "$jar" -c "$jar" "$url")
  else status=$(curl -sS -m 30 -o "$body" -w '%{http_code}' "$url"); fi
  if [ "$status" != "$want" ]; then echo "✗ $url → $status (erwartet $want)"; fail=1
  elif grep -qE 'Fatal error|Uncaught |Stack trace|SQLSTATE\[|Parse error' "$body"; then echo "✗ $url → PHP-Fehlertext auf der Seite"; fail=1
  else echo "✓ $url → $status"; fi
  rm -f "$body"
}

check_page "$APP/login" 200
check_page "https://portal.therapano.de/login" 200
check_page "https://therapano.de/" 200
check_page "$APP/datenschutz" 200

if [ -n "${DEMO_USER:-}" ] && [ -n "${DEMO_PASS:-}" ]; then
  jar=$(mktemp)
  csrf=$(curl -sS -m 30 -c "$jar" -b "$jar" "$APP/login" | sed -n 's/.*name="_csrf_token" value="\([^"]*\)".*/\1/p' | head -1)
  loc=$(curl -sS -m 30 -o /dev/null -w '%{redirect_url}' -c "$jar" -b "$jar" \
        --data-urlencode "_csrf_token=$csrf" --data-urlencode "email=$DEMO_USER" --data-urlencode "password=$DEMO_PASS" "$APP/login")
  if [[ "$loc" == *"/login"* ]] || [ -z "$loc" ]; then echo "✗ Demo-Login fehlgeschlagen (Weiterleitung: ${loc:-keine})"; fail=1
  else
    echo "✓ Demo-Login"
    for p in /dashboard /patienten /tierhalter /rechnungen /mahnwesen/erinnerungen /kalender /eingangsmeldungen /einstellungen /api/mahnwesen/alert; do
      check_page "$APP$p" 200 "$jar"
    done
  fi
  rm -f "$jar"
else
  echo "(Demo-Zugang nicht hinterlegt — Login-Prüfung übersprungen)"
fi

[ "$fail" -eq 0 ] && echo "Live-Prüfung bestanden" || echo "Live-Prüfung FEHLGESCHLAGEN"
exit "$fail"
