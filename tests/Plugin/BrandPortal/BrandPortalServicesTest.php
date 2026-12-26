<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\BrandPortal;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\DigitalAsset\ImageEdit\ImageEditRenderer;
use iikiti\CMS\DigitalAsset\Publish\DigitalAssetDeliveryGuardInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\UploadedDigitalAsset;
use iikiti\CMS\Mail\EmailSenderInterface;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Service\AssetStreamResponseFactory;
use iikiti\CMS\Storage\AssetStorageInterface;
use iikiti\Extension\BrandPortal\DigitalAsset\BrandPortalAssetUsageExtractor;
use iikiti\Extension\BrandPortal\Entity\BrandDownloadRequest;
use iikiti\Extension\BrandPortal\Entity\BrandPortal;
use iikiti\Extension\BrandPortal\Service\BrandDerivativeRenderer;
use iikiti\Extension\BrandPortal\Service\BrandKitResolver;
use iikiti\Extension\BrandPortal\Service\BrandZipBundleBuilder;
use iikiti\Extension\BrandPortal\Service\DownloadRequestWorkflowService;
use iikiti\Extension\BrandPortal\Service\ShareLinkAccessService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

final class BrandPortalServicesTest extends TestCase
{
	public function testSanitizeMarkdownStripsRawHtmlAndUnsafeLinks(): void
	{
		$md = "# Brand Guide\n<script>alert(1)</script>\n[Bad](javascript:alert(1)) [Good](https://example.com) **bold**";
		$html = BrandKitResolver::sanitizeMarkdownToHtml($md);

		self::assertStringContainsString('<h1>Brand Guide</h1>', $html);
		self::assertStringNotContainsString('<script>', $html);
		self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
		self::assertStringNotContainsString('href="javascript:', $html);
		self::assertStringContainsString('<a href="https://example.com" rel="noopener noreferrer">Good</a>', $html);
		self::assertStringContainsString('<strong>bold</strong>', $html);
	}

	public function testShareLinkAccessServiceHashesTokensAndBindsUnlockCookieToPasscodeAndExpiry(): void
	{
		$connection = $this->createStub(Connection::class);
		$service = new ShareLinkAccessService(
			$this->createStub(EntityManagerInterface::class),
			$connection,
			new DatabaseTableNameResolver($connection, 'public'),
			'test-secret-key',
		);

		$token = ShareLinkAccessService::generateToken();
		self::assertGreaterThanOrEqual(40, strlen($token));
		self::assertSame(hash('sha256', $token), ShareLinkAccessService::hashToken($token));

		$hash1 = ShareLinkAccessService::hashPasscode('first-pass');
		$hash2 = ShareLinkAccessService::hashPasscode('second-pass');
		self::assertTrue($service->verifyPasscode('first-pass', $hash1));
		self::assertFalse($service->verifyPasscode('wrong', $hash1));

		$cookie = $service->createUnlockCookie(1, 'share', 42, $hash1, true);
		self::assertTrue($cookie->isHttpOnly());
		self::assertTrue($cookie->isSecure());
		self::assertSame('/api/public/brand-portal', $cookie->getPath());
		self::assertSame(0, $cookie->getExpiresTime()); // Session cookie matching plugin.json

		$req = Request::create('https://example.com/api/public/brand-portal/share/x');
		$req->cookies->set($cookie->getName(), (string) $cookie->getValue());

		self::assertTrue($service->isUnlocked($req, 1, 'share', 42, $hash1));
		self::assertFalse($service->isUnlocked($req, 1, 'share', 42, $hash2));
		self::assertFalse($service->isUnlocked($req, 2, 'share', 42, $hash1));

		// Expired server-side timestamp inside cookie value is rejected.
		[$_, $mac] = explode('.', (string) $cookie->getValue(), 2);
		$req->cookies->set($cookie->getName(), (time() - 10).'.'.$mac);
		self::assertFalse($service->isUnlocked($req, 1, 'share', 42, $hash1));
	}

	public function testBrandKitResolverFailsClosedOnPrivateCrossTenantAndGuardedAssets(): void
	{
		$site1 = $this->siteWithId(1);

		$resolver = new BrandKitResolver(
			$this->createStub(EntityManagerInterface::class),
			new \ReflectionClass(PluginActivationChecker::class)->newInstanceWithoutConstructor(),
		);

		// Private asset is ALWAYS denied for anonymous external visitors even if site-granted.
		$private = new UploadedDigitalAsset('Secret', 'image/png', 'secret.png');
		$private->setVisibility('private');
		$private->getAccessSites()->add($site1);
		self::assertFalse($resolver->isAssetPermittedForSite($private, $site1));

		// Cross-tenant public asset without grant is denied.
		$otherSiteAsset = new UploadedDigitalAsset('Other', 'image/png', 'other.png');
		$otherSiteAsset->setVisibility('public');
		$otherSiteAsset->setSiteId(2);
		self::assertFalse($resolver->isAssetPermittedForSite($otherSiteAsset, $site1));

		// Same-site public asset is allowed.
		$sameSiteAsset = new UploadedDigitalAsset('Mine', 'image/png', 'mine.png');
		$sameSiteAsset->setVisibility('public');
		$sameSiteAsset->setSiteId(1);
		self::assertTrue($resolver->isAssetPermittedForSite($sameSiteAsset, $site1));

		// Delivery guard blocks quarantined asset.
		$blockingGuard = new class implements DigitalAssetDeliveryGuardInterface {
			public function assertCanDeliver(
				AbstractDigitalAsset $asset,
				?string $checksum = null,
				?int $versionNumber = null,
				?\iikiti\CMS\Entity\Object\User $actor = null,
			): void {
				throw new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException('quarantined');
			}
		};
		$guardedResolver = new BrandKitResolver(
			$this->createStub(EntityManagerInterface::class),
			new \ReflectionClass(PluginActivationChecker::class)->newInstanceWithoutConstructor(),
			deliveryGuards: [$blockingGuard],
		);
		self::assertFalse($guardedResolver->isAssetPermittedForSite($sameSiteAsset, $site1));
	}

