<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Forms;

use iikiti\CMS\Forms\Spam\FormSpamContext;
use iikiti\CMS\Forms\Spam\FormSpamLayerInterface;
use iikiti\CMS\Forms\Spam\FormSpamLayerResult;
use iikiti\Extension\Forms\Spam\FormFirewallBridge;
use iikiti\Extension\Forms\Spam\FormSpamPipeline;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class FormSpamPipelineResilienceTest extends TestCase
{
	public function testLayerExceptionFailsOpenAndDoesNotBreakPipeline(): void
	{
		$throwingLayer = new class implements FormSpamLayerInterface {
			public function getKey(): string
			{
				return 'broken_remote';
			}

			public function getPriority(): int
			{
				return 50;
			}

			public function evaluate(FormSpamContext $context): FormSpamLayerResult
			{
				throw new \RuntimeException('Remote API crashed');
			}
		};

		$scoringLayer = new class implements FormSpamLayerInterface {
			public function getKey(): string
			{
				return 'local_heuristic';
			}

			public function getPriority(): int
			{
				return 40;
			}

			public function evaluate(FormSpamContext $context): FormSpamLayerResult
			{
				return new FormSpamLayerResult(
					layer: $this->getKey(),
					action: FormSpamLayerResult::ACTION_FLAG_SPAM,
					score: 60,
					code: 'matched',
					detail: 'Matched local rule',
				);
			}
		};

		$firewallBridge = new \ReflectionClass(FormFirewallBridge::class)->newInstanceWithoutConstructor();
		$pipeline = new FormSpamPipeline(
			[$scoringLayer, $throwingLayer],
			$firewallBridge,
		);

		$ctx = new FormSpamContext(
			siteId: 1,
			formId: 1,
			formSlug: 'contact',
			formSpamConfig: ['firewallStrikesEnabled' => false],
			request: Request::create('/api/forms/submit/contact', 'POST'),
			normalizedPayload: ['message' => 'test'],
			clientIp: '198.51.100.1',
		);

		$result = $pipeline->evaluate($ctx);

		self::assertSame(FormSpamLayerResult::ACTION_FLAG_SPAM, $result['decision']);
		self::assertSame(60, $result['totalScore']);
		self::assertCount(2, $result['signals']);
		self::assertSame('layer_error', $result['signals'][0]['code']);
		self::assertSame('matched', $result['signals'][1]['code']);

		$descriptors = $pipeline->describeLayers(1);
		self::assertCount(2, $descriptors);
		self::assertSame('broken_remote', $descriptors[0]['key']);
		self::assertSame('local_heuristic', $descriptors[1]['key']);
	}
}
