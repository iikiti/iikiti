<?php

declare(strict_types=1);

namespace iikiti\CMS\Security;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Value\IntranetSiteConfig;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RequestStack;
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
		private ?RequestStack $requestStack = null,
		private ?SiteRepository $siteRepository = null,
	) {
	}

	public function __invoke(CheckPassportEvent $event): void
	{
		$passport = $event->getPassport();
		if (!$passport->hasBadge(PasswordCredentials::class)) {
			return;
		}

		$sitesToCheck = [];
		if (SiteRegistry::hasCurrent()) {
			$current = SiteRegistry::getCurrent();
			$sitesToCheck[(int) $current->getId()] = $current;
		}

		$requestHost = $this->requestStack?->getCurrentRequest()?->getHost();
		if (null !== $this->siteRepository && is_string($requestHost) && '' !== $requestHost) {
			foreach ($this->siteRepository->findByDomain($requestHost) as $hostSite) {
				$sitesToCheck[(int) $hostSite->getId()] = $hostSite;
			}
		}

		if ([] === $sitesToCheck) {
			return;
		}

		$blockingSite = null;
		foreach ($sitesToCheck as $site) {
			if (!IntranetSiteConfig::fromSite($site)->allowLocalLogin) {
				$blockingSite = $site;
				break;
			}
		}
		if (null === $blockingSite) {
			return;
		}

		$user = $passport->getUser();
		if ($user instanceof User && $this->siteAccessPolicy->isGlobalAdmin($user)) {
			$this->auditRecorder?->record(
				summary: sprintf('Break-glass local login by %s on site #%d', $user->getUserIdentifier(), (int) $blockingSite->getId()),
				action: 'break_glass_login',
				objectType: 'User',
				objectId: $user->getId(),
				details: [
					'username' => $user->getUserIdentifier(),
				],
				siteId: (int) $blockingSite->getId(),
			);

			return;
		}

		throw new CustomUserMessageAuthenticationException('Local password login is disabled for this site. Please sign in with Single Sign-On.');
	}
}
