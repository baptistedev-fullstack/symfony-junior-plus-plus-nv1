<?php

namespace App\Security;

use Lexik\Bundle\JWTAuthenticationBundle\Security\Authenticator\JWTAuthenticator;
use Symfony\Component\HttpFoundation\Request;

/**
 * L'authentificateur JWT de Lexik, qui ne s'occupe pas de la déconnexion. Sinon un JWT expiré, modifié ou déjà bloqué
 * dans l'en-tête Authorization donnerait une 401 avant les écouteurs de déconnexion, et le refresh token ne serait
 * pas révoqué : c'est lui qui prouve la session, pas le JWT. Le JWT présenté reste mis dans la liste de blocage par
 * l'écouteur de Lexik (BlockJWTListener), qui le lit lui-même dans la requête et ignore un JWT illisible ou expiré.
 */
final class LogoutTolerantJwtAuthenticator extends JWTAuthenticator
{
    /**
     * Nom de la route de déconnexion, déclarée dans config/routes/auth.yaml et citée par security.yaml (logout.path).
     */
    public const string LOGOUT_ROUTE = 'api_auth_logout';

    public function supports(Request $request): bool
    {
        return self::LOGOUT_ROUTE !== $request->attributes->get('_route') && true === parent::supports($request);
    }
}
