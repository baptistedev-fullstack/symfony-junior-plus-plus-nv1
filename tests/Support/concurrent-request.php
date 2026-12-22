<?php

// Lancé par ConcurrentRequest : joue une requête à l'API dans ce processus, avec sa propre connexion à la base,
// puis écrit {"status": …, "body": …} sur la sortie standard. Arguments : méthode, chemin, corps JSON (ou vide),
// JWT (ou vide).

use App\Kernel;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpFoundation\Request;

require dirname(__DIR__, 2).'/vendor/autoload.php';

(new Dotenv())->bootEnv(dirname(__DIR__, 2).'/.env');

[, $method, $path, $json, $jwt] = $_SERVER['argv'];
$server = ['HTTP_ACCEPT' => 'application/json'];
if ('' !== $json) {
    $server['CONTENT_TYPE'] = 'application/json';
}
if ('' !== $jwt) {
    $server['HTTP_AUTHORIZATION'] = 'Bearer '.$jwt;
}

$kernel = new Kernel($_SERVER['APP_ENV'], (bool) $_SERVER['APP_DEBUG']);
$request = Request::create($path, $method, server: $server, content: '' === $json ? null : $json);
$response = $kernel->handle($request);
$kernel->terminate($request, $response);

echo json_encode([
    'status' => $response->getStatusCode(),
    'body' => json_decode((string) $response->getContent(), true),
], \JSON_THROW_ON_ERROR);
