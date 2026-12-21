<?php

// Usage (dans le conteneur, depuis /app) : php docker/verifier-secrets-prod.php
//
// En prod (APP_ENV=prod, sans tenir compte de la casse ni des espaces autour), code 1 si APP_SECRET ou JWT_PASSPHRASE est vide, ou égal à une valeur écrite dans les
// fichiers .env commités du dépôt (.env, .env.dev, .env.test) : ces valeurs de développement sont publiques. Hors
// prod, code 0 sans rien vérifier. Les valeurs contrôlées sont celles que Symfony lira (variables du conteneur,
// puis .env.local, puis .env).

use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__).'/vendor/autoload.php';

$projet = dirname(__DIR__);
$dotenv = new Dotenv();
$dotenv->bootEnv($projet.'/.env');

$environnement = $_SERVER['APP_ENV'] ?? '';
if (!is_string($environnement) || 'prod' !== strtolower(trim($environnement))) {
    exit(0);
}

$publiques = [];
foreach (['.env', '.env.dev', '.env.test'] as $fichier) {
    if (is_file($projet.'/'.$fichier)) {
        $publiques[] = $dotenv->parse((string) file_get_contents($projet.'/'.$fichier), $fichier);
    }
}

$refus = [];
foreach (['APP_SECRET', 'JWT_PASSPHRASE'] as $nom) {
    $valeur = $_SERVER[$nom] ?? '';
    if (!is_string($valeur) || '' === $valeur) {
        $refus[] = "$nom est vide";
    } elseif (in_array($valeur, array_column($publiques, $nom), true)) {
        $refus[] = "$nom vaut la valeur de développement du dépôt";
    }
}

if ([] !== $refus) {
    fwrite(\STDERR, 'ÉCHEC : démarrage en prod refusé : '.implode(' ; ', $refus).". Passez des valeurs secrètes par l'environnement du conteneur.\n");

    exit(1);
}
