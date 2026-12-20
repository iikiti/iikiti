<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Content\Reference;

use iikiti\CMS\Content\Publishing\PrePublishCheckRunner;
use iikiti\CMS\Content\Publishing\PrePublishCheckViolation;
use iikiti\CMS\Content\Reference\BrokenReferencePrePublishCheck;
use iikiti\CMS\Content\Reference\EntityImpactConflictException;
use iikiti\CMS\Content\Reference\EntityReferenceTypeAliases;
use iikiti\CMS\Content\Reference\ImpactReport;
use iikiti\CMS\Content\Reference\PendingReferenceTriggerQueue;
use iikiti\CMS\Entity\EntityReference;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Repository\EntityReferenceRepository;
use PHPUnit\Framework\TestCase;

final class EntityReferenceUnitTest extends TestCase
{
	public function testTypeAliasNormalization(): void
	{
		self::assertSame('custom_content_entry', EntityReferenceTypeAliases::normalize('customcontententry'));
		self::assertSame('custom_content_entry', EntityReferenceTypeAliases::normalize('custom-content-entry'));
		self::assertSame('reusable_block', EntityReferenceTypeAliases::normalize('ReusableBlock'));
		self::assertSame('navigation_menu', EntityReferenceTypeAliases::normalize('navigationmenu'));
		self::assertSame('content_type', EntityReferenceTypeAliases::normalize('ct_articles'));
		self::assertSame('digital_asset', EntityReferenceTypeAliases::normalize('UploadedDigitalAsset'));
		self::assertSame('form', EntityReferenceTypeAliases::normalize('FormDefinition'));
		self::assertSame('redirect', EntityReferenceTypeAliases::normalize('RedirectRule'));
		self::assertSame('product_bundle', EntityReferenceTypeAliases::normalize('ProductBundle'));
		self::assertSame('page', EntityReferenceTypeAliases::normalize('page'));
	}

	public function testEdgeHashIsDeterministicAndSensitiveToFields(): void
	{
		$h1 = EntityReference::computeEdgeHash(1, 'page', '10', 'core_page', 'page', '20', 'link', 'dynamic_blocks.main', false);
		$h2 = EntityReference::computeEdgeHash(1, 'page', '10', 'core_page', 'page', '20', 'link', 'dynamic_blocks.main', false);
		$h3 = EntityReference::computeEdgeHash(1, 'page', '10', 'core_page', 'page', '20', 'link', 'dynamic_blocks.main', true);
		$h4 = EntityReference::computeEdgeHash(2, 'page', '10', 'core_page', 'page', '20', 'link', 'dynamic_blocks.main', false);

		self::assertSame(64, strlen($h1));
		self::assertSame($h1, $h2);
		self::assertNotSame($h1, $h3);
		self::assertNotSame($h1, $h4);
	}

	public function testPendingTriggerQueueSupportsSuppressionAndDrain(): void
	{
		$queue = new PendingReferenceTriggerQueue();

		$queue->enqueue(1, 'page', '42', 'target_deleted', 3);
		$queue->suppress(static function () use ($queue): void {
			$queue->enqueue(1, 'page', '99', 'target_deleted', 5);
		});
		$queue->enqueue(1, 'page', '55', 'target_unpublished', 0);

		$drained = $queue->drain();
		self::assertCount(1, $drained);
		self::assertSame('42', $drained[0]['targetId']);
		self::assertSame(3, $drained[0]['impactedCount']);
		self::assertSame([], $queue->drain());
	}

	public function testImpactConflictExceptionPayloadPreservesStructure(): void
	{
		$report = new ImpactReport(
			targetType: 'page',
			targetId: '12',
			action: 'delete',
			siteId: 1,
			totalCount: 2,
			liveCount: 1,
			draftCount: 1,
			severity: 'blocking',
			blocking: true,
			autoRedirectEnabled: false,
			items: [],
		);

		$exception = new EntityImpactConflictException($report);
		$payload = $exception->toResponsePayload();

		self::assertSame(409, $exception->getCode());
		self::assertSame('entity_in_use', $payload['code']);
		self::assertSame('delete', $payload['action']);
		self::assertSame(['type' => 'page', 'id' => '12'], $payload['target']);
		self::assertSame(1, $payload['impact']['liveCount']);
		self::assertTrue($payload['impact']['blocking']);
	}

	public function testBrokenReferencePrePublishCheckEmitsAdvisoryWarnings(): void
	{
		$repo = $this->createStub(EntityReferenceRepository::class);
		$repo->method('findOutgoing')->willReturn([
			[
				'target_type' => 'page',
				'target_id' => '99',
				'broken_reason' => 'target_deleted',
				'field_path' => 'dynamic_blocks.main.node[blk_abc123].link',
			],
		]);

		$page = new Page();
		$ref = new \ReflectionProperty($page, 'id');
		$ref->setValue($page, 7);

		$check = new BrokenReferencePrePublishCheck($repo);
		$runner = new PrePublishCheckRunner([$check]);

		// Warning must NOT block assertPasses()
		$runner->assertPasses($page, null, null, 'publish_now');

		$warnings = $runner->collectWarnings($page, null, null, 'publish_now');
		self::assertCount(1, $warnings);
		self::assertSame(PrePublishCheckViolation::SEVERITY_WARNING, $warnings[0]->severity);
		self::assertSame('broken_reference', $warnings[0]->code);
		self::assertSame('blk_abc123', $warnings[0]->blockId);
	}
}
