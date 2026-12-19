<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBopis\Service;

use iikiti\Extension\BusinessLocations\Entity\BusinessLocation;
use iikiti\Extension\EcommerceBopis\Entity\BopisLocationConfig;
use iikiti\Extension\EcommerceCore\Entity\StoreSettings;
use iikiti\Extension\EcommerceCore\Repository\StoreSettingsRepository;
use iikiti\Extension\EcommerceCore\Schedule\ScheduleClosureRule;
use iikiti\Extension\EcommerceCore\Schedule\ScheduleHolidayRule;
use iikiti\Extension\EcommerceCore\Schedule\StoreScheduleDefinition;

/**
 * Resolves the effective StoreScheduleDefinition for a BOPIS pickup location:
 *   1. BopisLocationConfig::$pickupHoursOverrideJson (explicit pickup day/hour/minute limits)
 *   2. BusinessLocation opening_hours + special_hours + timezone
 *   3. Site StoreSettings hours + timezone fallback
 */
final class BopisScheduleResolver
{
	public function __construct(
		private readonly StoreSettingsRepository $settingsRepository,
	) {
	}

	public function resolveForLocation(
		int $siteId,
		BopisLocationConfig $config,
		BusinessLocation $location,
	): StoreScheduleDefinition {
		$settings = $this->settingsRepository->findForSite($siteId) ?? new StoreSettings($siteId);

		return self::resolveWithSettings($config, $location, $settings);
	}

	public static function resolveWithSettings(
		BopisLocationConfig $config,
		BusinessLocation $location,
		StoreSettings $settings,
	): StoreScheduleDefinition {
		$fallbackTz = $location->getTimezone() ?? $settings->getStoreTimezone();

		$override = $config->getPickupHoursOverrideJson();
		if (null !== $override && [] !== $override) {
			return StoreScheduleDefinition::fromArray($override, $fallbackTz);
		}

		$openingHours = $location->getOpeningHours();
		if ([] !== $openingHours) {
			$weekly = [];
			foreach ($openingHours as $row) {
				if (!is_array($row['days'] ?? null) || !is_string($row['opens'] ?? null) || !is_string($row['closes'] ?? null)) {
					continue;
				}
				foreach ($row['days'] as $day) {
					if (is_string($day)) {
						$weekly[strtolower(trim($day))][] = [
							'open' => trim($row['opens']),
							'close' => trim($row['closes']),
						];
					}
				}
			}

			$closures = [];
			$holidays = [];
			foreach ($location->getSpecialHours() as $idx => $special) {
				$validFrom = isset($special['validFrom']) && is_string($special['validFrom']) ? trim($special['validFrom']) : '';
				if ('' === $validFrom) {
					continue;
				}
				$validThrough = isset($special['validThrough']) && is_string($special['validThrough']) && '' !== trim($special['validThrough']) ?
					trim($special['validThrough']) :
					$validFrom;
				$label = isset($special['label']) && is_string($special['label']) && '' !== trim($special['label']) ?
					trim($special['label']) :
					'Special Hours';
				$closed = (bool) ($special['closed'] ?? false);

				if ($closed && $validThrough > $validFrom) {
					$closures[] = new ScheduleClosureRule(
						id: 'loc_special_range_'.$idx,
						label: $label,
						enabled: true,
						matchType: ScheduleClosureRule::MATCH_DATE_RANGE,
						timeMode: ScheduleClosureRule::TIME_ALL_DAY,
						startDate: $validFrom,
						endDate: $validThrough,
					);
					continue;
				}

				$hours = (!$closed && isset($special['opens'], $special['closes']) && is_string($special['opens']) && is_string($special['closes'])) ?
					[['open' => trim($special['opens']), 'close' => trim($special['closes'])]] :
					[];

				try {
					$cursor = new \DateTimeImmutable($validFrom);
					$end = new \DateTimeImmutable($validThrough);
				} catch (\Throwable) {
					continue;
				}
				// Expand bounded multi-day special hours (max 90 days) across validFrom..validThrough.
				$days = 0;
				while ($cursor <= $end && $days < 90) {
					$dateStr = $cursor->format('Y-m-d');
					$holidays[] = new ScheduleHolidayRule(
						id: 'loc_special_'.$idx.'_'.$dateStr,
						name: $label,
						enabled: true,
						recurrence: ScheduleHolidayRule::RECURRENCE_ONE_OFF,
						mode: $closed ? ScheduleHolidayRule::MODE_CLOSED : ScheduleHolidayRule::MODE_MODIFIED_HOURS,
						date: $dateStr,
						hours: $hours,
					);
					$cursor = $cursor->modify('+1 day');
					++$days;
				}
			}

			return new StoreScheduleDefinition($fallbackTz, $weekly, $closures, $holidays);
		}

		$siteHours = $settings->getStoreHoursJson();
		if (null !== $siteHours && [] !== $siteHours) {
			return StoreScheduleDefinition::fromArray($siteHours, $fallbackTz);
		}

		return StoreScheduleDefinition::alwaysOpen($fallbackTz);
	}
}
