<?php

declare(strict_types=1);

namespace iikiti\CMS\Consent;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Contributes declared cookies, browser storage keys, and allowed third-party
 * origins for a site's consent drift baseline.
 */
#[AutoconfigureTag('iikiti.consent.baseline_provider')]
interface ConsentBaselineProviderInterface
{
	public function provideForSite(int $siteId): ConsentBaselineSnapshot;
}
