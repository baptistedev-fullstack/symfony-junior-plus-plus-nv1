# ATTENTION : image de formation (dev), pas une image de production.
# Elle contient les dépendances de développement et les valeurs de .env et de .env.dev (dont la phrase de passe JWT
# de développement) ; le mot de passe de la base est public. compose.yaml la lance en dev. tests/verifier-api.sh
# lance la même image en prod (APP_ENV=prod, APP_DEBUG=0, mode worker de FrankenPHP), pour vérifier
# l'authentification et les erreurs de l'API. L'image de production multi-étapes vient à un niveau suivant.
#
# Les clés JWT ne sont jamais dans l'image (.dockerignore exclut config/jwt/*.pem) : docker/entrypoint.sh les crée
# au démarrage du conteneur si elles manquent. En prod, il refuse de démarrer avec les secrets de dev du dépôt.
# Base épinglée par digest (l'index multi-architecture) : une étiquette peut être repoussée, et l'image publiée par
# le job publish serait alors construite sur une autre base que celle des contrôles. L'étiquette correspondante :
# dunglas/frankenphp:1.14.3-php8.5.14-trixie
FROM dunglas/frankenphp@sha256:844173728f930a0d5ce86a2b75255b32966b57842f2a302c63fa2c13db687ffb

LABEL org.opencontainers.image.description="Image de formation (dev), pas une image de production" \
      org.opencontainers.image.licenses="MIT"

# intl : messages de validation traduits. pdo_pgsql : pilote PostgreSQL. pcov : mesure de la couverture des tests.
RUN install-php-extensions @composer intl zip pdo_pgsql pcov

# En-têtes du noyau, venus de l'image de base : Debian en a corrigé les failles après sa construction. À retirer quand une
# base plus récente les contient.
RUN apt-get update \
    && apt-get install --yes --no-install-recommends --only-upgrade linux-libc-dev \
    && rm -rf /var/lib/apt/lists/*

# Un utilisateur sans privilège, selon la documentation de FrankenPHP (« Running as a Non-Root User ») : le droit
# d'écouter sur le port 80 donné au binaire, l'écriture dans les dossiers de Caddy et dans /app (COPY --chown ne
# change pas le propriétaire du dossier lui-même).
ARG USER=app
RUN useradd --create-home "$USER" \
    && setcap CAP_NET_BIND_SERVICE=+eip /usr/local/bin/frankenphp \
    && chown -R "$USER:$USER" /config/caddy /data/caddy \
    && install -d -o "$USER" -g "$USER" /app

# HTTP simple sur le port 80, pour n'importe quel nom de domaine : l'image est jointe directement, sans proxy.
ENV SERVER_NAME=:80

WORKDIR /app

# Le code appartient à l'utilisateur : var/ et config/jwt/ (clés créées au démarrage) sont à lui.
COPY --chown=$USER:$USER . /app

USER $USER

RUN composer install --no-interaction --prefer-dist

# Avant le serveur : les secrets de prod contrôlés, les clés JWT créées si elles manquent puis vérifiées, puis
# l'entrée d'origine de l'image.
ENTRYPOINT ["/app/docker/entrypoint.sh"]
CMD ["--config", "/etc/frankenphp/Caddyfile", "--adapter", "caddyfile"]
