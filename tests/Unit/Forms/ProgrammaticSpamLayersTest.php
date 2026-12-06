<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Forms;

use iikiti\CMS\Forms\Spam\FormSpamContext;
use iikiti\CMS\Forms\Spam\FormSpamLayerResult;
use iikiti\Extension\Forms\Repository\FormSubmissionRepository;
use iikiti\Extension\Forms\Spam\ContentHeuristicSpamLayer;
use iikiti\Extension\Forms\Spam\DuplicateBurstSpamLayer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;

final class ProgrammaticSpamLayersTest extends TestCase
{
	public function testContentHeuristicLayerCanBeDisabled(): void
	{
		$layer = new ContentHeuristicSpamLayer();
		$context = new FormSpamContext(
			siteId: 1,
			formId: 0,
			formSlug: 'comments-target-10',
			formSpamConfig: [
				'contentHeuristicsEnabled' => false,
				'maxLinks' => 0,
				'blockedKeywords' => ['spamword'],
			],
			request: new Request(),
			normalizedPayload: ['body' => 'https://a.test https://b.test spamword'],
			clientIp: '127.0.0.1',
		);

		$result = $layer->evaluate($context);
		self::assertSame(FormSpamLayerResult::ACTION_PASS, $result->action);
		self::assertSame(0, $result->score);
	}

	public function testDuplicateBurstLayerIsReadOnlyForEphemeralForms(): void
	{
		$repo = $this->createMock(FormSubmissionRepository::class);
		$repo->expects(self::never())->method('countRecentByContentHash');

		$cache = new ArrayAdapter();
		$layer = new DuplicateBurstSpamLayer($repo, $cache);

		$context = new FormSpamContext(
			siteId: 1,
			formId: 0,
			formSlug: 'comments-target-10',
			formSpamConfig: ['duplicateCheckEnabled' => true, 'duplicateWindowSeconds' => 600],
			request: new Request(),
			normalizedPayload: ['body' => 'Hello world'],
			clientIp: '127.0.0.1',
			contentHash: 'abc123',
		);

		// First evaluation passes and MUST NOT write to cache.
		self::assertSame(FormSpamLayerResult::ACTION_PASS, $layer->evaluate($context)->action);
		self::assertFalse($cache->hasItem(DuplicateBurstSpamLayer::buildEphemeralCacheKey(1, 'comments-target-10', 'abc123')));

		// Once caller records fingerprint after persistence, subsequent evaluation flags spam.
		$item = $cache->getItem(DuplicateBurstSpamLayer::buildEphemeralCacheKey(1, 'comments-target-10', 'abc123'));
		$item->set(true);
		$cache->save($item);

		$second = $layer->evaluate($context);
		self::assertSame(FormSpamLayerResult::ACTION_FLAG_SPAM, $second->action);
		self::assertSame(40, $second->score);
	}
}
