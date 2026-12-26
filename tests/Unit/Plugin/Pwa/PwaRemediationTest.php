<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Plugin\Pwa;

use iikiti\CMS\Cache\Edge\AnonymousLiveResponsePredicate;
use iikiti\CMS\Consent\NullConsentGate;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Plugin\PluginManifest;
use iikiti\CMS\Plugin\PluginRegistry;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Service\Configuration;
use iikiti\CMS\Settings\Schema\SettingsScope;
use iikiti\CMS\Settings\SettingsManager;
use iikiti\CMS\Value\IntranetSiteConfig;
use iikiti\Extension\Pwa\Cache\CachingPresetCatalog;
use iikiti\Extension\Pwa\Cache\PendingPwaCacheInvalidationQueue;
use iikiti\Extension\Pwa\Controller\PwaPublicController;
use iikiti\Extension\Pwa\EventSubscriber\PwaOfflineMarkerSubscriber;
use iikiti\Extension\Pwa\Manifest\WebManifestBuilder;
use iikiti\Extension\Pwa\Settings\PwaSettingsSchemaProvider;
use iikiti\Extension\Pwa\Settings\PwaSettingsValidator;
use iikiti\Extension\Pwa\Web\PwaPageRenderContributor;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class PwaRemediationTest extends TestCase
{
	protected function tearDown(): void
	{
		while (SiteRegistry::hasCurrent()) {
			SiteRegistry::popSite();
		}
	}

	public function testValidatorRejectsUnknownRuleKeysAndPercentEncodedReservedPaths(): void
	{
		$validator = new PwaSettingsValidator();
		$schema = iterator_to_array(new PwaSettingsSchemaProvider()->getSettingsSchemas())[0];

		$errors = $validator->validate($schema, SettingsScope::Site, 1, [
			'precacheUrls' => ['/%61dmin/secret', '/ADMIN/dashboard'],
			'routeRules' => [
				['pathPrefix' => '/docs/', 'pathPattern' => '(a+)+$', 'strategy' => 'network_first', 'maxEntries' => 20, 'maxAgeSeconds' => 3600],
			],
		], []);

		self::assertCount(3, $errors);
		self::assertStringContainsString('pathPattern', implode(' ', $errors));
	}

	public function testPresetCatalogSanitizesCustomRulesAndUsesPublicAssetsPrefix(): void
	{
		$sanitized = CachingPresetCatalog::sanitizeCustomRules([
			['pathPrefix' => '/docs/', 'pathPattern' => '(a+)+$', 'strategy' => 'network_first', 'maxEntries' => 999, 'maxAgeSeconds' => 10],
		]);

		self::assertCount(1, $sanitized);
		self::assertArrayNotHasKey('pathPattern', $sanitized[0]);
		self::assertSame(200, $sanitized[0]['maxEntries']);
		self::assertSame(60, $sanitized[0]['maxAgeSeconds']);

		$staticRules = CachingPresetCatalog::resolveRules(CachingPresetCatalog::PRESET_STATIC_SITE);
		$prefixes = array_column($staticRules, 'pathPrefix');
		self::assertContains('/assets/', $prefixes);
		self::assertNotContains('/api/public/assets/', $prefixes);
	}

	public function testWebManifestBuilderRejectsProtocolRelativeStartUrl(): void
	{
		$site = new Site();
		new \ReflectionProperty(DbObject::class, 'id')->setValue($site, '1');
		$manifest = new WebManifestBuilder()->build($site, ['startUrl' => '//evil.example/phish']);
		self::assertSame('/', $manifest['start_url']);
		self::assertSame('/', $manifest['id']);
	}

	public function testContrastHelpersAndOfflinePageOnIntranetFailClosed(): void
	{
		self::assertSame('#0f172a', PwaPublicController::highContrastForeground('#facc15'));
		self::assertSame('#ffffff', PwaPublicController::highContrastForeground('#0f172a'));
		self::assertGreaterThan(4.5, PwaPublicController::contrastRatio('#0f172a', '#ffffff'));

		$site = $this->createSite(1, pwaActive: true, intranet: true);
		new \ReflectionProperty(SiteRegistry::class, 'initialized')->setValue(null, true);
		SiteRegistry::pushSite($site);

		// Intranet guard fails closed before SettingsManager::read() is ever called.
		$controller = new PwaPublicController(
			$this->createActivationChecker(),
			new \ReflectionClass(SettingsManager::class)->newInstanceWithoutConstructor(),
			new WebManifestBuilder(),
			new NullConsentGate(),
		);

		self::assertSame(404, $controller->manifest(Request::create('/manifest.webmanifest'))->getStatusCode());
		self::assertSame(404, $controller->config(Request::create('/_pwa/config'))->getStatusCode());
		self::assertSame(404, $controller->offline(Request::create('/_pwa/offline'))->getStatusCode());
	}

	public function testPageRenderContributorSkipsIntranetBeforeReadingSettings(): void
	{
		$intranetSite = $this->createSite(1, pwaActive: true, intranet: true);
		$contributor = new PwaPageRenderContributor(
			$this->createActivationChecker(),
			new \ReflectionClass(SettingsManager::class)->newInstanceWithoutConstructor(),
			new WebManifestBuilder(),
		);
		$template = new Template();

		self::assertNull($contributor->contribute(Request::create('/'), $intranetSite, null, $template, false, []));
	}

	public function testOfflineMarkerSubscriberStripsSpoofedAllowOnCookieRequest(): void
	{
		$site = $this->createSite(1, pwaActive: true, intranet: false);
		new \ReflectionProperty(SiteRegistry::class, 'initialized')->setValue(null, true);
		SiteRegistry::pushSite($site);

		$subscriber = new PwaOfflineMarkerSubscriber(
			new AnonymousLiveResponsePredicate(),
			$this->createActivationChecker(),
			new \ReflectionClass(SettingsManager::class)->newInstanceWithoutConstructor(),
		);

		$req = Request::create('/docs/intro', Request::METHOD_GET, cookies: ['PHPSESSID' => 'secret']);
		$res = new Response('<html>ok</html>', 200, ['X-Iikiti-Offline' => 'allow']);
		$event = new ResponseEvent(self::createStub(HttpKernelInterface::class), $req, HttpKernelInterface::MAIN_REQUEST, $res);
		$subscriber->onKernelResponse($event);

		self::assertNull($res->headers->get('X-Iikiti-Offline'));
	}

	public function testPendingCacheInvalidationQueueDeduplicatesAndResets(): void
	{
		$queue = new PendingPwaCacheInvalidationQueue();
		$queue->enqueue(7);
		$queue->enqueue(7);
		$queue->enqueue(8);
		self::assertSame([7, 8], $queue->drain());
		self::assertSame([], $queue->drain());

		$queue->enqueue(9);
		$queue->reset();
		self::assertSame([], $queue->drain());
	}

	private function createSite(int $id, bool $pwaActive, bool $intranet): Site
	{
		$site = new Site();
		new \ReflectionProperty(DbObject::class, 'id')->setValue($site, (string) $id);
		$config = new Configuration([]);
		if ($pwaActive) {
			$config->enablePlugin('iikiti-pwa', false);
		}
		if ($intranet) {
			$config->set('intranet', ['defaultAccessMode' => IntranetSiteConfig::MODE_AUTHENTICATED]);
		}
		$site->setConfiguration($config);

		return $site;
	}

	private function createActivationChecker(): PluginActivationChecker
	{
		$registry = new PluginRegistry();
		$registry->add(PluginManifest::fromArray([
			'name' => 'iikiti PWA',
			'slug' => 'iikiti-pwa',
			'namespace' => 'iikiti\\Extension\\Pwa',
			'bundle_class' => 'iikiti\\Extension\\Pwa\\PwaBundle',
			'version' => '1.0.0',
			'iikiti_version' => '^1.0',
			'activation_mode' => 'opt_in',
			'scope' => 'site',
			'primary_category' => 'delivery.pwa',
		]));

		return new PluginActivationChecker($registry, self::createStub(SiteRegistry::class));
	}
}
