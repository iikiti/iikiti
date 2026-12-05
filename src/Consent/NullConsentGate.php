<?php

declare(strict_types=1);

namespace iikiti\CMS\Consent;

use iikiti\CMS\Entity\Object\Site;
use Symfony\Component\HttpFoundation\Request;

/**
 * Default no-op consent gate used when no CMP plugin is active on a site.
 */
final class NullConsentGate implements ConsentGateInterface
{
	public function resolveDecision(Request $request, Site $site): ConsentDecision
	{
		return new ConsentDecision(
			hasConsented: true,
			stale: false,
			categories: [
				ConsentCategory::NECESSARY => true,
				ConsentCategory::FUNCTIONAL => true,
				ConsentCategory::ANALYTICS => true,
				ConsentCategory::MARKETING => true,
				ConsentCategory::EMBEDDED_MEDIA => true,
			],
		);
	}

	public function isCategoryAllowed(Request $request, Site $site, string $category): bool
	{
		return true;
	}

	public function isServiceAllowed(Request $request, Site $site, string $serviceKey, ?string $fallbackCategory = null): bool
	{
		return true;
	}

	public function isEnforcedForSite(Site $site): bool
	{
		return false;
	}
}