	public function testBrandKitResolverIsAssetInPortalChecksLogoAssets(): void
	{
		$portal = new BrandPortal(1, 'press', 'Press Kit');
		$portal->setLogoAssets([['assetId' => 77, 'label' => 'Primary']]);
		$portal->setFeaturedCollectionIds([]);

		$resolver = new BrandKitResolver(
			$this->createStub(EntityManagerInterface::class),
			new \ReflectionClass(PluginActivationChecker::class)->newInstanceWithoutConstructor(),
		);

		self::assertTrue($resolver->isAssetInPortal(77, $portal));
		self::assertFalse($resolver->isAssetInPortal(99, $portal));
	}

	public function testBrandDerivativeRendererEnforcesPresetAllowlistAndFailsClosedWhenWatermarkFails(): void
	{
		$storage = $this->createStub(AssetStorageInterface::class);
		$storage->method('exists')->willReturn(false);
		$storage->method('readStream')->willReturn(null);

		$renderer = new BrandDerivativeRenderer(
			$storage,
			new AssetStreamResponseFactory($storage),
			new ImageEditRenderer(),
			new LockFactory(new InMemoryStore()),
		);

		$preset = $renderer->resolveAllowedPreset('web_png_1200', BrandPortal::DEFAULT_PRESETS, ['web_png_1200']);
		self::assertNotNull($preset);
		self::assertNull($renderer->resolveAllowedPreset('print_hires_3000', BrandPortal::DEFAULT_PRESETS, ['web_png_1200']));
		self::assertNull($renderer->resolveAllowedPreset('custom_99999x99999', BrandPortal::DEFAULT_PRESETS));

		$asset = new UploadedDigitalAsset('Logo', 'image/png', 'logo.png');
		$asset->setChecksum('abc123');
		$asset->setStorageKey('assets/logo.png');
		$key1 = $renderer->buildCacheKey($asset, 1, $preset, false, null);
		$key2 = $renderer->buildCacheKey($asset, 1, $preset, true, ['text' => 'DRAFT']);
		self::assertStringStartsWith('brand-portal/derivatives/1/', $key1);
		self::assertNotSame($key1, $key2);

		// When watermarking is required and rendering fails, MUST fail closed with 503.
		$response = $renderer->createAssetResponse(
			Request::create('https://example.com/preview'),
			$asset,
			1,
			$preset,
			true,
			['text' => 'CONFIDENTIAL'],
			false,
		);
		self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode());
		self::assertSame('no-store', $response->headers->get('CDN-Cache-Control'));
		self::assertSame('noindex, nofollow, noarchive', $response->headers->get('X-Robots-Tag'));
	}

	public function testBrandZipBundleBuilderReturns404WhenEmpty(): void
	{
		$builder = new BrandZipBundleBuilder($this->createStub(AssetStorageInterface::class));
		$response = $builder->buildZipResponse([], 'empty-collection');

		self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
	}

	public function testDownloadRequestWorkflowRejectsNonPendingTransitions(): void
	{
		$connection = $this->createStub(Connection::class);
		$workflow = new DownloadRequestWorkflowService(
			$this->createStub(EntityManagerInterface::class),
			$connection,
			new DatabaseTableNameResolver($connection, 'public'),
			$this->createStub(EmailSenderInterface::class),
			$this->createStub(AuditRecorder::class),
		);

		$req = new BrandDownloadRequest(1, 'Ada', 'ada@example.com', 'Press article');
		$workflow->reject($req, 10, 'Insufficient details');

		$this->expectException(\DomainException::class);
		$workflow->approve($req, 10, 'https://example.com');
	}

	public function testBrandPortalAssetUsageExtractorReportsLogoAndWatermarkAssets(): void
	{
		$extractor = new BrandPortalAssetUsageExtractor();
		$refs = $extractor->extractFromValue([
			'logoAssets' => [
				['assetId' => 11, 'label' => 'Primary'],
				['assetId' => 22, 'label' => 'Mono'],
			],
			'watermarkConfig' => ['assetId' => 33],
		], 'brand_portal');

		self::assertCount(3, $refs);
		self::assertSame(11, $refs[0]['assetId']);
		self::assertSame(22, $refs[1]['assetId']);
		self::assertSame(33, $refs[2]['assetId']);
	}

	private function siteWithId(int $id): Site
	{
		$site = new Site();
		$ref = new \ReflectionProperty($site, 'id');
		$ref->setValue($site, $id);

		return $site;
	}
}
