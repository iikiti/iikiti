<?php

declare(strict_types=1);

namespace iikiti\CMS\ConnectedAccounts\Analytics;

use Doctrine\DBAL\Connection;
use iikiti\CMS\ConnectedAccounts\ConnectedAccountTokenManager;
use iikiti\CMS\ConnectedAccounts\Gtm\GtmContainerExportGenerator;
use iikiti\CMS\ConnectedAccounts\Provider\GoogleAnalyticsConnectedAccountProvider;
use iikiti\CMS\ConnectedAccounts\Provider\GoogleTagManagerConnectedAccountProvider;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\ConnectedAccountSiteLink;
use iikiti\CMS\Entity\Object\ConnectedAccount;
use iikiti\CMS\Repository\ConnectedAccountSiteLinkRepository;
use iikiti\CMS\Repository\Object\ConnectedAccountRepository;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Inspects, diffs, and non-destructively synchronizes expected analytics events,
 * custom dimensions, custom metrics, and GTM workspace definitions against
 * linked GA4 and GTM Connected Accounts.
 */
final class ConnectedAccountAnalyticsSyncService
{
	public const STATUS_NEVER_CHECKED = 'never_checked';
	public const STATUS_IN_SYNC = 'in_sync';
	public const STATUS_DRIFT_DETECTED = 'drift_detected';
	public const STATUS_NEEDS_REVIEW = 'needs_review';
	public const STATUS_MANUAL_ONLY = 'manual_only';
	public const STATUS_ERROR = 'error';

	/**
	 * @param iterable<AnalyticsSchemaContributorInterface> $contributors
	 */
	public function __construct(
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly ConnectedAccountSiteLinkRepository $siteLinks,
		private readonly ConnectedAccountRepository $accounts,
		private readonly ConnectedAccountTokenManager $tokenManager,
		private readonly GoogleAnalyticsConnectedAccountProvider $ga4Provider,
		private readonly GoogleTagManagerConnectedAccountProvider $gtmProvider,
		private readonly GtmContainerExportGenerator $gtmExportGenerator,
		#[AutowireIterator('iikiti.analytics.schema_contributor')]
		private readonly iterable $contributors = [],
	) {
	}

	/**
	 * @return list<AnalyticsDefinitionRequirement>
	 */
	public function collectExpectedSchema(int $siteId): array
	{
		$merged = [];
		foreach ($this->contributors as $contributor) {
			foreach ($contributor->getExpectedDefinitions($siteId) as $def) {
				if (!isset($merged[$def->eventName])) {
					$merged[$def->eventName] = $def;
					continue;
				}
				$existing = $merged[$def->eventName];
				$params = $existing->parameters;
				$seen = [];
				foreach ($params as $p) {
					$seen[$p['kind'].':'.$p['name']] = true;
				}
				foreach ($def->parameters as $p) {
					$key = $p['kind'].':'.$p['name'];
					if (!isset($seen[$key])) {
						$seen[$key] = true;
						$params[] = $p;
					}
				}
				$merged[$def->eventName] = new AnalyticsDefinitionRequirement(
					eventName: $existing->eventName,
					displayName: $existing->displayName,
					source: $existing->source,
					parameters: $params,
					description: $existing->description ?? $def->description,
				);
			}
		}

		$all = array_values($merged);
		usort($all, static fn (AnalyticsDefinitionRequirement $a, AnalyticsDefinitionRequirement $b): int => strcmp($a->eventName, $b->eventName));

		return $all;
	}

	/**
	 * @param list<AnalyticsDefinitionRequirement> $definitions
	 */
	public function computeSchemaHash(array $definitions): string
	{
		$normalized = array_map(static fn (AnalyticsDefinitionRequirement $d): array => $d->toArray(), $definitions);

		return hash('sha256', (string) json_encode($normalized, JSON_UNESCAPED_SLASHES));
	}

