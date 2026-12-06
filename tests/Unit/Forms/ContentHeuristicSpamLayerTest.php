<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Forms;

use iikiti\CMS\Forms\Spam\FormSpamContext;
use iikiti\CMS\Forms\Spam\FormSpamLayerResult;
use iikiti\Extension\Forms\Spam\ContentHeuristicSpamLayer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class ContentHeuristicSpamLayerTest extends TestCase
{
	public function testFlagsCuratedCommonSpamPhrase(): void
	{
		$layer = new ContentHeuristicSpamLayer();
		$ctx = new FormSpamContext(
			siteId: 1,
			formId: 10,
			formSlug: 'contact',
			formSpamConfig: [],
			request: Request::create('/api/forms/submit/contact', 'POST'),
			normalizedPayload: ['message' => 'We offer GUARANTEED   FIRST PAGE rankings for your site!'],
			clientIp: '198.51.100.10',
		);

		$result = $layer->evaluate($ctx);

		self::assertSame(FormSpamLayerResult::ACTION_FLAG_SPAM, $result->action);
		self::assertGreaterThanOrEqual(50, $result->score);
		self::assertStringContainsString('common_spam_phrase', $result->detail);
	}

	public function testRespectsAllowedKeywordsException(): void
	{
		$layer = new ContentHeuristicSpamLayer();
		$ctx = new FormSpamContext(
			siteId: 1,
			formId: 10,
			formSlug: 'contact',
			formSpamConfig: ['allowedKeywords' => ['guaranteed first page']],
			request: Request::create('/api/forms/submit/contact', 'POST'),
			normalizedPayload: ['message' => 'We discuss guaranteed first page myths.'],
			clientIp: '198.51.100.10',
		);

		$result = $layer->evaluate($ctx);

		self::assertSame(FormSpamLayerResult::ACTION_PASS, $result->action);
	}

	public function testFlagsCustomBlockedKeywords(): void
	{
		$layer = new ContentHeuristicSpamLayer();
		$ctx = new FormSpamContext(
			siteId: 1,
			formId: 10,
			formSlug: 'contact',
			formSpamConfig: ['defaultPhrasesEnabled' => false, 'blockedKeywords' => ['secret promo']],
			request: Request::create('/api/forms/submit/contact', 'POST'),
			normalizedPayload: ['message' => 'Check out our Secret Promo today'],
			clientIp: '198.51.100.10',
		);

		$result = $layer->evaluate($ctx);

		self::assertSame(FormSpamLayerResult::ACTION_FLAG_SPAM, $result->action);
		self::assertStringContainsString('blocked_keyword', $result->detail);
	}
}
