#!/usr/bin/env bash
# Usage : bash tests/verifier-api.sh
#
# La preuve du niveau, en prod : le cycle des jetons et les erreurs de l'API sur le vrai serveur. Les tests PHPUnit
# tournent avec un noyau en debug, ou un noyau de prod sans serveur HTTP ; ici, c'est l'image telle qu'elle est
# construite, servie par FrankenPHP.
#
# Il lance l'image du service app (docker compose up app doit avoir tourné) dans un conteneur jetable, avec
# APP_ENV=prod, APP_DEBUG=0 et FrankenPHP en mode worker (un seul worker), sur 127.0.0.1:8081, branché sur la base
# du service database, avec un APP_SECRET et une JWT_PASSPHRASE aléatoires. Sans montage du projet : l'image ne
# contient aucune clé JWT (vérifié avant le démarrage), le conteneur crée les siennes, sous l'utilisateur sans
# privilège de l'image. Avant, un premier conteneur de prod lancé avec la phrase de passe de dev du dépôt doit
# refuser de démarrer. Puis, par curl : connexion de bob, rafraîchissement, réutilisation du premier refresh
# token (401), une 403, une 404, une 405 et une 422, déconnexion (204), l'ancien JWT refusé (401), et le contrat
# OpenAPI. Chaque erreur est en application/problem+json, avec son statut et son detail, sans trace ni class.
#
# Une seule connexion (celle de bob), qui réussit, dans un conteneur neuf : le limiteur de connexion n'est jamais
# atteint. Demande les données de démonstration (doctrine:fixtures:load) : le compte bob@example.com et le catalogue.
#
# Chaque contrôle est affiché. Le premier écart arrête le script (code 1) avec la valeur attendue et la valeur reçue.
# Il supprime à la fin, même après un échec, le conteneur, et les refresh tokens de bob plus récents que son
# démarrage. Compatible bash 3.2 (macOS) et Ubuntu 24.04. Demande curl 7.71 ou plus et jq.
set -u

api='http://127.0.0.1:8081'
compte='bob@example.com'

# docker compose lit le compose.yaml du projet, d'où que le script soit lancé.
cd "$(dirname "$0")/.." || exit 1

dossier="$(mktemp -d)" || { echo "ÉCHEC : mktemp a échoué." >&2; exit 1; }
conteneur=''
dernier_jeton=''

echec() {
  echo "ÉCHEC : $1" >&2
  shift
  for ligne in "$@"; do
    echo "  $ligne" >&2
  done
  exit 1
}

verifier() {
  [ "$3" = "$2" ] || echec "$1" "attendu : $2" "reçu    : $3"
  echo "OK : $1 -> $2"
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
  [ -z "${refus:-}" ] || docker rm -f -v "$refus" > /dev/null 2>&1
  if [ -n "$conteneur" ]; then
    # Après un échec, les journaux du serveur en prod aident à comprendre (ils ne contiennent aucun jeton).
    [ "$code" -eq 0 ] || { echo "--- journaux de $conteneur" >&2; docker logs --tail 40 "$conteneur" >&2 2>&1; }
    docker rm -f -v "$conteneur" > /dev/null || { echo "ÉCHEC : le conteneur $conteneur n'a pas pu être supprimé." >&2; [ "$code" -ne 0 ] || code=1; }
  fi
  if [ -n "$dernier_jeton" ]; then
    sql "DELETE FROM refresh_tokens WHERE username = '$compte' AND id > $dernier_jeton" > /dev/null \
      || { echo "ÉCHEC : nettoyage incomplet, il reste des refresh tokens de $compte." >&2; [ "$code" -ne 0 ] || code=1; }
  fi
  rm -rf "$dossier"
  exit "$code"
}
trap nettoyer EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
trap 'exit 129' HUP

echo "== Démarrage de l'API en prod sur $api =="
app="$(docker compose ps -q app)"
[ -n "$app" ] || echec "le service app ne tourne pas : lancez d'abord docker compose up -d --wait."
image="$(docker inspect --format '{{.Config.Image}}' "$app")" || echec "l'image du service app est introuvable."
reseau="$(docker inspect --format '{{range $nom, $r := .NetworkSettings.Networks}}{{$nom}} {{end}}' "$app" | cut -d ' ' -f 1)"
# La même base que le service app : on reprend son adresse plutôt que de la recopier ici. Sa phrase de passe JWT
# est celle de dev (.env) : elle sert seulement à prouver que la prod la refuse.
environnement="$(docker inspect --format '{{range .Config.Env}}{{println .}}{{end}}' "$app")"
base="$(printf '%s\n' "$environnement" | sed -n 's/^DATABASE_URL=//p')"
phrase_dev="$(printf '%s\n' "$environnement" | sed -n 's/^JWT_PASSPHRASE=//p')"
[ -n "$base" ] || echec "DATABASE_URL est absente du service app."
[ -n "$phrase_dev" ] || echec "JWT_PASSPHRASE est absente du service app."

