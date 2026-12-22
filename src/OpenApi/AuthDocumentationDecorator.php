<?php

namespace App\OpenApi;

use ApiPlatform\OpenApi\Factory\OpenApiFactoryInterface;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\PathItem;
use ApiPlatform\OpenApi\Model\RequestBody;
use ApiPlatform\OpenApi\Model\Response;
use ApiPlatform\OpenApi\OpenApi;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;

/**
 * Complète la documentation OpenAPI générée. Lexik documente POST /api/auth/login et Gesdinet POST /api/auth/refresh,
 * mais personne ne documente la déconnexion (une route sans contrôleur, servie par le pare-feu) ni GET /api/me
 * (un contrôleur Symfony, hors des ressources API Platform) : ce décorateur les ajoute, avec les 401 en problem+json.
 */
// Priorité −50 : à l'extérieur des décorateurs de Lexik (0, qui ajoute la connexion) et de Gesdinet (−25), pour
// trouver l'opération de connexion déjà en place.
#[AsDecorator(decorates: 'api_platform.openapi.factory', priority: -50)]
final readonly class AuthDocumentationDecorator implements OpenApiFactoryInterface
{
    private const string TAG = 'Login Check';

    public function __construct(#[AutowireDecorated] private OpenApiFactoryInterface $decorated)
    {
    }

    /**
     * @param array<string, mixed> $context
     */
    public function __invoke(array $context = []): OpenApi
    {
        $openApi = ($this->decorated)($context);
        $paths = $openApi->getPaths();

        $login = $paths->getPath('/api/auth/login');
        $loginPost = $login?->getPost();
        if (null !== $login && null !== $loginPost) {
            $paths->addPath('/api/auth/login', $login->withPost(
                $loginPost
                    ->addResponse(self::problem('Identifiants invalides (même réponse pour un compte inconnu).'), 401)
                    ->addResponse(self::problem('Trop de tentatives de connexion (5 par minute pour un courriel et une adresse IP).'), 429),
            ));
        }

        $paths->addPath('/api/auth/logout', (new PathItem())->withPost(new Operation(
            operationId: 'api_auth_logout',
            tags: [self::TAG],
            responses: [
                '204' => new Response('Refresh token révoqué (ou déjà invalide) ; le JWT envoyé dans Authorization est bloqué jusqu\'à son expiration.'),
                '400' => self::problem('Jeton de rafraîchissement manquant.'),
            ],
            summary: 'Déconnecte la session du refresh token donné.',
            description: 'Révoque le refresh token du corps. Envoyer aussi le JWT d\'accès dans l\'en-tête Authorization pour qu\'il soit refusé dès maintenant, et non à son expiration.',
            requestBody: new RequestBody(
                description: 'Le refresh token à révoquer',
                content: new \ArrayObject(['application/json' => ['schema' => [
                    'type' => 'object',
                    'properties' => ['refresh_token' => ['type' => 'string']],
                    'required' => ['refresh_token'],
                ]]]),
                required: true,
            ),
        )));

        $paths->addPath('/api/me', (new PathItem())->withGet(new Operation(
            operationId: 'api_me',
            tags: [self::TAG],
            responses: [
                '200' => new Response('Le compte connecté', new \ArrayObject(['application/json' => ['schema' => [
                    'type' => 'object',
                    'properties' => [
                        'email' => ['type' => 'string'],
                        'roles' => ['type' => 'array', 'items' => ['type' => 'string']],
                    ],
                    'required' => ['email', 'roles'],
                ]]])),
                '401' => self::problem('Jeton d\'accès requis, invalide ou expiré.'),
            ],
            summary: 'Le compte connecté.',
            description: 'Courriel et rôles du compte, relus en base à chaque requête : un changement de rôle compte dès la requête suivante.',
            security: [['JWT' => []]],
        )));

        return $openApi;
    }

    private static function problem(string $description): Response
    {
        return new Response($description, new \ArrayObject(['application/problem+json' => ['schema' => [
            'type' => 'object',
            'properties' => [
                'type' => ['type' => 'string'],
                'title' => ['type' => 'string'],
                'status' => ['type' => 'integer'],
                'detail' => ['type' => 'string'],
            ],
        ]]]));
    }
}
