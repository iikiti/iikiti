<?php

declare(strict_types=1);

namespace iikiti\CMS\Security;

use iikiti\CMS\Entity\Object\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Blocks authentication for deactivated CMS User accounts across both the
 * stateful `main` firewall (password, SSO, passkeys) and stateless `api`
 * firewall (X-AUTH-TOKEN).
 *
 * The status check runs in checkPostAuth() so credential verification happens
 * first and login forms cannot be used to enumerate account status.
 */
final readonly class UserAccountChecker implements UserCheckerInterface
{
	public function checkPreAuth(UserInterface $user): void
	{
		// Intentionally empty: checkPostAuth() prevents account-status enumeration on password forms.
	}

	public function checkPostAuth(UserInterface $user, ?TokenInterface $token = null): void
	{
		if (!$user instanceof User) {
			return;
		}

		if (!$user->isActive()) {
			throw new CustomUserMessageAccountStatusException('Account is deactivated.');
		}
	}
}
