<?php

declare(strict_types=1);

namespace iikiti\CMS\Maintenance\Diagnostics;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Extension point for core and plugin services to surface expiring credentials,
 * certificates, licenses, or operational alerts in the Ops Health Console.
 */
#[AutoconfigureTag('iikiti.ops.health_alert_provider')]
interface OpsHealthAlertProviderInterface
{
	public function getProviderKey(): string;

	/**
	 * @return iterable<OpsHealthAlert>
	 */
	public function collect(int $windowDays, \DateTimeImmutable $now): iterable;
}
