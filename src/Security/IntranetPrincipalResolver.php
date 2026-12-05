<?php

declare(strict_types=1);

namespace iikiti\CMS\Security;

use iikiti\CMS\Entity\Object\User;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Single source of truth for resolving a fully authenticated CMS {@see User}
 * in Intranet access checks.
 *
 * Rejects {@see GuestApiUser} (consumer-mode guest tokens) and MFA-pending
 * authentication tokens so neither can bypass `authenticated` or `restricted`
 * intranet policies.
 */
final readonly class IntranetPrincipalResolver
{
	public function __construct(
		private Security $security,
		private MfaAuthenticationGate $mfaGate,
	) {
	}

	public function resolveAuthenticatedUser(): ?User
	{
		$user = $this->security->getUser();
		if (!$user instanceof User) {
			return null;
		}

		if (!$this->mfaGate->allowsFullyAuthenticatedUser()) {
			return null;
		}

		return $user;
	}

	public function isMfaPending(): bool
	{
		return $this->security->getUser() instanceof User && !$this->mfaGate->allowsFullyAuthenticatedUser();
	}
}
