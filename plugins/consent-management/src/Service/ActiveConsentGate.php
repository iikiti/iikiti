<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Service;

use iikiti\CMS\Consent\ConsentDecision;
use iikiti\CMS\Consent\ConsentGateInterface;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\HttpFoundation\Request;

/**
 * Active CMP implementation of {@see ConsentGateInterface}.
 * Fails closed for non-necessary categories whenever `consent-management` is
 * enabled on the site.
 */
#[AsAlias(ConsentGateInterface::class, public: true)]
final readonly class ActiveConsentGate implements ConsentGateInterface
{
	public function __construct(
		private ConsentService $consentService,
		private PluginActivationChecker $activationChecker,
	) {
	}

	public function resolveDecision(Request $request, Site $site): ConsentDecision
	{
		if (!$this->isEnforcedForSite($site)) {
			return new ConsentDecision(hasConsented: true, stale: false, categories: ['necessary' => true, 'functional' => true, 'analytics' => true, 'marketing' => true, 'embedded_media' => true]);
		}

		return $this->consentService->resolveDecision($request, $site);
	}

	public function isCategoryAllowed(Request $request, Site $site, string $category): bool
	{
		if (!$this->isEnforcedForSite($site)) {
			return true;
		}

		return $this->consentService->resolveDecision($request, $site)->isCategoryAllowed($category);
	}

	public function isServiceAllowed(Request $request, Site $site, string $serviceKey, ?string $fallbackCategory = null): bool
	{
		if (!$this->isEnforcedForSite($site)) {
			return true;
		}

		return $this->consentService->resolveDecision($request, $site)->isServiceAllowed($serviceKey, $fallbackCategory);
	}

	public function isEnforcedForSite(Site $site): bool
	{
		return $this->activationChecker->isActiveForSite('consent-management', $site);
	}
}
