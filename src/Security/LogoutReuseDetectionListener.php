<?php

namespace App\Security;

use Gesdinet\JWTRefreshTokenBundle\Event\RefreshTokenReuseDetectedEvent;
use Gesdinet\JWTRefreshTokenBundle\Model\FamilyRefreshTokenManagerInterface;
use Gesdinet\JWTRefreshTokenBundle\Model\RefreshTokenManagerInterface;
use Gesdinet\JWTRefreshTokenBundle\Request\Extractor\ExtractorInterface;
use Gesdinet\JWTRefreshTokenBundle\Security\ReuseDetection\SpentRefreshTokenRegistryInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Http\Event\LogoutEvent;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * La détection de rejeu de Gesdinet, appliquée aussi à la déconnexion. Gesdinet ne la fait qu'au rafraîchissement :
 * à la déconnexion, un refresh token déjà échangé est seulement « déjà invalide », et la famille qui en descend
 * survit. Présenter un jeton dépensé est pourtant le même signal ici : quelqu'un d'autre a pu l'échanger avant.
 * Même registre (jetons dépensés), même révocation (toute la famille), même événement que l'authentificateur
 * de Gesdinet, dont le détecteur est marqué @internal et ne peut pas être réutilisé tel quel : la révocation
 * ci-dessous recopie RefreshTokenReuseDetector::revokeTheChain(), à relire à chaque mise à jour de Gesdinet.
 *
 * Dépend de reuse_detection (gesdinet_jwt_refresh_token.yaml) : le service du registre des jetons dépensés n'existe
 * que si l'option est activée. La désactiver sans retirer cette classe empêche le conteneur de compiler.
 */
#[AsEventListener(event: LogoutEvent::class, priority: 8)]
final readonly class LogoutReuseDetectionListener
{
    public function __construct(
        #[Autowire(service: 'gesdinet_jwt_refresh_token.spent_refresh_token_registry')]
        private SpentRefreshTokenRegistryInterface $spentTokens,
        #[Autowire(service: 'gesdinet_jwt_refresh_token.refresh_token_manager')]
        private RefreshTokenManagerInterface $refreshTokens,
        #[Autowire(service: 'gesdinet_jwt_refresh_token.request.extractor.chain')]
        private ExtractorInterface $extractor,
        #[Autowire('%gesdinet_jwt_refresh_token.token_parameter_name%')]
        private string $tokenParameterName,
        private EventDispatcherInterface $eventDispatcher,
    ) {
    }

    public function __invoke(LogoutEvent $event): void
    {
        $presented = $this->extractor->getRefreshToken($event->getRequest(), $this->tokenParameterName);

        // Un jeton encore en base n'est pas dépensé : Gesdinet le révoque ensuite, comme toute déconnexion.
        if (null === $presented || null !== $this->refreshTokens->get($presented)) {
            return;
        }

        $spent = $this->spentTokens->recall($presented);
        if (null === $spent) {
            return;
        }

        $revoked = null !== $spent->family && $this->refreshTokens instanceof FamilyRefreshTokenManagerInterface
            ? max(0, $this->refreshTokens->revokeFamily($spent->family))
            : 0;

        $this->eventDispatcher->dispatch(
            new RefreshTokenReuseDetectedEvent($spent, $revoked, $event->getRequest()),
            'gesdinet.refresh_token_reuse_detected',
        );
    }
}
