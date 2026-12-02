<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration\Plugin;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Entity\AssetWorkflowDefinition;
use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\UploadedDigitalAsset;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\Role;
use iikiti\CMS\Entity\Workflow\WorkflowInstance;
use iikiti\CMS\Entity\Workflow\WorkflowTask;
use iikiti\CMS\Exception\DigitalAssetPublishBlockedException;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\ApplicationRegistry;
use iikiti\CMS\Secrets\SecretsApi;
use iikiti\CMS\Service\AssetStorage;
use iikiti\CMS\Service\Configuration;
use iikiti\CMS\Service\DigitalAssetBulkActionService;
use iikiti\CMS\Service\DigitalAssetManager;
use iikiti\CMS\Storage\AssetStorageInterface;
use iikiti\CMS\Tests\Support\ContainerServiceTrait;
use iikiti\CMS\Value\LocalizedValue;
use iikiti\CMS\Workflow\Definition\WorkflowDefinitionSynchronizer;
use iikiti\CMS\Workflow\Runtime\WorkflowInstanceManagerInterface;
use iikiti\Extension\DamEnrichment\Entity\DamEnrichmentProposal;
use iikiti\Extension\DamEnrichment\Ocr\HybridOcrService;
use iikiti\Extension\DamEnrichment\Ocr\LocalTesseractOcrExtractor;
use iikiti\Extension\DamEnrichment\Ocr\VisionLlmOcrExtractor;
use iikiti\Extension\DamEnrichment\Processor\AiDamEnrichmentProcessor;
use iikiti\Extension\DamEnrichment\Provider\AiEnrichmentProviderInterface;
use iikiti\Extension\DamEnrichment\Provider\AiEnrichmentProviderRegistry;
use iikiti\Extension\DamEnrichment\Provider\EnrichmentInput;
use iikiti\Extension\DamEnrichment\Provider\EnrichmentOutput;
use iikiti\Extension\DamEnrichment\Repository\DamEnrichmentProposalRepository;
use iikiti\Extension\DamEnrichment\Service\AssetVisualSourceSelector;
use iikiti\Extension\DamEnrichment\Service\DamEnrichmentConfig;
use iikiti\Extension\DamEnrichment\Service\DamEnrichmentConfigResolver;
use iikiti\Extension\DamEnrichment\Service\DamEnrichmentProposalManager;
use iikiti\Extension\DamEnrichment\Service\TargetLocaleResolver;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class DamEnrichmentIntegrationTest extends KernelTestCase
{
	use ContainerServiceTrait;

	private EntityManagerInterface $entityManager;

	protected function setUp(): void
	{
		self::bootKernel();
		$this->entityManager = self::getService(EntityManagerInterface::class);
		$this->entityManager->getConnection()->beginTransaction();
		$this->entityManager->getConnection()->executeStatement('SET LOCAL search_path TO iikiti_iikiti, public');
	}

	protected function tearDown(): void
	{
		if ($this->entityManager->getConnection()->isTransactionActive()) {
			$this->entityManager->getConnection()->rollBack();
		}
		parent::tearDown();
	}

	public function testFullEnrichmentTaskInboxReviewAndPublishGateFlow(): void
	{
		$container = self::getContainer();
		$now = new \DateTimeImmutable();

		// 1. Setup Application with plugin active, enabled, and publish gate on.
		$app = $this->entityManager->getRepository(Application::class)->findOneBy([], ['id' => 'ASC']) ?? new Application();
		if (null === $app->getId()) {
			$app->setSiteId(0);
			$app->setCreatorId(0);
			$app->setCreatedDate($now);
			$app->setProperties(new ArrayCollection());
			$this->entityManager->persist($app);
		}
		$config = $app->getConfiguration();
		$plugins = $config->get('plugins');
		$plugins = is_array($plugins) ? $plugins : [];
		$plugins[DamEnrichmentConfig::PLUGIN_SLUG] = [
			'enabled' => true,
			'provider' => DamEnrichmentConfig::PROVIDER_OLLAMA,
			'endpoint' => 'https://ollama.example.com',
			'model' => 'llava',
			'requireReviewBeforePublish' => true,
			'enrichPrivateAssets' => true,
			'reviewerRoleKey' => 'ROLE_ADMIN',
		];
		$config->set('plugins', $plugins);
		$config->enablePlugin(DamEnrichmentConfig::PLUGIN_SLUG);
		$app->setConfiguration($config);
		$this->entityManager->flush();

		// 2. Setup Site, Admin Role, and Admin User.
		$site = new Site();
		$site->setSiteId(0);
		$site->setCreatorId(0);
		$site->setCreatedDate($now);
		$site->setProperties(new ArrayCollection());
		$site->setProperty('name', 'Enrichment Test Site');
		$site->setConfiguration(new Configuration([
			'locales' => ['default' => 'en-CA', 'content' => ['en-CA', 'fr-CA']],
		]));
		$this->entityManager->persist($site);

		$role = $this->entityManager->getRepository(Role::class)->findOneBy(['value' => 'ROLE_ADMIN']);
		if (!$role instanceof Role) {
			$role = new Role('ROLE_ADMIN');
			$this->entityManager->persist($role);
		}

		$admin = new User();
		$admin->setSiteId(0);
		$admin->setCreatorId(0);
		$admin->setCreatedDate($now);
		$admin->setProperties(new ArrayCollection());
		$admin->setProperty('email', 'enrichment-reviewer-'.bin2hex(random_bytes(4)).'@example.com');
		$admin->setProperty('roles', [0 => ['ROLE_SUPER_ADMIN', 'ROLE_ADMIN']]);
		$this->entityManager->persist($admin);
		$this->entityManager->flush();

		// 3. Synchronize plugin workflow definition (`dam-enrichment-review`).
		$synchronizer = $container->get(WorkflowDefinitionSynchronizer::class);
		$synchronizer->synchronizePluginDefinitions();

		// 4. Create an uploaded image asset.
		/** @var AssetStorage $storage */
		$storage = $container->get(AssetStorageInterface::class);
		$temp = $storage->createTemporaryPath('image/jpeg');
		file_put_contents($temp, 'fake-jpeg-bytes');
		$storageKey = $storage->storeTemporaryFile($temp, 'image/jpeg');

		$asset = new UploadedDigitalAsset('Team Photo', 'image/jpeg', bin2hex(random_bytes(16)));
		$asset->setSite($site);
		$asset->setAccessSites([$site]);
		$asset->setStorageKey($storageKey);
		$asset->setSize(15);
		$asset->setChecksum(hash('sha256', 'fake-jpeg-bytes'));
		$asset->setVisibility(AbstractDigitalAsset::VISIBILITY_PRIVATE);
		$asset->setCreatorId((int) $admin->getId());
		$asset->setCreatedDate($now);
		$this->entityManager->persist($asset);
		$this->entityManager->flush();

		// 5. Run AiDamEnrichmentProcessor with a deterministic mock provider.
		$mockProvider = new class implements AiEnrichmentProviderInterface {
			public function supportsProvider(string $provider): bool
			{
				return true;
			}

			public function enrich(EnrichmentInput $input, DamEnrichmentConfig $config): EnrichmentOutput
			{
				return new EnrichmentOutput(
					alt: ['en-CA' => 'Team collaborating at whiteboard', 'fr-CA' => 'Équipe collaborant au tableau'],
					description: ['en-CA' => 'Colleagues sketching architecture.', 'fr-CA' => 'Collègues dessinant une architecture.'],
					tags: ['teamwork', 'architecture'],
					decorative: false,
					ocrText: 'Sprint Goal',
				);
			}

			public function extractOcrText(string $imageBytes, string $mimeType, DamEnrichmentConfig $config): ?string
			{
				return null;
			}

			public function testConnection(DamEnrichmentConfig $config): void
			{
			}
		};

		$logs = [];
		$logger = new class($logs) extends \Psr\Log\AbstractLogger {
			/** @param list<string> $logs */
			public function __construct(public array &$logs)
			{
			}

			public function log($level, string|\Stringable $message, array $context = []): void
			{
				$this->logs[] = (string) $message;
			}
		};

		$processor = new AiDamEnrichmentProcessor(
			configResolver: $container->get(DamEnrichmentConfigResolver::class),
			activationChecker: $container->get(PluginActivationChecker::class),
			localeResolver: $container->get(TargetLocaleResolver::class),
			visualSelector: $container->get(AssetVisualSourceSelector::class),
			ocrService: new HybridOcrService($storage, new LocalTesseractOcrExtractor(), new VisionLlmOcrExtractor()),
			providerRegistry: new AiEnrichmentProviderRegistry([$mockProvider]),
			proposalManager: $container->get(DamEnrichmentProposalManager::class),
			entityManager: $this->entityManager,
			logger: $logger,
		);

		$processor->process($asset, new AssetWorkflowDefinition('ai-dam-enrichment-images', 'AI DAM Enrichment (Images)', 'ai_dam_enrichment', 'image/*'));

		self::assertSame([], $logs, 'Processor logged errors: '.implode(' | ', $logs));

		// 6. Verify proposal & WorkflowTask exist in Inbox.
		/** @var DamEnrichmentProposalRepository $proposalRepo */
		$proposalRepo = $container->get(DamEnrichmentProposalRepository::class);
		$proposal = $proposalRepo->findActivePendingByAsset($asset->getId());
		self::assertInstanceOf(DamEnrichmentProposal::class, $proposal);
		self::assertNotNull($proposal->getWorkflowInstanceId());
		self::assertSame(['en-CA', 'fr-CA'], $proposal->getTargetLocales());

		/** @var WorkflowInstanceManagerInterface $wfManager */
		$wfManager = $container->get(WorkflowInstanceManagerInterface::class);
		$instance = $wfManager->find($proposal->getWorkflowInstanceId());
		self::assertInstanceOf(WorkflowInstance::class, $instance);

		$tasks = $this->entityManager->getRepository(WorkflowTask::class)->findBy([
			'instance' => $instance,
			'placeKey' => 'pending_review',
			'status' => 'open',
		]);
		self::assertCount(1, $tasks);

		// 7. Verify Publish Guard blocks direct visibility=public update and bulk set_visibility while pending.
		/** @var DigitalAssetManager $assetManager */
		$assetManager = $container->get(DigitalAssetManager::class);
		try {
			$assetManager->update($asset, ['visibility' => 'public'], $admin);
			self::fail('Expected DigitalAssetPublishBlockedException while enrichment review is pending.');
		} catch (DigitalAssetPublishBlockedException $exception) {
			self::assertStringContainsString('pending AI enrichment review', $exception->getReason());
		}

		/** @var DigitalAssetBulkActionService $bulkService */
		$bulkService = $container->get(DigitalAssetBulkActionService::class);
		$bulkResult = $bulkService->execute(DigitalAssetBulkActionService::ACTION_SET_VISIBILITY, [$asset->getId()], ['visibility' => 'public'], $admin);
		self::assertSame([], $bulkResult['succeeded']);
		self::assertCount(1, $bulkResult['failed']);
		self::assertArrayHasKey('details', $bulkResult['failed'][0]);

		// 8. Edit proposal and approve_and_publish via WorkflowInstanceManager.
		/** @var DamEnrichmentProposalManager $proposalManager */
		$proposalManager = $container->get(DamEnrichmentProposalManager::class);
		$proposalManager->updatePendingProposal($proposal, [
			'proposedAlt' => ['en-CA' => 'Edited alt text', 'fr-CA' => 'Texte alternatif modifié'],
		]);

		$wfManager->applyTransition($instance, 'approve_and_publish', $admin, ['reviewNotes' => 'Looks great']);

		$this->entityManager->refresh($asset);
		$this->entityManager->refresh($proposal);

		self::assertSame(DamEnrichmentProposal::STATUS_APPROVED, $proposal->getStatus());
		self::assertSame('public', $asset->getVisibility());
		self::assertInstanceOf(LocalizedValue::class, $asset->getDefaultAlt());
		self::assertSame('Edited alt text', $asset->getDefaultAlt()->getTranslations()['en-CA'] ?? null);
		self::assertSame('Texte alternatif modifié', $asset->getDefaultAlt()->getTranslations()['fr-CA'] ?? null);
		self::assertCount(2, $asset->getTags());

		unset($_ENV['DAM_ENRICHMENT_API_KEY']);
	}
}
