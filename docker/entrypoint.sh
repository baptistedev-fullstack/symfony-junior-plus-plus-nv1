#!/bin/sh
# Entrée du conteneur : contrôle les secrets de prod, prépare les clés JWT, puis passe la main à l'entrée
# d'origine de l'image FrankenPHP.
#
# En prod, APP_SECRET et JWT_PASSPHRASE doivent venir de l'environnement, jamais des valeurs de dev du dépôt :
# sinon, refus de démarrer (docker/verifier-secrets-prod.php), avant de créer des clés avec une phrase publique.
# Les clés ne sont jamais dans l'image. Au premier démarrage, lexik:jwt:generate-keypair les crée, chiffrées par
# JWT_PASSPHRASE ; --skip-if-exists garde celles qui existent (en dev, config/jwt/ est celui du projet, monté).
# Puis on vérifie que les deux fichiers existent : lexik:jwt:check-config répond OK même sans eux.
set -eu

cd /app

php docker/verifier-secrets-prod.php

php bin/console lexik:jwt:generate-keypair --skip-if-exists --no-interaction

php docker/verifier-cles-jwt.php

exec docker-php-entrypoint "$@"
