<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\DamEnrichment;

use iikiti\CMS\Entity\Object\UploadedDigitalAsset;
use iikiti\CMS\Service\AssetStorage;
use iikiti\Extension\DamEnrichment\Ocr\HybridOcrService;
use iikiti\Extension\DamEnrichment\Ocr\LocalTesseractOcrExtractor;
use iikiti\Extension\DamEnrichment\Ocr\OcrResult;
use iikiti\Extension\DamEnrichment\Ocr\VisionLlmOcrExtractor;
use iikiti\Extension\DamEnrichment\Provider\AiEnrichmentProviderInterface;
use iikiti\Extension\DamEnrichment\Provider\EnrichmentInput;
use iikiti\Extension\DamEnrichment\Provider\EnrichmentOutput;
use iikiti\Extension\DamEnrichment\Service\DamEnrichmentConfig;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class HybridOcrServiceTest extends TestCase
{
	private string $storageDir;

	protected function setUp(): void
	{
		$this->storageDir = sys_get_temp_dir().'/iikiti_hybrid_ocr_test_'.bin2hex(random_bytes(6));
		(new Filesystem())->mkdir($this->storageDir);
	}

	protected function tearDown(): void
	{
		(new Filesystem())->remove($this->storageDir);
	}

	public function testSkipsOcrWhenPdfAlreadyHasSufficientTextLayer(): void
	{
		$storage = new AssetStorage($this->storageDir);
		$temp = $storage->createTemporaryPath('application/pdf');
		file_put_contents($temp, '%PDF-1.4 fake');
		$key = $storage->storeTemporaryFile($temp, 'application/pdf');

		$asset = new UploadedDigitalAsset('Report.pdf', 'application/pdf', 'tok1');
		$asset->setStorageKey($key);
		$asset->setExtractedText(str_repeat('Quarterly revenue grew by 15 percent. ', 5));

		$localExtractor = new class extends LocalTesseractOcrExtractor {
			public bool $ocrCalled = false;

			public function renderPdfPages(string $pdfPath, int $maxPages): array
			{
				return ['tempDir' => sys_get_temp_dir().'/nonexistent_'.bin2hex(random_bytes(4)), 'pages' => []];
			}

			public function ocrPages(array $pagePaths, string $languages, int $maxBytes, int $deadlineSeconds = 120): string
			{
				$this->ocrCalled = true;

				return '';
			}
		};

		$service = new HybridOcrService($storage, $localExtractor, new VisionLlmOcrExtractor());
		$result = $service->extract($asset, new DamEnrichmentConfig(scannedPdfMinChars: 50));

		self::assertFalse($localExtractor->ocrCalled);
		self::assertSame(OcrResult::ENGINE_NONE, $result->engine);
		self::assertNull($result->ocrText);
		self::assertNotNull($result->textExcerpt);
	}

	public function testUsesVisionLlmOcrForScannedPdfWhenEnabled(): void
	{
		$storage = new AssetStorage($this->storageDir);
		$temp = $storage->createTemporaryPath('application/pdf');
		file_put_contents($temp, '%PDF-1.4 scanned');
		$key = $storage->storeTemporaryFile($temp, 'application/pdf');

		$asset = new UploadedDigitalAsset('Scan.pdf', 'application/pdf', 'tok2');
		$asset->setStorageKey($key);

		$tempDir = $this->storageDir.'/rendered';
		(new Filesystem())->mkdir($tempDir);
		$page1 = $tempDir.'/page-1.png';
		file_put_contents($page1, 'fake-png-bytes');

		$localExtractor = new class($tempDir, $page1) extends LocalTesseractOcrExtractor {
			public function __construct(private readonly string $dir, private readonly string $page)
			{
				parent::__construct();
			}

			public function extractPdfTextLayer(string $pdfPath, int $maxPages, int $maxBytes = 500000): string
			{
				return '';
			}

			public function renderPdfPages(string $pdfPath, int $maxPages): array
			{
				return ['tempDir' => $this->dir, 'pages' => [$this->page]];
			}
		};

		$provider = new class implements AiEnrichmentProviderInterface {
			public function supportsProvider(string $provider): bool
			{
				return true;
			}

			public function enrich(EnrichmentInput $input, DamEnrichmentConfig $config): EnrichmentOutput
			{
				return new EnrichmentOutput([], [], []);
			}

			public function extractOcrText(string $imageBytes, string $mimeType, DamEnrichmentConfig $config): ?string
			{
				return 'Scanned invoice total: $250.00';
			}

			public function testConnection(DamEnrichmentConfig $config): void
			{
			}
		};

		$service = new HybridOcrService($storage, $localExtractor, new VisionLlmOcrExtractor());
		$result = $service->extract(
			$asset,
			new DamEnrichmentConfig(ocrMode: DamEnrichmentConfig::OCR_MODE_VISION_LLM),
			$provider,
			allowExternalAi: true,
		);

		self::assertSame(OcrResult::ENGINE_VISION_LLM, $result->engine);
		self::assertStringContainsString('Scanned invoice total: $250.00', (string) $result->ocrText);
	}
}
