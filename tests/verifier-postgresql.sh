#!/usr/bin/env bash
# Usage : bash tests/verifier-postgresql.sh <adresse de l'API>
#
# Vérifie l'API réellement servie, avec sa vraie base PostgreSQL et un vrai client HTTP : connexion d'alice,
# catalogue, ajout d'un favori, rafraîchissement, puis dix rafraîchissements simultanés du même refresh token (un
# seul passe, les neuf autres reçoivent 401), déconnexion, et accord du mapping avec le schéma. Les tests PHPUnit
# couvrent le détail.
#
# Une seule connexion (celle d'alice), qui réussit : le limiteur de connexion (5 essais par minute pour un courriel
# depuis une IP, 25 par IP) n'est jamais atteint, même en relançant le script plusieurs fois de suite.
# Demande les données de démonstration (doctrine:fixtures:load) : le compte alice@example.com et le catalogue.
#
# Chaque contrôle est affiché. Le premier écart arrête le script (code 1) avec la valeur attendue et la valeur reçue.
# Un échec de curl ou de Docker est aussi un échec : le script ne peut pas réussir sans réponse.
#
# Il supprime à la fin, même après un échec, ce qu'il a créé : les favoris et les refresh tokens d'alice plus récents
# que son démarrage. Compatible bash 3.2 (macOS) et Ubuntu 24.04. Demande curl 7.71 ou plus (--retry-all-errors) et jq.
set -u

usage='Usage : bash tests/verifier-postgresql.sh http://localhost:8080'
api="${1:?$usage}"
api="${api%/}"
compte='alice@example.com'

# docker compose lit le compose.yaml du projet, d'où que le script soit lancé.
cd "$(dirname "$0")/.." || exit 1

dossier="$(mktemp -d)" || { echo "ÉCHEC : mktemp a échoué." >&2; exit 1; }
dernier_favori=''
dernier_jeton=''

echec() {
  echo "ÉCHEC : $1" >&2
  shift
  for ligne in "$@"; do
    echo "  $ligne" >&2
  done
  exit 1
}

# « < /dev/null » : sans lui, docker compose exec lirait l'entrée du script.
sql() {
  docker compose exec -T database psql -U "${POSTGRES_USER:-app}" -d "${POSTGRES_DB:-app}" -v ON_ERROR_STOP=1 -qtA -c "$1" < /dev/null
}

# Le code de sortie reste celui du script, sauf si le nettoyage échoue après un succès.
nettoyer() {
  code=$?
  trap '' INT TERM HUP
  trap - EXIT
  # Les curl lancés en arrière-plan ne doivent plus écrire pendant la suppression.
  wait
  if [ -n "$dernier_favori" ]; then
    sql "DELETE FROM favorite f USING \"user\" u WHERE u.id = f.owner_id AND u.email = '$compte' AND f.id > $dernier_favori;
         DELETE FROM refresh_tokens WHERE username = '$compte' AND id > $dernier_jeton" > /dev/null \
      || { echo "ÉCHEC : nettoyage incomplet, il reste des favoris ou des refresh tokens de $compte." >&2; [ "$code" -ne 0 ] || code=1; }
  fi
  rm -rf "$dossier"
  exit "$code"
}
trap nettoyer EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
trap 'exit 129' HUP

curl --silent --show-error --retry 10 --retry-delay 2 --retry-all-errors --max-time 10 -o /dev/null "$api/api/products" \
  || echec "$api ne répond pas."

# Ce qui existe avant le script : tout ce qui est plus récent est à lui, et sera supprimé.
dernier_favori="$(sql 'SELECT COALESCE(MAX(id), 0) FROM favorite')" || echec "la base n'a pas répondu."
dernier_jeton="$(sql 'SELECT COALESCE(MAX(id), 0) FROM refresh_tokens')" || echec "la base n'a pas répondu."

# requete <méthode> <chemin> [corps JSON] [JWT] -> statut dans $statut, en-têtes et corps dans $dossier.
# curl ne suit pas les redirections.
requete() {
  set -- "$1" "$2" "${3-}" "${4-}"
  options=()
  [ -z "$3" ] || options+=(-H 'Content-Type: application/json' --data-binary "$3")
  [ -z "$4" ] || options+=(-H "Authorization: Bearer $4")
  statut="$(curl --silent --show-error --max-time 30 -D "$dossier/entetes" -o "$dossier/corps" -w '%{http_code}' \
    -X "$1" ${options[@]+"${options[@]}"} "$api$2")" \
    || echec "curl a échoué (code $?) pour : $1 $2"
}

# Valeur d'un en-tête de la dernière réponse, sans retour chariot.
entete() {
  grep -i "^$1:" "$dossier/entetes" | head -n 1 | sed "s/^[^:]*: *//" | tr -d '\r'
}

