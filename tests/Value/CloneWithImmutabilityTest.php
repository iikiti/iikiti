<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Value;

use iikiti\CMS\Repository\DigitalAssetFilterCriteria;
use iikiti\CMS\Search\Service\SearchParams;
use iikiti\CMS\Security\Firewall\Bot\FirewallBotEvaluationResult;
use iikiti\CMS\Web\BlockEditor\Render\BlockRenderContext;
use iikiti\Extension\AiAuthoring\Provider\LayoutPrompt;
use PHPUnit\Framework\TestCase;

final class CloneWithImmutabilityTest extends TestCase
{
	public function testBlockRenderContextCloneWithPreservesOriginal(): void
	{
		$orig = new BlockRenderContext(editorMode: false, canEdit: true, queryDepth: 1);
		$edited = $orig->withEditorMode(true);
		$itemed = $orig->withItem(['id' => 7]);

		self::assertFalse($orig->editorMode);
		self::assertTrue($edited->editorMode);
		self::assertTrue($edited->canEdit);
		self::assertSame(1, $orig->queryDepth);
		self::assertSame(2, $itemed->queryDepth);
		self::assertSame(['id' => 7], $itemed->item);
	}

	public function testSearchParamsDigitalAssetCriteriaFirewallBotAndLayoutPromptCloneWith(): void
	{
		$params = new SearchParams(limit: 25, allowedTypes: ['page']);
		$scoped = $params->withAssetAccess(siteId: 3, includePrivate: true);
		self::assertNull($params->assetSiteId);
		self::assertSame(3, $scoped->assetSiteId);
		self::assertTrue($scoped->includePrivateAssets);
		self::assertSame(['page'], $scoped->allowedTypes);

		$criteria = new DigitalAssetFilterCriteria(query: 'logo', mimeCategory: 'image', mimeType: 'image/png', siteId: 5);
		$noMime = $criteria->withoutFacet('mimeCategory');
		self::assertSame('image', $criteria->mimeCategory);
		self::assertNull($noMime->mimeCategory);
		self::assertNull($noMime->mimeType);
		self::assertSame(5, $noMime->siteId);

		$bot = FirewallBotEvaluationResult::none();
		$challenged = $bot->withAction('challenge');
		self::assertSame('none', $bot->action);
		self::assertSame('challenge', $challenged->action);

		$prompt = new LayoutPrompt('sys', 'usr');
		$repaired = $prompt->withRepairAttempt('bad', 'fix');
		self::assertSame([], $prompt->repairMessages);
		self::assertCount(2, $repaired->repairMessages);
	}
}
