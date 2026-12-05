<?php

declare(strict_types=1);

namespace iikiti\Extension\FormsAnalytics\Analytics;

use Doctrine\DBAL\Connection;
use iikiti\CMS\ConnectedAccounts\Analytics\AnalyticsDefinitionRequirement;
use iikiti\CMS\ConnectedAccounts\Analytics\AnalyticsSchemaContributorInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;

/**
 * Contributes the site's form analytics events, custom dimensions, and custom
 * metrics to the Core Connected Accounts GA4/GTM sync & export engine.
 */
final class FormsAnalyticsSchemaContributor implements AnalyticsSchemaContributorInterface
{
	public function __construct(
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
	) {
	}

	#[\Override]
	public function getContributorKey(): string
	{
		return 'iikiti_forms_analytics';
	}

	#[\Override]
	public function getExpectedDefinitions(int $siteId): array
	{
		$definitions = [];
		$defaultParams = [
			['name' => 'form_id', 'displayName' => 'Form ID', 'scope' => 'EVENT', 'kind' => 'dimension'],
			['name' => 'form_slug', 'displayName' => 'Form Slug', 'scope' => 'EVENT', 'kind' => 'dimension'],
			['name' => 'form_type', 'displayName' => 'Form Type', 'scope' => 'EVENT', 'kind' => 'dimension'],
		];

		$coreEvents = [
			'form_start' => 'Form Started',
			'form_step_next' => 'Form Step Next',
			'form_step_back' => 'Form Step Back',
			'form_validation_error' => 'Form Validation Error',
			'form_submit_success' => 'Form Submit Success',
		];

		foreach ($coreEvents as $eventName => $displayName) {
			$definitions[$eventName] = new AnalyticsDefinitionRequirement(
				eventName: $eventName,
				displayName: $displayName,
				source: $this->getContributorKey(),
				parameters: $defaultParams,
			);
		}

		try {
			$table = $this->tableNames->resolve('form_analytics_rules');
			$rows = $this->connection->fetchAllAssociative(
				sprintf('SELECT name, provider, event_mappings FROM %s WHERE site_id = :siteId AND enabled = TRUE', $table),
				['siteId' => $siteId],
			);
			foreach ($rows as $row) {
				$rawMappings = is_string($row['event_mappings'] ?? null) ?
					json_decode($row['event_mappings'], true) :
					$row['event_mappings'];
				if (!is_array($rawMappings)) {
					continue;
				}
				foreach ($rawMappings as $eventKey => $mapping) {
					if (!is_array($mapping)) {
						continue;
					}
					$eventName = is_string($mapping['eventName'] ?? null) && '' !== trim($mapping['eventName']) ?
						trim($mapping['eventName']) :
						(is_string($eventKey) ? trim($eventKey) : '');
					if ('' === $eventName) {
						continue;
					}

					$params = isset($definitions[$eventName]) ? $definitions[$eventName]->parameters : $defaultParams;
					$seen = [];
					foreach ($params as $p) {
						$seen[$p['name']] = true;
					}

					$paramDefs = is_array($mapping['parameters'] ?? null) ? $mapping['parameters'] : [];
					foreach ($paramDefs as $paramKey => $paramCfg) {
						$paramName = is_array($paramCfg) && is_string($paramCfg['name'] ?? null) ?
							trim($paramCfg['name']) :
							(is_string($paramKey) ? trim($paramKey) : '');
						if ('' === $paramName || isset($seen[$paramName])) {
							continue;
						}
						$seen[$paramName] = true;
						$kind = is_array($paramCfg) && 'metric' === ($paramCfg['kind'] ?? null) ? 'metric' : 'dimension';
						$params[] = [
							'name' => $paramName,
							'displayName' => is_array($paramCfg) && is_string($paramCfg['displayName'] ?? null) ?
								$paramCfg['displayName'] :
								ucwords(str_replace('_', ' ', $paramName)),
							'scope' => 'EVENT',
							'kind' => $kind,
							'unit' => is_array($paramCfg) && is_string($paramCfg['unit'] ?? null) ? $paramCfg['unit'] : 'STANDARD',
						];
					}

					$displayName = is_string($mapping['displayName'] ?? null) && '' !== trim($mapping['displayName']) ?
						trim($mapping['displayName']) :
						(isset($definitions[$eventName]) ? $definitions[$eventName]->displayName : $eventName);

					$definitions[$eventName] = new AnalyticsDefinitionRequirement(
						eventName: $eventName,
						displayName: $displayName,
						source: $this->getContributorKey(),
						parameters: $params,
					);
				}
			}
		} catch (\Throwable) {
			// Table may not be migrated yet; fall back to core form events.
		}

		return array_values($definitions);
	}
}
