<?php

declare(strict_types=1);

namespace iikiti\CMS\Telemetry;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Implemented by plugins to contribute coarse, PII-free stats to the opt-in anonymous iikiti report.
 */
#[AutoconfigureTag('iikiti.telemetry.anonymous_contributor')]
interface AnonymousTelemetryContributorInterface
{
	public function getPluginSlug(): string;

	/**
	 * Returns a flat key-value map of coarse operational counts/scalars (max 20 keys).
	 * Must never include hostnames, URLs, paths, IPs, emails, site names, or user IDs.
	 *
	 * @return array<string,int|float|bool|string>
	 */
	public function collect(): array;
}
