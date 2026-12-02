#!/usr/bin/env bash
# Surveillance des applications Next.js de la production (pm2 de l'utilisateur pssfp).
#
# Lancée chaque minute par la crontab de pssfp. Relance une application :
#   - laissée « errored » ou « stopped » par pm2 (incident du 25/11/2026 : un
#     redémarrage pour dépassement de mémoire a échoué, pssfp.org est resté
#     en 502 pendant cinq jours) ;
#   - ou qui ne répond plus sur son port pendant 3 contrôles d'affilée.
#
# Pour suspendre la surveillance (maintenance) : touch ~pssfp/.surveillance-pause
# Journal : /var/log/pssfp/surveillance.log
set -u
export PATH="${PATH:+$PATH:}/usr/local/bin:/usr/bin:/bin"

readonly APPLICATIONS="pssfp-frontend:6001 pssfp-library:6002 pssfp-candidature:6003"
readonly JOURNAL="${SURVEILLANCE_JOURNAL:-/var/log/pssfp/surveillance.log}"
readonly ETAT="$HOME/.surveillance"
readonly PAUSE="$HOME/.surveillance-pause"
readonly CONTROLES_AVANT_RELANCE=3

[ -e "$PAUSE" ] && exit 0
mkdir -p "$ETAT"

noter() { echo "$(date '+%Y-%m-%dT%H:%M:%S%z') $*" >> "$JOURNAL"; }

relancer() {
  local app=$1 motif=$2
  noter "$app : $motif, relance"
  pm2 restart "$app" > /dev/null 2>&1 || noter "$app : échec de la relance"
  rm -f "$ETAT/$app"
}

if ! statuts=$(pm2 jlist 2> /dev/null | python3 -c '
import json, sys
for p in json.load(sys.stdin):
    print(p["name"], p["pm2_env"]["status"])
'); then
  noter "pm2 illisible"
  exit 1
fi

for entree in $APPLICATIONS; do
  app=${entree%%:*}
  port=${entree##*:}
  statut=$(awk -v a="$app" '$1 == a { print $2 }' <<< "$statuts")

  case "$statut" in
    "") continue ;; # application absente de pm2 : rien à surveiller
    errored | stopped)
      relancer "$app" "état $statut"
      continue
      ;;
    online) ;;
    *) continue ;; # launching, stopping… : transition en cours
  esac

  code=$(curl -s -o /dev/null -m 10 -w '%{http_code}' "http://127.0.0.1:$port/" || true)
  if [ "$code" != "000" ]; then
    rm -f "$ETAT/$app"
    continue
  fi

  echecs=$(($(cat "$ETAT/$app" 2> /dev/null || echo 0) + 1))
  echo "$echecs" > "$ETAT/$app"
  if [ "$echecs" -ge "$CONTROLES_AVANT_RELANCE" ]; then
    relancer "$app" "aucune réponse sur le port $port ($echecs contrôles)"
  fi
done
