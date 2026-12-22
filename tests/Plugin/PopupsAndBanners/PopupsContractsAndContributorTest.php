<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\PopupsAndBanners;

use iikiti\CMS\Cache\Tag\RequestCacheTagCollector;
use iikiti\CMS\Consent\ConsentCategory;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Web\BlockEditor\BlockType\BlockTypeRegistry;
use iikiti\CMS\Web\BlockEditor\CustomCssCompilerInterface;
use iikiti\CMS\Web\BlockEditor\Query\QueryExecutor;
use iikiti\CMS\Web\BlockEditor\Query\QueryFieldCatalog;
use iikiti\CMS\Web\BlockEditor\Render\BlockRenderer;
use iikiti\Extension\PopupsAndBanners\Audit\PopupsAuditActionProvider;
use iikiti\Extension\PopupsAndBanners\Consent\PopupsConsentDeclarationProvider;
use iikiti\Extension\PopupsAndBanners\Entity\PopupCampaign;
use iikiti\Extension\PopupsAndBanners\Pipeline\PopupsPipelineProvider;
use iikiti\Extension\PopupsAndBanners\Repository\PopupCampaignRepository;
use iikiti\Extension\PopupsAndBanners\Service\PopupContentRenderer;
use iikiti\Extension\PopupsAndBanners\Service\PopupExperimentBridge;
use iikiti\Extension\PopupsAndBanners\Service\PopupTargetingEvaluator;
use iikiti\Extension\PopupsAndBanners\Web\PopupsPageRenderContributor;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class PopupsContractsAndContributorTest extends TestCase
{
	public function testConsentDeclarationsUseFunctionalAndAnalyticsCategories(): void
	{
		$provider = new PopupsConsentDeclarationProvider();
		$decl = $provider->getConsentDeclarations();

		self::assertSame('iikiti-popups-and-banners', $decl->pluginSlug);
		self::assertCount(1, $decl->storageKeys);
		self::assertSame('iikiti_popup_caps', $decl->storageKeys[0]->keyPattern);
		self::assertSame(ConsentCategory::FUNCTIONAL, $decl->storageKeys[0]->category);
		self::assertCount(1, $decl->services);
		self::assertSame(ConsentCategory::ANALYTICS, $decl->services[0]->category);
	}

	public function testAuditActionsMatchNamingFormat(): void
	{
		$provider = new PopupsAuditActionProvider();
		foreach ($provider->getAuditActions() as $action) {
			self::assertMatchesRegularExpression('/^[a-z][a-z0-9_]{1,31}$/', $action);
		}
	}

	public function testPipelineProviderRegistersTriggersActionsAndContextLinks(): void
	{
		$provider = new PopupsPipelineProvider();
		$triggerKeys = array_map(static fn ($t): string => $t->key, $provider->getTriggers());
		$actionKeys = array_map(static fn ($a): string => $a->key, $provider->getActions());

		self::assertContains('popups.displayed', $triggerKeys);
		self::assertContains('popups.dismissed', $triggerKeys);
		self::assertContains('popups.converted', $triggerKeys);
		self::assertContains('popups.show', $actionKeys);
		self::assertContains('popups.dismiss', $actionKeys);
		self::assertContains('popups.track_conversion', $actionKeys);
		self::assertTrue($provider->supports('popup_campaign'));
		self::assertNotNull($provider->resolveLink(1, 'popup_campaign', '42'));
	}

	public function testExperimentBridgeDegradesGracefullyWithoutExperimentsPlugin(): void
	{
		$site = new Site();
		$bridge = new PopupExperimentBridge();

		self::assertFalse($bridge->isAvailableForSite($site));
		self::assertSame([], $bridge->listPopupExperiments($site));
	}

	public function testPageRenderContributorReturnsNullInEditorMode(): void
	{
		$repo = $this->createMock(PopupCampaignRepository::class);
		$repo->expects(self::never())->method('findActiveForSite');

		$renderer = new PopupContentRenderer($this->createRealBlockRenderer());
		$contributor = new PopupsPageRenderContributor(
			$repo,
			new PopupTargetingEvaluator(),
			$renderer,
			null,
			new RequestCacheTagCollector(),
		);

		$site = $this->createStub(Site::class);
		$site->method('getId')->willReturn(1);
		$site->method('getEnabledPlugins')->willReturn(['iikiti-popups-and-banners']);

		$result = $contributor->contribute(
			new Request(),
			$site,
			null,
			new Template(),
			editorMode: true,
			state: [],
		);

		self::assertNull($result);
	}

	public function testPageRenderContributorEmitsVisitorAgnosticConfigAndCacheTags(): void
	{
		$campaign = new PopupCampaign();
		new \ReflectionProperty($campaign, 'id')->setValue($campaign, 99);
		$campaign->setSiteId(1);
		$campaign->setSlug('winter-promo');
		$campaign->setPopupType(PopupCampaign::TYPE_ANNOUNCEMENT_BAR);
		$campaign->setPurpose(PopupCampaign::PURPOSE_NECESSARY);
		$campaign->setProperty('title', 'Maintenance Notice');
		$campaign->setProperty('blocks', ['main' => [['type' => 'container', 'id' => 'c1', 'content' => [], 'children' => []]]]);

		$repo = $this->createStub(PopupCampaignRepository::class);
		$repo->method('findActiveForSite')->willReturn([$campaign]);

		$tagCollector = new RequestCacheTagCollector();
		$contributor = new PopupsPageRenderContributor(
			$repo,
			new PopupTargetingEvaluator(),
			new PopupContentRenderer($this->createRealBlockRenderer()),
			null,
			$tagCollector,
		);

		$site = $this->createStub(Site::class);
		$site->method('getId')->willReturn(1);
		$site->method('getEnabledPlugins')->willReturn(['iikiti-popups-and-banners']);

		$result = $contributor->contribute(
			new Request(),
			$site,
			null,
			new Template(),
			editorMode: false,
			state: [],
		);

		self::assertNotNull($result);
		self::assertArrayHasKey('iikiti-popups-config', $result->jsonBlocks);
		$cfg = $result->jsonBlocks['iikiti-popups-config'];
		self::assertSame(1, $cfg['siteId']);
		self::assertSame('winter-promo', $cfg['campaigns'][0]['slug']);
		self::assertArrayHasKey('inlineHtml', $cfg['campaigns'][0]);
		self::assertArrayHasKey('inlineCss', $cfg['campaigns'][0]);
		self::assertStringNotContainsString('<style>', $cfg['campaigns'][0]['inlineHtml']);
		$snapshot = $tagCollector->snapshot();
		self::assertTrue($snapshot->cacheable);
		self::assertContains('obj_99', $snapshot->tags);
	}

	private function createRealBlockRenderer(): BlockRenderer
	{
		$twig = new Environment(new ArrayLoader([
			'blocks/container.twig' => '<div class="bar">Notice</div><style>.bar{color:red}</style>',
		]));

		return new BlockRenderer(
			new BlockTypeRegistry([]),
			$twig,
			new \ReflectionClass(QueryExecutor::class)->newInstanceWithoutConstructor(),
			new \ReflectionClass(QueryFieldCatalog::class)->newInstanceWithoutConstructor(),
			$this->createStub(CustomCssCompilerInterface::class),
		);
	}
}