	/**
	 * Pure diff against GA4 custom dimensions and custom metrics.
	 *
	 * @param list<AnalyticsDefinitionRequirement>                                                               $definitions
	 * @param list<array{parameterName: string, displayName?: string, scope?: string}>                           $remoteDimensions
	 * @param list<array{parameterName: string, displayName?: string, scope?: string, measurementUnit?: string}> $remoteMetrics
	 *
	 * @return array{missingDimensions: list<array<string, mixed>>, missingMetrics: list<array<string, mixed>>, existingCount: int, missingCount: int}
	 */
	public function diffGa4(array $definitions, array $remoteDimensions, array $remoteMetrics): array
	{
		$existingDims = [];
		foreach ($remoteDimensions as $d) {
			$existingDims[$d['parameterName']] = true;
		}
		$existingMetrics = [];
		foreach ($remoteMetrics as $m) {
			$existingMetrics[$m['parameterName']] = true;
		}

		$missingDimensions = [];
		$missingMetrics = [];
		$seen = [];
		$existingCount = 0;

		foreach ($definitions as $def) {
			foreach ($def->parameters as $param) {
				$key = $param['kind'].':'.$param['name'];
				if (isset($seen[$key])) {
					continue;
				}
				$seen[$key] = true;

				if ('metric' === $param['kind']) {
					if (isset($existingMetrics[$param['name']])) {
						++$existingCount;
					} else {
						$missingMetrics[] = $param;
					}
				} else {
					if (isset($existingDims[$param['name']])) {
						++$existingCount;
					} else {
						$missingDimensions[] = $param;
					}
				}
			}
		}

		return [
			'missingDimensions' => $missingDimensions,
			'missingMetrics' => $missingMetrics,
			'existingCount' => $existingCount,
			'missingCount' => count($missingDimensions) + count($missingMetrics),
		];
	}

