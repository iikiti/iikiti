<?php

declare(strict_types=1);

namespace iikiti\CMS\Security;

use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Authorization\Voter\AuthenticatedVoter;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Enforces Symfony 8.2 Sudo Mode (`IS_AUTHENTICATED_RECENTLY`) inside API
 * Platform state processors with the `AccessDecision` preserved on the thrown
 * `AccessDeniedException` so {@see AccessHandler} returns `403 reauthentication_required`.
 */
final readonly class SudoModeGuard
{
	public function __construct(
		private Security $security,
	) {
	}

	public function requireRecentAuthentication(): void
	{
		$decision = $this->security->getAccessDecision(AuthenticatedVoter::IS_AUTHENTICATED_RECENTLY);
		if ($decision->isGranted) {
			return;
		}

		$exception = new AccessDeniedException('Recent authentication required.');
		$exception->setAttributes([AuthenticatedVoter::IS_AUTHENTICATED_RECENTLY]);
		$exception->setAccessDecision($decision);

		throw $exception;
	}
}
