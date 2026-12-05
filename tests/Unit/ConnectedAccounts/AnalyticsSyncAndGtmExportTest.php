<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\ConnectedAccounts;

use Doctrine\DBAL\Connection;
use iikiti\CMS\ConnectedAccounts\Analytics\AnalyticsDefinitionRequirement;
use iikiti\CMS\ConnectedAccounts\Analytics\ConnectedAccountAnalyticsSyncService;
use iikiti\CMS\ConnectedAccounts\ConnectedAccountTokenManager;
use iikiti\CMS\ConnectedAccounts\Gtm\GtmContainerExportGenerator;
use iikiti\CMS\ConnectedAccounts\Provider\GoogleAnalyticsConnectedAccountProvider;
use iikiti\CMS\ConnectedAccounts\Provider\GoogleTagManagerConnectedAccountProvider;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Repository\ConnectedAccountSiteLinkRepository;
use iikiti\CMS\Repository\Object\ConnectedAccountRepository;
use PHPUnit\Framework\TestCase;

final class AnalyticsSyncAndGtmExportTest extends TestCase
{
	private GtmContainerExportGenerator $gtmGenerator;
	private ConnectedAccountAnalyticsSyncService $syncService;

	protected function setUp(): void
	{
		$conn = self::createStub(Connection::class);
		$this->gtmGenerator = new GtmContainerExportGenerator();
		$this->syncService = new ConnectedAccountAnalyticsSyncService(
			connection: $conn,
			tableNames: new DatabaseTableNameResolver($conn),
			siteLinks: self::createStub(ConnectedAccountSiteLinkRepository::class),
			accounts: self::createStub(ConnectedAccountRepository::class),
			tokenManager: (new \ReflectionClass(ConnectedAccountTokenManager::class))->newInstanceWithoutConstructor(),
			ga4Provider: (new \ReflectionClass(GoogleAnalyticsConnectedAccountProvider::class))->newInstanceWithoutConstructor(),
			gtmProvider: (new \ReflectionClass(GoogleTagManagerConnectedAccountProvider::class))->newInstanceWithoutConstructor(),
			gtmExportGenerator: $this->gtmGenerator,
			contributors: [],
		);
	}

	public function testDiffGa4DetectsMissingDimensionsAndMetrics(): void
	{
		$definitions = [
			new AnalyticsDefinitionRequirement(
				eventName: 'form_submit_success',
				displayName: 'Form Submit Success',
				source: 'iikiti_forms_analytics',
				parameters: [
					['name' => 'form_id', 'displayName' => 'Form ID', 'scope' => 'EVENT', 'kind' => 'dimension'],
					['name' => 'form_slug', 'displayName' => 'Form Slug', 'scope' => 'EVENT', 'kind' => 'dimension'],
					['name' => 'quiz_score', 'displayName' => 'Quiz Score', 'scope' => 'EVENT', 'kind' => 'metric', 'unit' => 'STANDARD'],
				],
			),
		];

		$diff = $this->syncService->diffGa4(
			definitions: $definitions,
			remoteDimensions: [['parameterName' => 'form_id']],
			remoteMetrics: [],
		);

		self::assertSame(1, $diff['existingCount']);
		self::assertSame(2, $diff['missingCount']);
		self::assertCount(1, $diff['missingDimensions']);
		self::assertSame('form_slug', $diff['missingDimensions'][0]['name']);
		self::assertCount(1, $diff['missingMetrics']);
		self::assertSame('quiz_score', $diff['missingMetrics'][0]['name']);
	}

	public function testDiffGtmDetectsMissingVariablesTriggersAndTags(): void
	{
		$definitions = [
			new AnalyticsDefinitionRequirement(
				eventName: 'form_start',
				displayName: 'Form Started',
				source: 'iikiti_forms_analytics',
				parameters: [
					['name' => 'form_id', 'displayName' => 'Form ID', 'scope' => 'EVENT', 'kind' => 'dimension'],
				],
			),
			new AnalyticsDefinitionRequirement(
				eventName: 'form_submit_success',
				displayName: 'Form Submit Success',
				source: 'iikiti_forms_analytics',
				parameters: [
					['name' => 'form_id', 'displayName' => 'Form ID', 'scope' => 'EVENT', 'kind' => 'dimension'],
				],
			),
		];

		$diff = $this->syncService->diffGtm(
			definitions: $definitions,
			remoteWorkspaceState: [
				'variables' => [['name' => 'iikiti - DLV - form_id']],
				'triggers' => [['name' => 'iikiti - Event - form_start']],
				'tags' => [],
			],
		);

		self::assertCount(0, $diff['missingVariables']);
		self::assertSame(['form_submit_success'], $diff['missingTriggers']);
		self::assertSame(['form_start', 'form_submit_success'], $diff['missingTags']);
		self::assertSame(3, $diff['missingCount']);
	}

	public function testGenerateContainerJsonProducesValidFormatVersion2(): void
	{
		$definitions = [
			new AnalyticsDefinitionRequirement(
				eventName: 'form_submit_success',
				displayName: 'Form Submit Success',
				source: 'iikiti_forms_analytics',
				parameters: [
					['name' => 'form_id', 'displayName' => 'Form ID', 'scope' => 'EVENT', 'kind' => 'dimension'],
					['name' => 'form_slug', 'displayName' => 'Form Slug', 'scope' => 'EVENT', 'kind' => 'dimension'],
				],
			),
		];

		$json = $this->gtmGenerator->generateContainerJson($definitions, 'GTM-ABC1234', 'G-TEST1234');

		self::assertSame(2, $json['exportFormatVersion']);
		self::assertSame('GTM-ABC1234', $json['containerVersion']['container']['publicId']);
		self::assertCount(3, $json['containerVersion']['variable']); // 1 GA4 Measurement ID + 2 DLV
		self::assertCount(1, $json['containerVersion']['trigger']);
		self::assertSame('CUSTOM_EVENT', $json['containerVersion']['trigger'][0]['type']);
		self::assertCount(1, $json['containerVersion']['tag']);
		self::assertSame('gaawe', $json['containerVersion']['tag'][0]['type']);
	}

	public function testManualInstructionsAndSchemaHashDriftDetection(): void
	{
		$def1 = [
			new AnalyticsDefinitionRequirement(
				eventName: 'form_start',
				displayName: 'Form Started',
				source: 'iikiti_forms_analytics',
				parameters: [
					['name' => 'form_id', 'displayName' => 'Form ID', 'scope' => 'EVENT', 'kind' => 'dimension'],
				],
			),
		];
		$def2 = [
			...$def1,
			new AnalyticsDefinitionRequirement(
				eventName: 'form_submit_success',
				displayName: 'Form Submit Success',
				source: 'iikiti_forms_analytics',
				parameters: [],
			),
		];

		self::assertNotSame(
			$this->syncService->computeSchemaHash($def1),
			$this->syncService->computeSchemaHash($def2),
		);

		$ga4Manual = $this->gtmGenerator->buildManualInstructions('google_analytics', $def1, 'G-TEST1234');
		self::assertSame('google_analytics', $ga4Manual['provider']);
		self::assertCount(1, $ga4Manual['customDimensions']);

		$gtmManual = $this->gtmGenerator->buildManualInstructions('google_tag_manager', $def2, 'GTM-ABC1234');
		self::assertSame('google_tag_manager', $gtmManual['provider']);
		self::assertSame(['form_start', 'form_submit_success'], $gtmManual['events']);
	}
}
