# ATTENTION : image de développement, à ne jamais mettre en ligne telle quelle.
# Elle contient les dépendances de développement et les valeurs de .env et de .env.dev (dont la phrase de passe JWT
# de développement), et elle tourne en root ; le mot de passe de la base est public. compose.yaml la lance en dev.
# tests/verifier-api.sh lance la même image en prod (APP_ENV=prod, APP_DEBUG=0, mode worker de FrankenPHP), pour
# vérifier l'authentification et les erreurs de l'API. L'image de production multi-étapes vient à un niveau suivant.
#
# Les clés JWT ne sont jamais dans l'image (.dockerignore exclut config/jwt/*.pem) : docker/entrypoint.sh les crée
# au démarrage du conteneur si elles manquent.
FROM dunglas/frankenphp:1.13.5-php8.5.12-trixie

# intl : messages de validation traduits. pdo_pgsql : pilote PostgreSQL. pcov : mesure de la couverture des tests.
RUN install-php-extensions @composer intl zip pdo_pgsql pcov

# HTTP simple sur le port 80, pour n'importe quel nom de domaine : l'image est jointe directement, sans proxy.
ENV SERVER_NAME=:80

WORKDIR /app

COPY . /app

RUN composer install --no-interaction --prefer-dist

# Avant le serveur : les clés JWT (créées si elles manquent, puis vérifiées), puis l'entrée d'origine de l'image.
ENTRYPOINT ["/app/docker/entrypoint.sh"]
CMD ["--config", "/etc/frankenphp/Caddyfile", "--adapter", "caddyfile"]