# L'image elle-même, sans passer par l'entrée qui crée les clés : aucune clé JWT ne doit y être.
cles="$(docker run --rm --entrypoint sh "$image" -c 'find /app -name "*.pem" | sort | paste -sd " " -')" \
  || echec "l'image $image n'a pas pu être inspectée."
verifier_cles() {
  [ -z "$cles" ] || echec "l'image contient des clés" "attendu : aucun fichier .pem" "reçu    : $cles"
  echo "OK : aucune clé .pem dans l'image $image"
}
verifier_cles

aleatoire() {
  od -An -N16 -tx1 /dev/urandom | tr -d ' \n'
}

# La prod refuse de démarrer avec la phrase de passe de dev du dépôt (docker/verifier-secrets-prod.php) : le
# conteneur doit s'arrêter seul, en erreur, avec le message. 30 secondes au plus, puis il est supprimé.
refus="$(docker inspect --format '{{.Name}}' "$app" | tr -d '/')-refus"
docker rm -f -v "$refus" > /dev/null 2>&1
docker run --detach --name "$refus" --network "$reseau" --env APP_ENV=prod --env APP_DEBUG=0 --env "APP_SECRET=$(aleatoire)" \
  --env "DATABASE_URL=$base" --env "JWT_PASSPHRASE=$phrase_dev" "$image" > /dev/null || echec "le conteneur du refus n'a pas été lancé."
for _ in $(seq 1 30); do
  [ "$(docker inspect --format '{{.State.Running}}' "$refus")" = false ] && break
  sleep 1
done
etat="$(docker inspect --format '{{.State.Running}} {{.State.ExitCode}}' "$refus")"
journal="$(docker logs "$refus" 2>&1)"
docker rm -f -v "$refus" > /dev/null
verifier "prod avec la phrase de passe de dev : arrêt en erreur" "false 1" "$etat"
case "$journal" in
  *'JWT_PASSPHRASE vaut la valeur de développement du dépôt'*) echo "OK : prod avec la phrase de passe de dev : message de refus" ;;
  *) echec "prod avec la phrase de passe de dev : message de refus" "attendu : JWT_PASSPHRASE vaut la valeur de développement du dépôt" "reçu    : $journal" ;;
esac

dernier_jeton="$(sql 'SELECT COALESCE(MAX(id), 0) FROM refresh_tokens')" || echec "la base n'a pas répondu."

# Nom fixe : un conteneur laissé par un lancement interrompu est remplacé, et le port 8081 libéré.
nom="$(docker inspect --format '{{.Name}}' "$app" | tr -d '/')-prod"
docker rm -f -v "$nom" > /dev/null 2>&1
conteneur="$(docker run --detach --name "$nom" --network "$reseau" --publish 127.0.0.1:8081:80 \
  --env APP_ENV=prod --env APP_DEBUG=0 --env "APP_SECRET=$(aleatoire)" \
  --env "DATABASE_URL=$base" --env "JWT_PASSPHRASE=$(aleatoire)" \
  --env 'FRANKENPHP_CONFIG=worker ./public/index.php 1' \
  "$image")" || echec "le conteneur de prod n'a pas démarré."
conteneur="$nom"

# Le temps que les clés soient créées et que le worker démarre : les premiers essais échouent, sans rien afficher.
curl --silent --retry 20 --retry-delay 2 --retry-all-errors --max-time 10 -o /dev/null "$api/api/products" \
  || echec "$api ne répond pas."

verifier "utilisateur du serveur, sans privilège" "app" "$(docker exec "$conteneur" id -un)"
verifier "clés JWT créées au démarrage par le conteneur" "/app/config/jwt/private.pem /app/config/jwt/public.pem" \
  "$(docker exec "$conteneur" sh -c 'find /app -name "*.pem" | sort | paste -sd " " -')"

