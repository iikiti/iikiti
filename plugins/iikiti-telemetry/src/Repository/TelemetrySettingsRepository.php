<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Repository;

use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\ObjectRepository;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\Extension\Telemetry\Entity\TelemetrySettings;

/**
 * @template-extends ObjectRepository<TelemetrySettings>
 */
class TelemetrySettingsRepository extends ObjectRepository
{
	public function __construct(
		ManagerRegistry $registry,
		SiteRegistry $siteRegistry,
		DatabaseCacheManager $cacheManager,
	) {
		parent::__construct($registry, $siteRegistry, $cacheManager, TelemetrySettings::class);
	}

	public function findGlobal(): ?TelemetrySettings
	{
		/** @var TelemetrySettings|null $settings */
		$settings = $this->findOneBy(['site' => 0]);

		return $settings;
	}
}
