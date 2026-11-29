<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Workflow\Recommendation;

use iikiti\CMS\Content\Publishing\ContentPublishingGraphFactory;
use iikiti\CMS\Workflow\Action\WorkflowTransitionActionRegistry;
use iikiti\CMS\Workflow\Graph\WorkflowGraphCompiler;
use iikiti\CMS\Workflow\Policy\WorkflowPolicyRegistry;
use iikiti\CMS\Workflow\Recommendation\WorkflowGraphPatcher;
use PHPUnit\Framework\TestCase;

final class WorkflowGraphPatcherTest extends TestCase
{
	public function testPatcherAppliesAddPlaceAndTransitionAndProducesDryRun(): void
	{
		$patcher = new WorkflowGraphPatcher(
			new WorkflowGraphCompiler(),
			new WorkflowPolicyRegistry([]),
			new WorkflowTransitionActionRegistry([]),
		);
		$graph = ContentPublishingGraphFactory::editorialGraph();

		$operations = [
			[
				'type' => 'add_place',
				'place' => [
					'id' => 'legal_review',
					'metadata' => ['label' => 'Legal Review', 'visibility' => ['public' => false, 'permissions' => ['write']]],
				],
			],
			[
				'type' => 'add_transition',
				'transition' => [
					'name' => 'send_to_legal',
					'from' => 'in_review',
					'to' => 'legal_review',
				],
			],
			[
				'type' => 'add_transition',
				'transition' => [
					'name' => 'legal_approve',
					'from' => 'legal_review',
					'to' => 'approved',
				],
			],
		];

		$result = $patcher->previewPatch($graph, $operations);
		self::assertCount(3, $result['diff']);
		$placeIds = array_column($result['graph']['places'], 'id');
		self::assertContains('legal_review', $placeIds);
	}

	public function testPatcherRejectsDuplicatePlace(): void
	{
		$patcher = new WorkflowGraphPatcher(
			new WorkflowGraphCompiler(),
			new WorkflowPolicyRegistry([]),
			new WorkflowTransitionActionRegistry([]),
		);
		$graph = ContentPublishingGraphFactory::editorialGraph();

		$this->expectException(\InvalidArgumentException::class);
		$patcher->previewPatch($graph, [
			['type' => 'add_place', 'place' => ['id' => 'draft']],
		]);
	}
}