	/**
	 * Pure diff against GTM workspace variables, triggers, and tags.
	 *
	 * @param list<AnalyticsDefinitionRequirement>                                                                                 $definitions
	 * @param array{variables: list<array<string, mixed>>, triggers: list<array<string, mixed>>, tags: list<array<string, mixed>>} $remoteWorkspaceState
	 *
	 * @return array{missingVariables: list<array<string, mixed>>, missingTriggers: list<string>, missingTags: list<string>, missingCount: int}
	 */
	public function diffGtm(array $definitions, array $remoteWorkspaceState): array
	{
		$existingVarNames = [];
		foreach ($remoteWorkspaceState['variables'] as $var) {
			if (is_string($var['name'] ?? null)) {
				$existingVarNames[$var['name']] = true;
			}
		}

		$existingTriggerNames = [];
		foreach ($remoteWorkspaceState['triggers'] as $trigger) {
			if (is_string($trigger['name'] ?? null)) {
				$existingTriggerNames[$trigger['name']] = true;
			}
		}

		$existingTagNames = [];
		foreach ($remoteWorkspaceState['tags'] as $tag) {
			if (is_string($tag['name'] ?? null)) {
				$existingTagNames[$tag['name']] = true;
			}
		}

		$missingVariables = [];
		$seenParams = [];
		$missingTriggers = [];
		$missingTags = [];
		$seenEvents = [];

		foreach ($definitions as $def) {
			foreach ($def->parameters as $param) {
				$paramName = $param['name'];
				if (isset($seenParams[$paramName])) {
					continue;
				}
				$seenParams[$paramName] = true;
				$expectedVarName = $this->gtmExportGenerator->variableNameForParameter($paramName);
				if (!isset($existingVarNames[$expectedVarName])) {
					$missingVariables[] = [
						'name' => $expectedVarName,
						'parameterName' => $paramName,
					];
				}
			}

			if (isset($seenEvents[$def->eventName])) {
				continue;
			}
			$seenEvents[$def->eventName] = true;

			$expectedTrigger = $this->gtmExportGenerator->triggerNameForEvent($def->eventName);
			if (!isset($existingTriggerNames[$expectedTrigger])) {
				$missingTriggers[] = $def->eventName;
			}

			$expectedTag = $this->gtmExportGenerator->tagNameForEvent($def->eventName);
			if (!isset($existingTagNames[$expectedTag])) {
				$missingTags[] = $def->eventName;
			}
		}

		return [
			'missingVariables' => $missingVariables,
			'missingTriggers' => $missingTriggers,
			'missingTags' => $missingTags,
			'missingCount' => count($missingVariables) + count($missingTriggers) + count($missingTags),
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	public function inspectSiteLink(int $linkId): array
	{
		[$link, $account] = $this->loadLinkAndAccount($linkId);
		$provider = $account->getProvider();
		$siteId = $link->getSiteId();
		$definitions = $this->collectExpectedSchema($siteId);
		$schemaHash = $this->computeSchemaHash($definitions);

		if (ConnectedAccount::STATUS_CONNECTED !== $account->getStatus()) {
			$diff = [
				'mode' => 'manual',
				'expectedEvents' => array_map(static fn (AnalyticsDefinitionRequirement $d): string => $d->eventName, $definitions),
				'manualInstructions' => $this->gtmExportGenerator->buildManualInstructions($provider, $definitions, $link->getResourceId()),
			];
			$this->upsertSyncState($siteId, $linkId, $provider, self::STATUS_MANUAL_ONLY, count($definitions), $diff, $schemaHash, null, false);

			return [
				'linkId' => $linkId,
				'provider' => $provider,
				'status' => self::STATUS_MANUAL_ONLY,
				'missingCount' => count($definitions),
				'diff' => $diff,
			];
		}

		try {
			$accessToken = $this->tokenManager->getValidAccessToken($account);
			if (GoogleAnalyticsConnectedAccountProvider::KEY === $provider) {
				$propertyPath = $this->resolveGa4PropertyPath($link, $account, $accessToken);
				$remoteDims = $this->ga4Provider->listCustomDimensions($accessToken, $propertyPath);
				$remoteMetrics = $this->ga4Provider->listCustomMetrics($accessToken, $propertyPath);
				$diff = $this->diffGa4($definitions, $remoteDims, $remoteMetrics);
				$diff['propertyPath'] = $propertyPath;
			} elseif (GoogleTagManagerConnectedAccountProvider::KEY === $provider) {
				$workspacePath = $this->gtmProvider->resolveDefaultWorkspacePath($account, $accessToken, $link->getResourceId());
				if (null === $workspacePath) {
					throw new \RuntimeException('Could not resolve default GTM workspace for container '.$link->getResourceId().'.');
				}
				$remoteState = $this->gtmProvider->listWorkspaceState($accessToken, $workspacePath);
				$diff = $this->diffGtm($definitions, $remoteState);
				$diff['workspacePath'] = $workspacePath;
			} else {
				throw new \InvalidArgumentException('Provider '.$provider.' does not support analytics schema sync.');
			}

			$missingCount = $diff['missingCount'];
			$status = $missingCount > 0 ? self::STATUS_DRIFT_DETECTED : self::STATUS_IN_SYNC;
			$alertMessage = $missingCount > 0 ?
				sprintf('%d missing %s definition(s) detected. Review and sync to ensure tracking works.', $missingCount, $provider) :
				null;

			$this->upsertSyncState($siteId, $linkId, $provider, $status, $missingCount, $diff, $schemaHash, $alertMessage, false);

			return [
				'linkId' => $linkId,
				'provider' => $provider,
				'status' => $status,
				'missingCount' => $missingCount,
				'alertMessage' => $alertMessage,
				'diff' => $diff,
			];
		} catch (\Throwable $e) {
			$this->upsertSyncState($siteId, $linkId, $provider, self::STATUS_ERROR, 0, ['error' => $e->getMessage()], $schemaHash, $e->getMessage(), false);

			return [
				'linkId' => $linkId,
				'provider' => $provider,
				'status' => self::STATUS_ERROR,
				'error' => $e->getMessage(),
			];
		}
	}

	/**
	 * Non-destructively creates missing GA4 custom dimensions/metrics or merges
	 * missing GTM workspace variables, triggers, and tags. Never auto-publishes GTM.
	 *
	 * @return array<string, mixed>
	 */
	public function applySync(int $linkId): array
	{
		[$link, $account] = $this->loadLinkAndAccount($linkId);
		$provider = $account->getProvider();
		$siteId = $link->getSiteId();

		if (ConnectedAccount::STATUS_CONNECTED !== $account->getStatus()) {
			throw new \RuntimeException('Connected account is not OAuth-connected. Use the manual walkthrough or GTM JSON export instead.');
		}

		$definitions = $this->collectExpectedSchema($siteId);
		$schemaHash = $this->computeSchemaHash($definitions);
		$accessToken = $this->tokenManager->getValidAccessToken($account);
		$created = [];

		try {
			if (GoogleAnalyticsConnectedAccountProvider::KEY === $provider) {
				$propertyPath = $this->resolveGa4PropertyPath($link, $account, $accessToken);
				$remoteDims = $this->ga4Provider->listCustomDimensions($accessToken, $propertyPath);
				$remoteMetrics = $this->ga4Provider->listCustomMetrics($accessToken, $propertyPath);
				$diff = $this->diffGa4($definitions, $remoteDims, $remoteMetrics);

				foreach ($diff['missingDimensions'] as $dim) {
					$this->ga4Provider->createCustomDimension(
						$accessToken,
						$propertyPath,
						(string) $dim['name'],
						(string) $dim['displayName'],
						(string) ($dim['scope'] ?? 'EVENT'),
						is_string($dim['description'] ?? null) ? $dim['description'] : null,
					);
					$created[] = 'dimension:'.$dim['name'];
				}

				foreach ($diff['missingMetrics'] as $metric) {
					$this->ga4Provider->createCustomMetric(
						$accessToken,
						$propertyPath,
						(string) $metric['name'],
						(string) $metric['displayName'],
						(string) ($metric['unit'] ?? 'STANDARD'),
						is_string($metric['description'] ?? null) ? $metric['description'] : null,
					);
					$created[] = 'metric:'.$metric['name'];
				}

				$this->upsertSyncState($siteId, $linkId, $provider, self::STATUS_IN_SYNC, 0, ['created' => $created], $schemaHash, null, true);

				return [
					'linkId' => $linkId,
					'provider' => $provider,
					'status' => self::STATUS_IN_SYNC,
					'created' => $created,
				];
			}

			if (GoogleTagManagerConnectedAccountProvider::KEY === $provider) {
				$workspacePath = $this->gtmProvider->resolveDefaultWorkspacePath($account, $accessToken, $link->getResourceId());
				if (null === $workspacePath) {
					throw new \RuntimeException('Could not resolve default GTM workspace for container '.$link->getResourceId().'.');
				}
				$remoteState = $this->gtmProvider->listWorkspaceState($accessToken, $workspacePath);
				$diff = $this->diffGtm($definitions, $remoteState);

				$measurementVarName = 'iikiti - GA4 Measurement ID';
				$hasMeasurementVar = false;
				foreach ($remoteState['variables'] as $existingVar) {
					if (($existingVar['name'] ?? null) === $measurementVarName) {
						$hasMeasurementVar = true;
						break;
					}
				}
				if (!$hasMeasurementVar) {
					$ga4MeasurementId = null;
					foreach ($this->siteLinks->findBySite($siteId) as $otherLink) {
						$otherAccount = $this->accounts->find($otherLink->getAccountId());
						if ($otherAccount instanceof ConnectedAccount && GoogleAnalyticsConnectedAccountProvider::KEY === $otherAccount->getProvider()) {
							$ga4MeasurementId = $otherLink->getResourceId();
							break;
						}
					}
					$this->gtmProvider->createWorkspaceVariable($accessToken, $workspacePath, [
						'name' => $measurementVarName,
						'type' => 'c',
						'parameter' => [
							['type' => 'TEMPLATE', 'key' => 'value', 'value' => (null !== $ga4MeasurementId && '' !== $ga4MeasurementId) ? $ga4MeasurementId : 'G-XXXXXXXXXX'],
						],
					]);
					$created[] = 'variable:'.$measurementVarName;
				}

				foreach ($diff['missingVariables'] as $var) {
					$this->gtmProvider->createWorkspaceVariable($accessToken, $workspacePath, [
						'name' => $var['name'],
						'type' => 'v',
						'parameter' => [
							['type' => 'INTEGER', 'key' => 'dataLayerVersion', 'value' => '2'],
							['type' => 'BOOLEAN', 'key' => 'setDefaultValue', 'value' => 'false'],
							['type' => 'TEMPLATE', 'key' => 'name', 'value' => $var['parameterName']],
						],
					]);
					$created[] = 'variable:'.$var['name'];
				}

				$triggerIdsByEvent = [];
				foreach ($remoteState['triggers'] as $existingTrigger) {
					if (is_string($existingTrigger['name'] ?? null) && is_string($existingTrigger['triggerId'] ?? null)) {
						$triggerIdsByEvent[$existingTrigger['name']] = $existingTrigger['triggerId'];
					}
				}

				foreach ($diff['missingTriggers'] as $eventName) {
					$triggerName = $this->gtmExportGenerator->triggerNameForEvent($eventName);
					$createdTrigger = $this->gtmProvider->createWorkspaceTrigger($accessToken, $workspacePath, [
						'name' => $triggerName,
						'type' => 'CUSTOM_EVENT',
						'customEventFilter' => [[
							'type' => 'EQUALS',
							'parameter' => [
								['type' => 'TEMPLATE', 'key' => 'arg0', 'value' => '{{_event}}'],
								['type' => 'TEMPLATE', 'key' => 'arg1', 'value' => $eventName],
							],
						]],
					]);
					if (is_string($createdTrigger['triggerId'] ?? null)) {
						$triggerIdsByEvent[$triggerName] = $createdTrigger['triggerId'];
					}
					$created[] = 'trigger:'.$triggerName;
				}

				$defsByEvent = [];
				foreach ($definitions as $def) {
					$defsByEvent[$def->eventName] = $def;
				}

				foreach ($diff['missingTags'] as $eventName) {
					$triggerName = $this->gtmExportGenerator->triggerNameForEvent($eventName);
					$triggerId = $triggerIdsByEvent[$triggerName] ?? null;
					if (null === $triggerId) {
						continue;
					}
					$tagName = $this->gtmExportGenerator->tagNameForEvent($eventName);
					$tagParams = [
						['type' => 'TEMPLATE', 'key' => 'eventName', 'value' => $eventName],
						['type' => 'TEMPLATE', 'key' => 'measurementIdOverride', 'value' => '{{'.$measurementVarName.'}}'],
					];
					$def = $defsByEvent[$eventName] ?? null;
					if ($def instanceof AnalyticsDefinitionRequirement && [] !== $def->parameters) {
						$eventSettings = [];
						foreach ($def->parameters as $param) {
							$eventSettings[] = [
								'type' => 'MAP',
								'map' => [
									['type' => 'TEMPLATE', 'key' => 'name', 'value' => $param['name']],
									['type' => 'TEMPLATE', 'key' => 'value', 'value' => '{{'.$this->gtmExportGenerator->variableNameForParameter($param['name']).'}}'],
								],
							];
						}
						$tagParams[] = ['type' => 'LIST', 'key' => 'eventSettingsTable', 'list' => $eventSettings];
					}

					$this->gtmProvider->createWorkspaceTag($accessToken, $workspacePath, [
						'name' => $tagName,
						'type' => 'gaawe',
						'parameter' => $tagParams,
						'firingTriggerId' => [$triggerId],
						'tagFiringOption' => 'ONCE_PER_EVENT',
					]);
					$created[] = 'tag:'.$tagName;
				}

				$this->upsertSyncState($siteId, $linkId, $provider, self::STATUS_IN_SYNC, 0, ['created' => $created, 'note' => 'Merged into GTM workspace; review in Preview mode and publish manually.'], $schemaHash, null, true);

				return [
					'linkId' => $linkId,
					'provider' => $provider,
					'status' => self::STATUS_IN_SYNC,
					'created' => $created,
					'publishRequired' => true,
					'note' => 'Changes were merged into your GTM workspace without auto-publishing. Preview and publish in Google Tag Manager.',
				];
			}

			throw new \InvalidArgumentException('Provider '.$provider.' does not support analytics schema sync.');
		} catch (\Throwable $e) {
			$this->upsertSyncState($siteId, $linkId, $provider, self::STATUS_ERROR, 0, ['created' => $created, 'error' => $e->getMessage()], $schemaHash, $e->getMessage(), false);
			throw $e;
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	public function buildWalkthrough(int $linkId): array
	{
		[$link, $account] = $this->loadLinkAndAccount($linkId);
		$provider = $account->getProvider();
		$siteId = $link->getSiteId();
		$definitions = $this->collectExpectedSchema($siteId);
		$syncState = $this->getSyncState($linkId);
		$isOAuth = ConnectedAccount::STATUS_CONNECTED === $account->getStatus();

		return [
			'linkId' => $linkId,
			'siteId' => $siteId,
			'provider' => $provider,
			'resourceId' => $link->getResourceId(),
			'mode' => $isOAuth ? 'oauth' : 'manual',
			'syncState' => $syncState,
			'expectedSchemaCount' => count($definitions),
			'expectedSchema' => array_map(static fn (AnalyticsDefinitionRequirement $d): array => $d->toArray(), $definitions),
			'oauthSteps' => $isOAuth ? [
				'Click "Check for Changes" to compare iikiti events/parameters with your live '.$provider.' configuration.',
				'Review any missing dimensions, metrics, variables, triggers, or tags.',
				'Click "Apply Sync" to non-destructively create missing items.',
				GoogleTagManagerConnectedAccountProvider::KEY === $provider ?
					'Open Google Tag Manager, test in Preview mode, and publish your workspace.' :
					'Open GA4 DebugView and submit a test form to verify parameters arrive.',
			] : [],
			'manualFallback' => $this->gtmExportGenerator->buildManualInstructions($provider, $definitions, $link->getResourceId()),
			'gtmExportUrl' => GoogleTagManagerConnectedAccountProvider::KEY === $provider ?
				sprintf('/api/admin/connected-accounts/site-links/%d/gtm-export.json', $linkId) :
				null,
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	public function buildGtmExportForLink(int $linkId): array
	{
		[$link, $account] = $this->loadLinkAndAccount($linkId);
		$siteId = $link->getSiteId();
		$definitions = $this->collectExpectedSchema($siteId);

		$ga4MeasurementId = null;
		foreach ($this->siteLinks->findBySite($siteId) as $otherLink) {
			$otherAccount = $this->accounts->find($otherLink->getAccountId());
			if ($otherAccount instanceof ConnectedAccount && GoogleAnalyticsConnectedAccountProvider::KEY === $otherAccount->getProvider()) {
				$ga4MeasurementId = $otherLink->getResourceId();
				break;
			}
		}

		return $this->gtmExportGenerator->generateContainerJson(
			definitions: $definitions,
			containerPublicId: $link->getResourceId(),
			ga4MeasurementId: $ga4MeasurementId,
		);
	}

	public function markSiteNeedsReview(int $siteId, string $reason): int
	{
		$definitions = $this->collectExpectedSchema($siteId);
		$schemaHash = $this->computeSchemaHash($definitions);
		$updated = 0;

		foreach ($this->siteLinks->findBySite($siteId) as $link) {
			$account = $this->accounts->find($link->getAccountId());
			if (!$account instanceof ConnectedAccount) {
				continue;
			}
			$provider = $account->getProvider();
			if (!in_array($provider, [GoogleAnalyticsConnectedAccountProvider::KEY, GoogleTagManagerConnectedAccountProvider::KEY], true)) {
				continue;
			}

			$linkId = (int) $link->getId();
			$this->upsertSyncState(
				siteId: $siteId,
				linkId: $linkId,
				provider: $provider,
				status: self::STATUS_NEEDS_REVIEW,
				missingCount: 0,
				diff: ['reason' => $reason],
				schemaHash: $schemaHash,
				alertMessage: $reason,
				markSynced: false,
			);
			++$updated;
		}

		return $updated;
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function listAlerts(?int $siteId = null): array
	{
		$table = $this->tableNames->resolve('connected_account_sync_states');
		$sql = sprintf('SELECT * FROM %s WHERE status IN (:s1, :s2, :s3)', $table);
		$params = [
			's1' => self::STATUS_NEEDS_REVIEW,
			's2' => self::STATUS_DRIFT_DETECTED,
			's3' => self::STATUS_ERROR,
		];
		if (null !== $siteId) {
			$sql .= ' AND site_id = :siteId';
			$params['siteId'] = $siteId;
		}
		$sql .= ' ORDER BY updated_at DESC';

		return $this->connection->fetchAllAssociative($sql, $params);
	}

	/**
	 * @return array{checked: int, driftDetected: int, errors: int}
	 */
	public function checkAllSiteLinks(?int $siteId = null): array
	{
		$links = null !== $siteId ?
			$this->siteLinks->findBySite($siteId) :
			$this->siteLinks->findAll();

		$checked = 0;
		$driftDetected = 0;
		$errors = 0;

		foreach ($links as $link) {
			$account = $this->accounts->find($link->getAccountId());
			if (!$account instanceof ConnectedAccount) {
				continue;
			}
			if (!in_array($account->getProvider(), [GoogleAnalyticsConnectedAccountProvider::KEY, GoogleTagManagerConnectedAccountProvider::KEY], true)) {
				continue;
			}

			$result = $this->inspectSiteLink((int) $link->getId());
			++$checked;
			if (self::STATUS_DRIFT_DETECTED === ($result['status'] ?? null)) {
				++$driftDetected;
			} elseif (self::STATUS_ERROR === ($result['status'] ?? null)) {
				++$errors;
			}
		}

		return [
			'checked' => $checked,
			'driftDetected' => $driftDetected,
			'errors' => $errors,
		];
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function getSyncState(int $linkId): ?array
	{
		$table = $this->tableNames->resolve('connected_account_sync_states');
		$row = $this->connection->fetchAssociative(
			sprintf('SELECT * FROM %s WHERE site_link_id = :linkId', $table),
			['linkId' => $linkId]
		);

		return false === $row ? null : $row;
	}

	/**
	 * @return array{0: ConnectedAccountSiteLink, 1: ConnectedAccount}
	 */
	private function loadLinkAndAccount(int $linkId): array
	{
		$link = $this->siteLinks->find($linkId);
		if (!$link instanceof ConnectedAccountSiteLink) {
			throw new \InvalidArgumentException('Connected account site link #'.$linkId.' not found.');
		}
		$account = $this->accounts->find($link->getAccountId());
		if (!$account instanceof ConnectedAccount) {
			throw new \InvalidArgumentException('Connected account #'.$link->getAccountId().' not found.');
		}

		return [$link, $account];
	}

	private function resolveGa4PropertyPath(ConnectedAccountSiteLink $link, ConnectedAccount $account, string $accessToken): string
	{
		foreach ($this->ga4Provider->listResources($account, $accessToken) as $res) {
			if ($res->resourceId === $link->getResourceId() && is_string($res->metadata['property'] ?? null)) {
				return $res->metadata['property'];
			}
		}

		throw new \RuntimeException('Could not resolve GA4 property for measurement ID '.$link->getResourceId().'.');
	}

	/**
	 * @param array<string, mixed> $diff
	 */
	private function upsertSyncState(
		int $siteId,
		int $linkId,
		string $provider,
		string $status,
		int $missingCount,
		array $diff,
		string $schemaHash,
		?string $alertMessage,
		bool $markSynced,
	): void {
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
		$diffJson = (string) json_encode($diff, JSON_UNESCAPED_SLASHES);

		$table = $this->tableNames->resolve('connected_account_sync_states');
		$this->connection->executeStatement(sprintf(<<<'SQL'
				INSERT INTO %s
					(site_id, site_link_id, provider, status, missing_count, diff_snapshot, schema_hash, last_checked_at, last_synced_at, alert_message, updated_at)
				VALUES
					(:siteId, :linkId, :provider, :status, :missingCount, :diffSnapshot::jsonb, :schemaHash, :lastCheckedAt, :lastSyncedAt, :alertMessage, :updatedAt)
				ON CONFLICT (site_link_id) DO UPDATE SET
					status = EXCLUDED.status,
					missing_count = EXCLUDED.missing_count,
					diff_snapshot = EXCLUDED.diff_snapshot,
					schema_hash = EXCLUDED.schema_hash,
					last_checked_at = EXCLUDED.last_checked_at,
					last_synced_at = COALESCE(EXCLUDED.last_synced_at, %s.last_synced_at),
					alert_message = EXCLUDED.alert_message,
					updated_at = EXCLUDED.updated_at
			SQL, $table, $table), [
			'siteId' => $siteId,
			'linkId' => $linkId,
			'provider' => $provider,
			'status' => $status,
			'missingCount' => $missingCount,
			'diffSnapshot' => $diffJson,
			'schemaHash' => $schemaHash,
			'lastCheckedAt' => $now,
			'lastSyncedAt' => $markSynced ? $now : null,
			'alertMessage' => $alertMessage,
			'updatedAt' => $now,
		]);
	}
}
