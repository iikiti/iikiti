<?php

declare(strict_types=1);

namespace iikiti\CMS\Security;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Security\ApiConnection\AbilityMatcher;
use iikiti\CMS\Security\ApiConnection\ApiConnectionContext;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authorization\Voter\AuthenticatedVoter;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Enforces Symfony 8.2 Sudo Mode (`IS_AUTHENTICATED_RECENTLY`) inside API
 * Platform state processors and controllers, preserving `AccessDecision` for
 * `403 reauthentication_required`.
 *
 * When a request is authenticated via a custom `ApiConnection`, interactive
 * Sudo Mode is replaced with an explicit check against the connection's
 * `grantedSudoAbilities` (authorized via Sudo Mode at creation time). Any
 * unaudited callsite passing `null` fails closed for API connections.
 */
final readonly class SudoModeGuard
{
	public function __construct(
		private Security $security,
		private ?AuditRecorder $auditRecorder = null,
		private ?RequestStack $requestStack = null,
		private ?AbilityMatcher $abilityMatcher = null,
	) {
	}

	public function requireRecentAuthentication(?string $requiredAbility = null): void
	{
		$context = $this->requestStack?->getCurrentRequest()?->attributes->get(ApiConnectionContext::REQUEST_ATTRIBUTE);
		if ($context instanceof ApiConnectionContext) {
			if (
				null !== $requiredAbility
				&& null !== $this->abilityMatcher
				&& $this->abilityMatcher->hasGrantedSudoAbility($context->connection, $requiredAbility)
			) {
				$user = $this->security->getUser();
				$this->auditRecorder?->record(
					sprintf('Sudo-gated ability "%s" authorized via API connection #%s', $requiredAbility, (string) $context->connection->getId()),
					'sudo_escalated',
					'user',
					$user instanceof User ? $user->getId() : null,
					details: [
						'via' => 'api_connection',
						'connectionId' => $context->connection->getId(),
						'ability' => $requiredAbility,
					],
				);

				return;
			}

			throw new AccessDeniedException('API connection does not have the required high-privilege ability.');
		}

		$decision = $this->security->getAccessDecision(AuthenticatedVoter::IS_AUTHENTICATED_RECENTLY);
		if ($decision->isGranted) {
			$user = $this->security->getUser();
			$this->auditRecorder?->record(
				'Sudo mode verification succeeded',
				'sudo_escalated',
				'user',
				$user instanceof User ? $user->getId() : null,
			);

			return;
		}

		$exception = new AccessDeniedException('Recent authentication required.');
		$exception->setAttributes([AuthenticatedVoter::IS_AUTHENTICATED_RECENTLY]);
		$exception->setAccessDecision($decision);

		throw $exception;
	}
}