# requete <méthode> <chemin> [corps JSON] [JWT] -> statut dans $statut, en-têtes et corps dans $dossier.
requete() {
  set -- "$1" "$2" "${3-}" "${4-}"
  options=()
  [ -z "$3" ] || options+=(-H 'Content-Type: application/json' --data-binary "$3")
  [ -z "$4" ] || options+=(-H "Authorization: Bearer $4")
  statut="$(curl --silent --show-error --max-time 30 -D "$dossier/entetes" -o "$dossier/corps" -w '%{http_code}' \
    -X "$1" ${options[@]+"${options[@]}"} "$api$2")" \
    || echec "curl a échoué (code $?) pour : $1 $2"
}

entete() {
  grep -i "^$1:" "$dossier/entetes" | head -n 1 | sed "s/^[^:]*: *//" | tr -d '\r'
}

champ() {
  jq -r "$1" "$dossier/corps" 2> /dev/null || echo "(corps illisible : $(head -c 200 "$dossier/corps"))"
}

# probleme <libellé> <statut> <detail> : la dernière réponse est un problème complet, sans débogage.
probleme() {
  verifier "$1 : statut" "$2" "$statut"
  verifier "$1 : Content-Type" application/problem+json "$(entete content-type | cut -d ';' -f 1)"
  verifier "$1 : status du corps" "$2" "$(champ .status)"
  verifier "$1 : title présent" true "$(champ '.title | type == "string" and length > 0')"
  verifier "$1 : detail" "$3" "$(champ .detail)"
  verifier "$1 : ni trace ni class" "false false" "$(champ '[has("trace"), has("class")] | map(tostring) | join(" ")')"
}

echo "== Connexion et rafraîchissement =="
requete POST /api/auth/login "{\"email\":\"$compte\",\"password\":\"motdepasse\"}"
verifier "connexion de bob" 200 "$statut"
premier_refresh="$(champ .refresh_token)"
requete POST /api/auth/refresh "{\"refresh_token\":\"$premier_refresh\"}"
verifier "rafraîchissement" 200 "$statut"
jwt="$(champ .token)"
refresh="$(champ .refresh_token)"
verifier "nouveau refresh token, différent du premier" true "$([ -n "$refresh" ] && [ "$refresh" != "$premier_refresh" ] && echo true || echo false)"
requete GET /api/me '' "$jwt"
verifier "GET /api/me avec le nouveau JWT" "200 $compte" "$statut $(champ .email)"

echo "== Réutilisation du premier refresh token =="
requete POST /api/auth/refresh "{\"refresh_token\":\"$premier_refresh\"}"
probleme "refresh token déjà utilisé" 401 'Jeton de rafraîchissement invalide.'
verifier "401 : WWW-Authenticate" Bearer "$(entete www-authenticate)"

echo "== 403, 404, 405, 422 =="
requete POST /api/products '{"name":"Interdit","priceCents":100,"stock":1,"category":"/api/categories/1"}' "$jwt"
probleme "écriture du catalogue sans ROLE_ADMIN" 403 'Accès refusé.'
requete GET /api/products/123456789
probleme "produit inconnu" 404 'Not Found'
requete GET /api/auth/logout
probleme "GET sur la déconnexion" 405 'No route found for "GET http://127.0.0.1:8081/api/auth/logout": Method Not Allowed (Allow: POST)'
verifier "405 : en-tête Allow" POST "$(entete allow)"
requete POST /api/favorites '{"product":"/api/products/123456789"}' "$jwt"
probleme "favori d'un produit inexistant" 422 'product: This value should be of type Product.'
verifier "422 : violation sur product" product "$(champ '.violations[0].propertyPath')"

echo "== Déconnexion =="
requete POST /api/auth/logout "{\"refresh_token\":\"$refresh\"}" "$jwt"
verifier "déconnexion" 204 "$statut"
requete GET /api/me '' "$jwt"
probleme "ancien JWT après la déconnexion" 401 "Jeton d'accès invalide."

echo "== Contrat OpenAPI =="
requete GET /api/docs.jsonopenapi
verifier "GET /api/docs.jsonopenapi" 200 "$statut"
verifier "chemins d'authentification dans le contrat" "true true true" \
  "$(champ '[.paths | has("/api/auth/login"), has("/api/auth/refresh"), has("/api/auth/logout")] | map(tostring) | join(" ")')"

echo "OK : l'authentification et les erreurs de l'API sont conformes en prod."
