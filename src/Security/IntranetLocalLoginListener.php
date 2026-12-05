<?php

declare(strict_types=1);

namespace iikiti\CMS\Security;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Value\IntranetSiteConfig;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;

/**
 * Enforces `intranet.allowLocalLogin = false` server-side on `PasswordCredentials`.
 *
 * When local password login is disabled for a site, only global administrators
 * (`ROLE_SUPER_ADMIN` / `ROLE_SYSTEM`) may authenticate via password as a
 * break-glass recovery path, and every such attempt is audited.
 */
#[AsEventListener(event: CheckPassportEvent::class, priority: -10)]
final readonly class IntranetLocalLoginListener
{
	public function __construct(
		private SiteAccessPolicy $siteAccessPolicy,
		private ?AuditRecorder $auditRecorder = null,
	) {
	}

	public function __invoke(CheckPassportEvent $event): void
	{
		$passport = $event->getPassport();
		if (!$passport->hasBadge(PasswordCredentials::class)) {
			return;
		}

		if (!SiteRegistry::hasCurrent()) {
			return;
		}

		$site = SiteRegistry::getCurrent();
		$config = IntranetSiteConfig::fromSite($site);
		if ($config->allowLocalLogin) {
			return;
		}

		$user = $passport->getUser();
		if ($user instanceof User && $this->siteAccessPolicy->isGlobalAdmin($user)) {
			$this->auditRecorder?->record(
				summary: sprintf('Break-glass local login by %s on site #%d', $user->getUserIdentifier(), (int) $site->getId()),
				action: 'break_glass_login',
				objectType: 'User',
				objectId: $user->getId(),
				details: [
					'username' => $user->getUserIdentifier(),
				],
				siteId: (int) $site->getId(),
			);

			return;
		}

		throw new CustomUserMessageAuthenticationException('Local password login is disabled for this site. Please sign in with Single Sign-On.');
	}
}