# Champ du corps JSON de la dernière réponse (filtre jq).
champ() {
  jq -r "$1" "$dossier/corps" 2> /dev/null || echo "(corps illisible : $(head -c 200 "$dossier/corps"))"
}

verifier() {
  [ "$3" = "$2" ] || echec "$1" "attendu : $2" "reçu    : $3"
  echo "OK : $1 -> $2"
}

verifier_sql() {
  recu="$(sql "$3")" || echec "$1" "la base n'a pas répondu"
  verifier "$1" "$2" "$recu"
}

echo "== Connexion =="
requete POST /api/auth/login "{\"email\":\"$compte\",\"password\":\"motdepasse\"}"
verifier "connexion d'alice" 200 "$statut"
jwt="$(champ .token)"
refresh="$(champ .refresh_token)"
verifier "réponse de connexion : token, refresh_token, refresh_token_expiration" "true true true" \
  "$(champ '[(.token | type == "string"), (.refresh_token | type == "string"), (.refresh_token_expiration | type == "number")] | map(tostring) | join(" ")')"

echo "== Catalogue et favori =="
requete GET '/api/products?itemsPerPage=2'
verifier "catalogue" 200 "$statut"
verifier "catalogue : 12 produits de démonstration" 12 "$(champ .totalItems)"
produit="$(champ '.member[0]["@id"]')"
requete POST /api/favorites "{\"product\":\"$produit\"}" "$jwt"
verifier "ajout d'un favori" 201 "$statut"
verifier "produit du favori" "$produit" "$(champ .product)"
favori="$(champ .id)"
verifier_sql "favori en base, au nom d'alice" 1 \
  "SELECT count(*) FROM favorite f JOIN \"user\" u ON u.id = f.owner_id WHERE f.id = $favori AND u.email = '$compte'"

echo "== Rafraîchissement =="
requete POST /api/auth/refresh "{\"refresh_token\":\"$refresh\"}"
verifier "rafraîchissement" 200 "$statut"
jwt="$(champ .token)"
refresh="$(champ .refresh_token)"
requete GET /api/me '' "$jwt"
verifier "GET /api/me avec le nouveau JWT" "200 $compte" "$statut $(champ .email)"

echo "== Dix rafraîchissements simultanés du même refresh token =="
for n in 1 2 3 4 5 6 7 8 9 10; do
  curl --silent --show-error --max-time 30 -D "$dossier/course-$n.entetes" -o "$dossier/course-$n.json" -w '%{http_code}\n' -X POST \
    -H 'Content-Type: application/json' --data-binary "{\"refresh_token\":\"$refresh\"}" \
    "$api/api/auth/refresh" > "$dossier/course-$n.statut" 2> "$dossier/course-$n.erreur" &
done
wait
statuts="$(cat "$dossier"/course-*.statut | sort | uniq -c | awk '{print $2 " x" $1}' | paste -sd ' ' -)"
verifier "statuts des dix rafraîchissements" "200 x1 401 x9" "$statuts"
# Chaque refus compte, un par un : statut 401, Content-Type application/problem+json et detail attendu. Une 401 au
# format par défaut de Gesdinet (application/json {"code","message"}) ou un corps illisible ne compte pas.
refus=0
for n in 1 2 3 4 5 6 7 8 9 10; do
  type="$(grep -i '^content-type:' "$dossier/course-$n.entetes" 2> /dev/null | head -n 1 | sed 's/^[^:]*: *//' | cut -d ';' -f 1 | tr -d '\r')"
  detail="$(jq -r '.detail' "$dossier/course-$n.json" 2> /dev/null)"
  if [ "$(cat "$dossier/course-$n.statut")" = 401 ] && [ "$type" = application/problem+json ] \
    && [ "$detail" = 'Jeton de rafraîchissement invalide.' ]; then
    refus=$((refus + 1))
  fi
done
verifier "refus en application/problem+json, detail « Jeton de rafraîchissement invalide. »" 9 "$refus"
gagnant="$(grep -l '^200$' "$dossier"/course-*.statut)"
refresh="$(jq -r .refresh_token "${gagnant%.statut}.json")"
jwt="$(jq -r .token "${gagnant%.statut}.json")"

echo "== Déconnexion =="
requete POST /api/auth/logout "{\"refresh_token\":\"$refresh\"}" "$jwt"
verifier "déconnexion" 204 "$statut"
verifier_sql "refresh tokens d'alice restants, créés par ce script" 0 \
  "SELECT count(*) FROM refresh_tokens WHERE username = '$compte' AND id > $dernier_jeton"

echo "== Schéma de la base =="
docker compose exec -T app php bin/console doctrine:schema:validate > "$dossier/schema" 2>&1 < /dev/null \
  || echec "doctrine:schema:validate a échoué." "$(cat "$dossier/schema")"
echo "OK : le mapping et le schéma de PostgreSQL s'accordent"

echo "OK : tous les contrôles de l'API passent."
