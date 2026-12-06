<?php

declare(strict_types=1);

namespace iikiti\Extension\Comments\Workflow;

use iikiti\CMS\Workflow\Definition\WorkflowDefinitionData;
use iikiti\CMS\Workflow\Definition\WorkflowDefinitionProviderInterface;
use iikiti\Extension\Comments\CommentsBundle;
use iikiti\Extension\Comments\Entity\Comment;

final readonly class CommentWorkflowDefinitionProvider implements WorkflowDefinitionProviderInterface
{
	public const WORKFLOW_KEY = 'comment_moderation';
	public const POLICY_KEY = 'comment_moderation_policy';
	public const SUBJECT_KEY = 'comment';
	public const ACTION_SYNC_STATUS = 'comment_sync_status';

	#[\Override]
	public function getOwnerKey(): string
	{
		return CommentsBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getSourceVersion(): string
	{
		return '1.0.0';
	}

	#[\Override]
	public function getDefinitions(): iterable
	{
		yield new WorkflowDefinitionData(
			key: self::WORKFLOW_KEY,
			name: 'Comment Moderation',
			policyKey: self::POLICY_KEY,
			graph: [
				'type' => 'workflow',
				'metadata' => [
					'mode' => 'durable',
				],
				'initialPlaces' => [Comment::STATUS_PENDING],
				'finalPlaces' => [Comment::STATUS_APPROVED, Comment::STATUS_REJECTED, Comment::STATUS_SPAM],
				'places' => [
					[
						'id' => Comment::STATUS_PENDING,
						'metadata' => [
							'label' => 'Pending Moderation',
							'humanTask' => [
								'label' => 'Moderate Comment',
								'roleKey' => CommentsBundle::ROLE_COMMENT_MODERATOR,
							],
						],
					],
					[
						'id' => Comment::STATUS_APPROVED,
						'metadata' => [
							'label' => 'Approved',
						],
					],
					[
						'id' => Comment::STATUS_REJECTED,
						'metadata' => [
							'label' => 'Rejected',
						],
					],
					[
						'id' => Comment::STATUS_SPAM,
						'metadata' => [
							'label' => 'Spam',
						],
					],
				],
				'transitions' => [
					[
						'name' => 'approve',
						'from' => [Comment::STATUS_PENDING],
						'to' => [Comment::STATUS_APPROVED],
						'metadata' => [
							'label' => 'Approve',
							'actionKey' => self::ACTION_SYNC_STATUS,
						],
					],
					[
						'name' => 'reject',
						'from' => [Comment::STATUS_PENDING],
						'to' => [Comment::STATUS_REJECTED],
						'metadata' => [
							'label' => 'Reject',
							'actionKey' => self::ACTION_SYNC_STATUS,
						],
					],
					[
						'name' => 'mark_spam',
						'from' => [Comment::STATUS_PENDING],
						'to' => [Comment::STATUS_SPAM],
						'metadata' => [
							'label' => 'Mark as Spam',
							'actionKey' => self::ACTION_SYNC_STATUS,
						],
					],
				],
			],
		);
	}
}
