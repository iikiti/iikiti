<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\SemanticSearch;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\AssetWorkflowDefinition;
use iikiti\CMS\Entity\DigitalAssetVariant;
use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Entity\Object\UploadedDigitalAsset;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Plugin\PluginManifest;
use iikiti\CMS\Plugin\PluginRegistry;
use iikiti\CMS\Registry\ApplicationRegistry;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\DigitalAssetVariantRepository;
use iikiti\CMS\Repository\Object\ApplicationRepository;
use iikiti\CMS\Service\AssetStorage;
use iikiti\CMS\Service\Configuration;
use iikiti\Extension\SemanticSearch\Processor\VisualCaptionAssetProcessor;
use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfig;
use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfigResolver;
use iikiti\Extension\SemanticSearch\Vision\ImageCaptionerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class VisualCaptionAssetProcessorTest extends TestCase
{
	private string $storageDir;
	private Filesystem $filesystem;

	protected function setUp(): void
	{
		$this->storageDir = dirname(__DIR__, 3).'/var/test-vision-'.bin2hex(random_bytes(6));
		$this->filesystem = new Filesystem();
		$this->filesystem->mkdir($this->storageDir, 0o700);
	}

	protected function tearDown(): void
	{
		$this->filesystem->remove($this->storageDir);
	}

	public function testSupportsWildcardImageMimePattern(): void
	{
		$processor = $this->createProcessor(false, false, new class implements ImageCaptionerInterface {
			public function supportsProvider(string $provider): bool
			{
				return true;
			}

			public function caption(string $imageBytes, string $mimeType, SemanticSearchConfig $config): ?string
			{
				return null;
			}
		});

		self::assertTrue($processor->supportsMimePattern('image/*'));
		self::assertTrue($processor->supportsMimePattern('image/jpeg'));
		self::assertFalse($processor->supportsMimePattern('application/pdf'));
	}

	public function testNoOpWhenVisionDisabledAndSkipsPrivateAssetsUnlessOptedIn(): void
	{
		$captioner = $this->createSpyCaptioner();

		$storage = new AssetStorage($this->storageDir, $this->filesystem);
		$key = 'ab/'.str_repeat('a', 64).'.jpg';
		$path = $storage->pathFor($key);
		$this->filesystem->mkdir(dirname($path), 0o700);
		file_put_contents($path, 'fake-jpeg-bytes');

		$asset = new UploadedDigitalAsset('Retreat', 'image/jpeg', str_repeat('b', 64));
		(new \ReflectionProperty(\iikiti\CMS\Entity\DbObject::class, 'id'))->setValue($asset, 51);
		$asset->setStorageKey($key);
		$asset->setSize(15);
		$asset->setVisibility('private');

		$workflow = new AssetWorkflowDefinition('semantic-image-caption', 'Caption', 'semantic_image_caption', 'image/*');

		// Disabled by default -> zero calls
		$disabledProcessor = $this->createProcessor(false, false, $captioner, $storage);
		$disabledProcessor->process($asset, $workflow);
		self::assertCount(0, $captioner);

		// Enabled, but private asset -> skipped when captionPrivateAssets=false
		$publicOnlyProcessor = $this->createProcessor(true, false, $captioner, $storage);
		$publicOnlyProcessor->process($asset, $workflow);
		self::assertCount(0, $captioner);

		// Make public + add AVIF variant (must be skipped) and JPEG thumbnail variant (must be selected)
		$asset->setVisibility('public');
		$avifKey = 'ab/'.str_repeat('c', 64).'.avif';
		$thumbKey = 'ab/'.str_repeat('d', 64).'.jpg';
		file_put_contents($storage->pathFor($avifKey), 'avif-bytes');
		file_put_contents($storage->pathFor($thumbKey), 'thumb-jpeg-bytes');

		$variantRepo = self::createStub(DigitalAssetVariantRepository::class);
		$variantRepo->method('findByAsset')->willReturn([
			new DigitalAssetVariant($asset, 'thumb_avif', $avifKey, 'image/avif', 5, 400, 300),
			new DigitalAssetVariant($asset, 'thumb_jpg', $thumbKey, 'image/jpeg', 16, 400, 300),
		]);

		$publicWithVariants = $this->createProcessor(true, false, $captioner, $storage, $variantRepo);
		$publicWithVariants->process($asset, $workflow);
		self::assertCount(1, $captioner);
		self::assertSame('Outdoor team retreat photo', $asset->getProperties()->get(VisualCaptionAssetProcessor::PROPERTY_NAME)?->getValue());
	}

	private function createSpyCaptioner(): ImageCaptionerInterface&\Countable
	{
		return new class implements ImageCaptionerInterface, \Countable {
			/** @var int<0, max> */
			private int $calls = 0;

			public function count(): int
			{
				return $this->calls;
			}

			public function supportsProvider(string $provider): bool
			{
				return true;
			}

			public function caption(string $imageBytes, string $mimeType, SemanticSearchConfig $config): string
			{
				++$this->calls;

				return 'Outdoor team retreat photo';
			}
		};
	}

	private function createProcessor(
		bool $visionEnabled,
		bool $captionPrivate,
		ImageCaptionerInterface $captioner,
		?AssetStorage $storage = null,
		?DigitalAssetVariantRepository $variantRepo = null,
	): VisualCaptionAssetProcessor {
		$app = new Application();
		$config = new Configuration([
			'plugins' => [
				'configuration' => [
					SemanticSearchConfig::PLUGIN_SLUG => [
						'provider' => 'openai',
						'dimensions' => 64,
						'visionCaptioningEnabled' => $visionEnabled,
						'captionPrivateAssets' => $captionPrivate,
					],
				],
			],
		]);
		$config->enablePlugin(SemanticSearchConfig::PLUGIN_SLUG);
		$app->setConfiguration($config);

		$appRepo = self::createStub(ApplicationRepository::class);
		$appRepo->method('findOneBy')->willReturn($app);

		$registry = new PluginRegistry();
		$registry->add(new PluginManifest(
			'Semantic Search',
			SemanticSearchConfig::PLUGIN_SLUG,
			'iikiti\\Extension\\SemanticSearch',
			'iikiti\\Extension\\SemanticSearch\\SemanticSearchBundle',
			'1.0.0',
			'>=1.0.0',
			activationMode: PluginManifest::ACTIVATION_OPT_IN,
			scope: PluginManifest::SCOPE_APPLICATION,
		));

		$checker = new PluginActivationChecker(
			$registry,
			self::createStub(SiteRegistry::class),
			self::createStub(ApplicationRegistry::class),
			$appRepo,
		);
		$resolver = new SemanticSearchConfigResolver(
			self::createStub(ApplicationRegistry::class),
			$appRepo,
			null,
			'openai',
			'',
			'text-embedding-3-small',
			64,
			'sk-test',
		);

		return new VisualCaptionAssetProcessor(
			$storage ?? new AssetStorage($this->storageDir, $this->filesystem),
			self::createStub(EntityManagerInterface::class),
			$resolver,
			$checker,
			[$captioner],
			$variantRepo,
		);
	}
}
