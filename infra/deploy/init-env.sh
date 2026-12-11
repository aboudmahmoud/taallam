#!/bin/sh
# Writes infra/deploy/.env with new secrets for one server. Usage: sh init-env.sh school.example.com [operator phone]
set -eu
cd "$(dirname "$0")"
domain=${1:?usage: init-env.sh domain [operator phone, e.g. +201000000000]}
phone=${2:-}
[ ! -e .env ] || { echo ".env exists already. Its keys open the stored data: it is not replaced." >&2; exit 1; }
umask 077

hex() { openssl rand -hex 24; }
b64url() { openssl base64 -A | tr '+/' '-_' | tr -d '='; }

# An EC P-256 key as JSON: the private number and the two coordinates sit at fixed places in the DER form.
der=$(mktemp)
trap 'rm -f "$der"' EXIT
openssl ecparam -name prime256v1 -genkey -noout -outform DER > "$der"
part() { dd if="$der" bs=1 skip="$1" count=32 2>/dev/null | b64url; }
[ "$(wc -c < "$der" | tr -d ' ')" = 121 ] || { echo "openssl wrote the key in an unexpected form" >&2; exit 1; }
jwk="{\"kty\":\"EC\",\"crv\":\"P-256\",\"use\":\"sig\",\"alg\":\"ES256\",\"kid\":\"$(openssl rand -hex 8)\",\"d\":\"$(part 7)\",\"x\":\"$(part 57)\",\"y\":\"$(part 89)\"}"

cat > .env <<END
# Secrets of this server. Keep a copy in a safe place apart from the backups: without TAALLAM_FIELD_KEY the stored files
# and the encrypted fields of a restored backup cannot be read.
TAALLAM_DOMAIN=$domain
TAALLAM_DB_OWNER_PASSWORD=$(hex)
TAALLAM_DB_APP_PASSWORD=$(hex)
TAALLAM_FIELD_KEY=$(openssl rand -base64 32)
TAALLAM_JWT_JWK='$jwk'
# The first operator of the platform console, created on the first start.
TAALLAM_PLATFORM_OPERATOR_PHONE=$phone
# The public half of an age key (age1…). Until it is set, no backup is made.
TAALLAM_BACKUP_RECIPIENT=
TAALLAM_BACKUP_DAYS=14
# Memory of the API.
TAALLAM_API_HEAP=1g

# Off until set
TAALLAM_AI_API_KEY=
TAALLAM_JITSI_URL=
TAALLAM_ZOOM_ACCOUNT_ID=
TAALLAM_ZOOM_CLIENT_ID=
TAALLAM_ZOOM_CLIENT_SECRET=
TAALLAM_FINANCE_PAYMOB_SECRETKEY=
TAALLAM_FINANCE_PAYMOB_PUBLICKEY=
TAALLAM_FINANCE_PAYMOB_HMACSECRET=
TAALLAM_FINANCE_PAYMOB_CARDINTEGRATIONID=0
TAALLAM_FINANCE_PAYMOB_WALLETINTEGRATIONID=0
TAALLAM_FINANCE_FAWRY_MERCHANTCODE=
TAALLAM_FINANCE_FAWRY_SECUREKEY=
# 'log' writes sign-in codes to the server's log. Anybody who reads the log can then sign in as anyone: for a trial only.
TAALLAM_NOTIFICATION_SMS=
END
echo "Wrote $(pwd)/.env"
