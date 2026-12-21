<?php

// Usage (dans le conteneur, depuis /app) : php docker/verifier-cles-jwt.php
//
// Code 0 si les deux clés JWT existent et ne sont pas vides, code 1 sinon. lexik:jwt:check-config ne le vérifie
// pas : il répond OK même sans fichiers .pem. Les chemins sont ceux que Symfony lit (.env, .env.local, variables
// du conteneur), pas une copie ici.

require dirname(__DIR__).'/vendor/autoload.php';

(new Symfony\Component\Dotenv\Dotenv())->bootEnv(dirname(__DIR__).'/.env');

foreach (['JWT_SECRET_KEY', 'JWT_PUBLIC_KEY'] as $nom) {
    $fichier = str_replace('%kernel.project_dir%', dirname(__DIR__), (string) ($_SERVER[$nom] ?? ''));
    if ('' === $fichier || !is_file($fichier) || 0 === filesize($fichier)) {
        fwrite(\STDERR, "ÉCHEC : la clé JWT $nom ($fichier) est absente ou vide.\n");

        exit(1);
    }
}

echo "OK : clés JWT présentes.\n";
