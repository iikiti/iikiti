<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration\ContentHealth;

use iikiti\CMS\Content\Publishing\PrePublishCheckBlockedException;
use iikiti\CMS\Content\Publishing\PrePublishCheckInterface;
use iikiti\CMS\Content\Publishing\PrePublishCheckRunner;
use iikiti\CMS\Content\Publishing\PrePublishCheckViolation;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\Extension\ContentHealth\Service\ContentStalenessEvaluator;
use iikiti\Extension\ContentHealth\Service\InternalLinkChecker;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ContentHealthIntegrationTest extends KernelTestCase
{
	public function testInternalLinkCheckerAndStalenessEvaluatorExecuteValidPostgresQueries(): void
	{
		self::bootKernel();
		$container = static::getContainer();

		/** @var InternalLinkChecker $checker */
		$checker = $container->get(InternalLinkChecker::class);
		$res = $checker->checkSinglePath(999999, '/non-existent-integration-path');
		self::assertFalse($res->ok);
		self::assertSame(404, $res->httpStatus);

		/** @var ContentStalenessEvaluator $evaluator */
		$evaluator = $container->get(ContentStalenessEvaluator::class);
		$summary = $evaluator->evaluateSite(999999, dryRun: true);
		self::assertSame(['evaluated' => 0, 'overdue' => 0, 'tasksCreated' => 0], $summary);
	}

	public function testPrePublishCheckRunnerBlocksOnErrorViolationsForGatedTransitions(): void
	{
		$failingCheck = new class implements PrePublishCheckInterface {
			public function check(DbObject $object, ?Site $site, ?User $actor, string $transition, array $context = []): array
			{
				return [
					new PrePublishCheckViolation('wcag_missing_alt', PrePublishCheckViolation::SEVERITY_ERROR, 'Missing alt', 'b1', '1.1.1'),
				];
			}
		};

		$runner = new PrePublishCheckRunner([$failingCheck]);
		$page = new Page();

		// Non-gated transition passes
		$runner->assertPasses($page, null, null, 'submit_for_review');

		// Gated transition throws PrePublishCheckBlockedException
		$this->expectException(PrePublishCheckBlockedException::class);
		$runner->assertPasses($page, null, null, 'publish_now');
	}
}
