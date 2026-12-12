<?php

declare(strict_types=1);

namespace iikiti\CMS\Security;

use iikiti\CMS\Entity\Object\User;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Http\Event\CheckRefreshedUserEvent;

/**
 * Forces immediate session deauthentication when a User is deactivated or their
 * credentials_version is incremented (e.g. via SCIM offboarding, admin revocation,
 * or role reduction).
 *
 * Runs at priority -100 (after UserSiteContextSubscriber) and never sets
 * userChanged(false), preserving Symfony's built-in password, role, and
 * identifier checks.
 */
final readonly class CredentialsVersionRefreshListener
{
	#[AsEventListener(event: CheckRefreshedUserEvent::class, priority: -100)]
	public function onCheckRefreshedUser(CheckRefreshedUserEvent $event): void
	{
		$originalUser = $event->getOriginalUser();
		$refreshedUser = $event->getRefreshedUser();
		if (!$originalUser instanceof User || !$refreshedUser instanceof User) {
			return;
		}

		if (!$refreshedUser->isActive()) {
			$event->setUserChanged(
				true,
				new CustomUserMessageAccountStatusException('Your account has been deactivated.'),
			);

			return;
		}

		if ($originalUser->getCredentialsVersion() !== $refreshedUser->getCredentialsVersion()) {
			$event->setUserChanged(
				true,
				new CustomUserMessageAccountStatusException('Your session is no longer valid. Please sign in again.'),
			);
		}
	}
}
