<?php

declare(strict_types=1);

namespace iikiti\Extension\FormsAnalytics\Frontend;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Forms\Frontend\FormFrontendConfigProviderInterface;
use iikiti\CMS\Plugin\PluginActivationChecker;

final readonly class FormsAnalyticsFrontendConfigProvider implements FormFrontendConfigProviderInterface
{
	public const PLUGIN_SLUG = 'iikiti-forms-analytics';

	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private EntityManagerInterface $entityManager,
		private PluginActivationChecker $activationChecker,
	) {
	}

	#[\Override]
	public function getExtensionKey(): string
	{
		return 'analytics';
	}

	#[\Override]
	public function getFrontendConfig(int $siteId, int $formId, string $formSlug): ?array
	{
		$site = $this->entityManager->find(Site::class, $siteId);
		if (!$site instanceof Site || !$this->activationChecker->isActiveForSite(self::PLUGIN_SLUG, $site)) {
			return null;
		}

		$rulesTable = $this->tableNames->resolve('form_analytics_rules');
		$assignTable = $this->tableNames->resolve('form_analytics_assignments');

		$local = $this->connection->fetchAllAssociative(
			sprintf("SELECT id, provider, require_consent, event_mappings, '{}'::jsonb AS overrides FROM %s WHERE site_id = :siteId AND scope = 'local' AND owner_form_id = :formId AND enabled = TRUE", $rulesTable),
			['siteId' => $siteId, 'formId' => $formId],
		);
		$global = $this->connection->fetchAllAssociative(
			sprintf(
				"SELECT r.id, r.provider, r.require_consent, r.event_mappings, a.overrides
				 FROM %s r INNER JOIN %s a ON a.rule_id = r.id
				 WHERE r.site_id = :siteId AND r.scope = 'global' AND r.enabled = TRUE AND a.form_id = :formId AND a.enabled = TRUE",
				$rulesTable,
				$assignTable,
			),
			['siteId' => $siteId, 'formId' => $formId],
		);

		$compiled = [];
		foreach ([...$local, ...$global] as $row) {
			$mappings = is_string($row['event_mappings'] ?? null) ? json_decode($row['event_mappings'], true) : ($row['event_mappings'] ?? []);
			$overrides = is_string($row['overrides'] ?? null) ? json_decode($row['overrides'], true) : ($row['overrides'] ?? []);
			$compiled[] = [
				'ruleId' => (int) $row['id'],
				'provider' => (string) $row['provider'],
				'requireConsent' => filter_var($row['require_consent'] ?? true, FILTER_VALIDATE_BOOLEAN),
				'eventMappings' => is_array($mappings) ? $mappings : [],
				'overrides' => is_array($overrides) ? $overrides : [],
			];
		}

		return [] === $compiled ? null : ['rules' => $compiled];
	}
}
