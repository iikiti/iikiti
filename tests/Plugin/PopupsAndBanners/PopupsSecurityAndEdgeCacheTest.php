<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\PopupsAndBanners;

use iikiti\CMS\Cache\Tag\RequestCacheTagCollector;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Web\BlockEditor\BlockType\BlockTypeRegistry;
use iikiti\CMS\Web\BlockEditor\CustomCssCompilerInterface;
use iikiti\CMS\Web\BlockEditor\Query\QueryExecutor;
use iikiti\CMS\Web\BlockEditor\Query\QueryFieldCatalog;
use iikiti\CMS\Web\BlockEditor\Render\BlockRenderer;
use iikiti\Extension\PopupsAndBanners\Entity\PopupCampaign;
use iikiti\Extension\PopupsAndBanners\Repository\PopupCampaignRepository;
use iikiti\Extension\PopupsAndBanners\Service\PopupContentRenderer;
use iikiti\Extension\PopupsAndBanners\Service\PopupExperimentBridge;
use iikiti\Extension\PopupsAndBanners\Service\PopupTargetingEvaluator;
use iikiti\Extension\PopupsAndBanners\Web\PopupsPageRenderContributor;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class PopupsSecurityAndEdgeCacheTest extends TestCase
{
	public function testTargetingEvaluatorEdgeCases(): void
	{
		$evaluator = new PopupTargetingEvaluator();

		self::assertFalse($evaluator->matches(['field' => 'url.path', 'op' => 'contains', 'value' => ''], ['url' => ['path' => '/home']]));
		self::assertFalse($evaluator->matches(['field' => 'tags', 'op' => 'exists', 'value' => true], ['tags' => []]));
		self::assertTrue($evaluator->matches(['field' => 'tags', 'op' => 'exists', 'value' => false], ['tags' => []]));
		self::assertFalse($evaluator->matches(['field' => '__proto__.polluted', 'op' => 'exists', 'value' => true], []));

		// Depth cap (> 8) fails closed
		$deep = ['field' => 'url.path', 'op' => 'eq', 'value' => '/'];
		for ($i = 0; $i < 10; ++$i) {
			$deep = ['all' => [$deep]];
		}
		self::assertFalse($evaluator->matches($deep, ['url' => ['path' => '/']]));
		self::assertTrue($evaluator->requiresServerEvaluation($deep));
	}

	public function testPageRenderContributorTagsNonInlinedModalAndListingAndCapsMaxAge(): void
	{
		$modal = new PopupCampaign();
		new \ReflectionProperty($modal, 'id')->setValue($modal, 77);
		$modal->setSiteId(5);
		$modal->setSlug('exit-modal');
		$modal->setPopupType(PopupCampaign::TYPE_MODAL);
		$modal->setPurpose(PopupCampaign::PURPOSE_PROMOTIONAL);
		$modal->setEndAt(new \DateTimeImmutable('+300 seconds', new \DateTimeZone('UTC')));

		$repo = $this->createStub(PopupCampaignRepository::class);
		$repo->method('findActiveForSite')->willReturn([$modal]);

		$tagCollector = new RequestCacheTagCollector();
		$contributor = new PopupsPageRenderContributor(
			$repo,
			new PopupTargetingEvaluator(),
			new PopupContentRenderer($this->createRealBlockRenderer()),
			null,
			$tagCollector,
		);

		$site = $this->createStub(Site::class);
		$site->method('getId')->willReturn(5);
		$site->method('getEnabledPlugins')->willReturn(['iikiti-popups-and-banners']);

		$result = $contributor->contribute(new Request(), $site, null, new Template(), false, []);

		self::assertNotNull($result);
		$snapshot = $tagCollector->snapshot();
		self::assertTrue($snapshot->cacheable);
		self::assertContains('obj_77', $snapshot->tags);
		self::assertContains('list_5_popup_campaign', $snapshot->tags);
		self::assertNotNull($snapshot->maxAge);
		self::assertLessThanOrEqual(300, $snapshot->maxAge);
	}

	public function testMatchesServerPredicatesOnlyAllowsCombinedClientRulesAndBlocksUnauthorizedGroups(): void
	{
		$evaluator = new PopupTargetingEvaluator();
		$combined = [
			'all' => [
				['field' => 'url.path', 'op' => 'starts_with', 'value' => '/vip'],
				['field' => 'user_group', 'op' => 'eq', 'value' => 7],
			],
		];

		self::assertTrue($evaluator->matchesServerPredicatesOnly($combined, ['user_group' => [7]]));
		self::assertFalse($evaluator->matchesServerPredicatesOnly($combined, ['user_group' => [3]]));
		self::assertFalse($evaluator->matchesServerPredicatesOnly($combined, ['user_group' => []]));
	}

	public function testExperimentBridgeDefaultsSafelyWhenUnavailable(): void
	{
		$bridge = new PopupExperimentBridge();

		self::assertFalse($bridge->hasExperimentForSite(1, 10));
		self::assertSame(['default'], $bridge->getValidVariantKeys(1, 10));
	}

	private function createRealBlockRenderer(): BlockRenderer
	{
		return new BlockRenderer(
			new BlockTypeRegistry([]),
			new Environment(new ArrayLoader([])),
			new \ReflectionClass(QueryExecutor::class)->newInstanceWithoutConstructor(),
			new \ReflectionClass(QueryFieldCatalog::class)->newInstanceWithoutConstructor(),
			$this->createStub(CustomCssCompilerInterface::class),
		);
	}
}
