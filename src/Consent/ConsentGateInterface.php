<?php

declare(strict_types=1);

namespace iikiti\CMS\Consent;

use iikiti\CMS\Entity\Object\Site;
use Symfony\Component\HttpFoundation\Request;

/**
 * Core server-side consent gate consumed by plugins, controllers, and filters.
 *
 * Defaults to {@see NullConsentGate} when no CMP plugin is active; decorated or
 * replaced by the active Consent Management plugin.
 */
interface ConsentGateInterface
{
	public function resolveDecision(Request $request, Site $site): ConsentDecision;

	public function isCategoryAllowed(Request $request, Site $site, string $category): bool;

	public function isServiceAllowed(Request $request, Site $site, string $serviceKey, ?string $fallbackCategory = null): bool;

	public function isEnforcedForSite(Site $site): bool;
}
