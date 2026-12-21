#!/bin/sh
# Entrée du conteneur : prépare les clés JWT, puis passe la main à l'entrée d'origine de l'image FrankenPHP.
#
# Les clés ne sont jamais dans l'image. Au premier démarrage, lexik:jwt:generate-keypair les crée, chiffrées par
# JWT_PASSPHRASE ; --skip-if-exists garde celles qui existent (en dev, config/jwt/ est celui du projet, monté).
# Puis on vérifie que les deux fichiers existent : lexik:jwt:check-config répond OK même sans eux.
set -eu

cd /app

php bin/console lexik:jwt:generate-keypair --skip-if-exists --no-interaction

php docker/verifier-cles-jwt.php

exec docker-php-entrypoint "$@"
