#!/bin/sh
# Checks a running installation from outside. Usage: sh smoke-test.sh https://school.example.com
set -eu
site=${1:?usage: smoke-test.sh https://domain}
insecure=${2:-}
get() { curl -sS ${insecure:+--insecure} --max-time 20 "$@"; }
ok() { echo "ok   $1"; }
fail() { echo "FAIL $1" >&2; exit 1; }

i=0
until get -f -o /dev/null "$site/api/v1/public/sign-in-mode" 2>/dev/null; do
  i=$((i + 1)); [ $i -lt 60 ] || fail "the API did not answer within five minutes"
  sleep 5
done
mode=$(get "$site/api/v1/public/sign-in-mode")
case "$mode" in *PRODUCTION*) ok "production mode" ;; *) fail "not in production mode: $mode" ;; esac
case "$mode" in *phone*|*tenantCode*) fail "the sign-in page offers accounts: $mode" ;; *) ok "no accounts offered" ;; esac
get -f "$site/" | grep -q 'id="root"' && ok "the web app" || fail "the web app is missing"
get -f "$site/students" | grep -q 'id="root"' && ok "addresses inside the app" || fail "an address inside the app is not served"
[ "$(get -o /dev/null -w '%{http_code}' "$site/assets/missing.js")" = 404 ] && ok "a missing file is missing" || fail "a missing file answers as a page"
get -f "$site/.well-known/jwks.json" | grep -q '"kty":"EC"' && ok "the public signing key" || fail "no signing key"
get "$site/.well-known/jwks.json" | grep -q '"d"' && fail "the private signing key is public" || ok "the private key stays private"
get "$site/actuator/prometheus" | grep -q 'jvm_' && fail "the management address is public" || ok "the management address is closed"
[ "$(get -o /dev/null -w '%{http_code}' "$site/api/v1/auth/me")" = 401 ] && ok "data needs a sign-in" || fail "/auth/me answered without a sign-in"
get -I "$site/" | grep -qi '^strict-transport-security' && ok "HSTS" || fail "no HSTS header"
get -I "$site/" | grep -qi '^content-security-policy' && ok "content security policy" || fail "no content security policy"
plain=$(curl -sS -o /dev/null -w '%{http_code}' "http://${site#https://}/")
case "$plain" in 30*) ok "http goes to https" ;; *) fail "http answered $plain" ;; esac
