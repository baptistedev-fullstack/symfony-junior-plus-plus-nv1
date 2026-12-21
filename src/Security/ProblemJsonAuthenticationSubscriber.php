<?php

namespace App\Security;

use Gesdinet\JWTRefreshTokenBundle\Event\RefreshAuthenticationFailureEvent;
use Gesdinet\JWTRefreshTokenBundle\Security\Exception\MissingTokenException;
use Lexik\Bundle\JWTAuthenticationBundle\Event\AuthenticationFailureEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Events;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\Event\RateLimitExceededEvent;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Component\Security\Http\Event\LogoutEvent;

/**
 * Les erreurs d'authentification au même format que les autres erreurs de l'API : application/problem+json,
 * avec un détail en français. Lexik et Gesdinet répondent par défaut {"code", "message"} en application/json ;
 * chacune de leurs réponses passe par un événement, où elle est remplacée.
 */
final class ProblemJsonAuthenticationSubscriber implements EventSubscriberInterface
{
    public const string TITLE_401 = 'Authentification requise';

    /** Attribut de la requête : délai avant le prochain essai, en secondes, posé au refus du limiteur. */
    private const string RETRY_AFTER_ATTRIBUTE = '_login_retry_after';

    public function __construct(private readonly RequestStack $requestStack)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // Connexion refusée (json_login) : mauvais mot de passe ou compte inconnu, sans les distinguer ;
            // ou trop de tentatives (login_throttling).
            Events::AUTHENTICATION_FAILURE => 'onLoginFailure',
            // Le limiteur dit quand réessayer ; l'exception de Symfony ne le porte pas (minutes, arrondies).
            RateLimitExceededEvent::class => 'onRateLimitExceeded',
            // Pas de JWT sur une route qui en exige un (point d'entrée du pare-feu).
            Events::JWT_NOT_FOUND => 'onJwtNotFound',
            // JWT mal signé, illisible, bloqué par la déconnexion, ou dont le compte n'existe plus.
            Events::JWT_INVALID => 'onJwtInvalid',
            Events::JWT_EXPIRED => 'onJwtExpired',
            // Refresh token absent, inconnu, expiré, déjà utilisé, révoqué, ou dont le compte n'existe plus.
            'gesdinet.refresh_token_failure' => 'onRefreshFailure',
            // Après l'écouteur de Gesdinet (priorité 0), qui a déjà supprimé le refresh token et posé sa réponse.
            LogoutEvent::class => ['onLogout', -64],
        ];
    }

    public function onRateLimitExceeded(RateLimitExceededEvent $event): void
    {
        // getRetryAfter() est arrondi à la seconde supérieure, time() à l'inférieure : une seconde d'écart n'est que de l'arrondi
        // (comme dans LoginThrottlingListener).
        $seconds = max(1, $event->getRateLimit()->getRetryAfter()->getTimestamp() - time() - 1);
        $this->requestStack->getMainRequest()?->attributes->set(self::RETRY_AFTER_ATTRIBUTE, $seconds);
    }

    public function onLoginFailure(AuthenticationFailureEvent $event): void
    {
        if ($event->getException() instanceof TooManyLoginAttemptsAuthenticationException) {
            // Pas une 401 : de nouveaux identifiants n'y changeraient rien, il faut attendre.
            $response = self::problem(Response::HTTP_TOO_MANY_REQUESTS, 'Trop de requêtes', 'Trop de tentatives de connexion. Réessayez dans une minute.');
            // RFC 6585 : combien de secondes attendre. Au moins une, même si la fenêtre se ferme à l'instant.
            $response->headers->set('Retry-After', (string) $this->requestStack->getMainRequest()?->attributes->get(self::RETRY_AFTER_ATTRIBUTE, 60));
            $event->setResponse($response);

            return;
        }

        $event->setResponse(self::unauthorized('Identifiants invalides.'));
    }

    public function onJwtNotFound(AuthenticationFailureEvent $event): void
    {
        $event->setResponse(self::unauthorized('Jeton d\'accès requis.'));
    }

    public function onJwtInvalid(AuthenticationFailureEvent $event): void
    {
        $event->setResponse(self::unauthorized('Jeton d\'accès invalide.', 'Bearer error="invalid_token"'));
    }

    public function onJwtExpired(AuthenticationFailureEvent $event): void
    {
        $event->setResponse(self::unauthorized('Jeton d\'accès expiré.', 'Bearer error="invalid_token"'));
    }

    public function onRefreshFailure(RefreshAuthenticationFailureEvent $event): void
    {
        $event->setResponse(self::unauthorized(
            $event->getException() instanceof MissingTokenException ? 'Jeton de rafraîchissement manquant.' : 'Jeton de rafraîchissement invalide.',
        ));
    }

    /**
     * Gesdinet répond 400 sans refresh token, 200 sinon, que le jeton ait été révoqué ou fût déjà invalide :
     * le client n'apprend rien sur un jeton qui n'est pas le sien, et une déconnexion répétée réussit encore.
     */
    public function onLogout(LogoutEvent $event): void
    {
        $status = $event->getResponse()?->getStatusCode();

        if (Response::HTTP_BAD_REQUEST === $status) {
            $event->setResponse(self::problem(Response::HTTP_BAD_REQUEST, 'Requête invalide', 'Jeton de rafraîchissement manquant.'));
        } elseif (Response::HTTP_OK === $status) {
            $event->setResponse(new Response(status: Response::HTTP_NO_CONTENT));
        }
    }

    private static function unauthorized(string $detail, string $challenge = 'Bearer'): JsonResponse
    {
        $response = self::problem(Response::HTTP_UNAUTHORIZED, self::TITLE_401, $detail);
        // Une 401 doit dire comment s'authentifier (RFC 9110, RFC 6750).
        $response->headers->set('WWW-Authenticate', $challenge);

        return $response;
    }

    private static function problem(int $status, string $title, string $detail): JsonResponse
    {
        return (new JsonResponse(null, $status, ['Content-Type' => 'application/problem+json']))
            ->setEncodingOptions(\JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR)
            ->setData(['type' => '/errors/'.$status, 'title' => $title, 'status' => $status, 'detail' => $detail]);
    }
}
