<?php

declare(strict_types=1);

namespace iikiti\Extension\Comments\Outbound;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\Extension\Comments\Entity\Comment;
use iikiti\Extension\Comments\Message\DispatchCommentIntegration;
use Symfony\Component\Messenger\MessageBusInterface;

final readonly class CommentIntegrationDispatcher
{
	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private MessageBusInterface $messageBus,
	) {
	}

	public function dispatch(Site $site, Comment $comment, string $eventType): void
	{
		$siteId = (int) $site->getId();
		$rulesTable = $this->tableNames->resolve('comment_integration_rules');
		$deliveriesTable = $this->tableNames->resolve('comment_integration_deliveries');

		$rules = $this->connection->fetchAllAssociative(
			sprintf('SELECT * FROM %s WHERE site_id = :siteId AND enabled = TRUE', $rulesTable),
			['siteId' => $siteId],
		);

		$isDeleted = $comment->isDeleted();
		$payload = [
			'comment_id' => (int) $comment->getId(),
			'target_id' => $comment->getTargetId(),
			'target_type' => $comment->getTargetType(),
			'parent_id' => $comment->getParentId(),
			'status' => $comment->getStatus(),
			'author_name' => $isDeleted ? null : $comment->getAuthorName(),
			'author_url' => $isDeleted ? null : $comment->getAuthorUrl(),
			'body_text' => $isDeleted ? null : $comment->getBodyText(),
			'created_at' => $comment->getCreatedDate()?->format(\DateTimeInterface::ATOM),
		];

		foreach ($rules as $rule) {
			$triggers = json_decode((string) ($rule['trigger_events'] ?? '[]'), true);
			if (!is_array($triggers) || !in_array($eventType, $triggers, true)) {
				continue;
			}

			$objectTypes = json_decode((string) ($rule['object_types'] ?? '[]'), true);
			if (is_array($objectTypes) && [] !== $objectTypes && !in_array((string) $comment->getTargetType(), $objectTypes, true)) {
				continue;
			}

			$providerKey = (string) ($rule['provider_key'] ?? '');
			if ('' === $providerKey) {
				continue;
			}

			$deliveryId = (int) $this->connection->fetchOne(
				sprintf(
					'INSERT INTO %s (site_id, rule_id, comment_id, event_type, provider_key, status, attempts) VALUES (:siteId, :ruleId, :commentId, :eventType, :providerKey, :status, 0) RETURNING id',
					$deliveriesTable,
				),
				[
					'siteId' => $siteId,
					'ruleId' => (int) $rule['id'],
					'commentId' => (int) $comment->getId(),
					'eventType' => $eventType,
					'providerKey' => $providerKey,
					'status' => 'queued',
				],
			);

			$config = json_decode((string) ($rule['config_json'] ?? '{}'), true);
			$fieldMapping = json_decode((string) ($rule['field_mapping'] ?? '{}'), true);

			$this->messageBus->dispatch(new DispatchCommentIntegration(
				deliveryId: $deliveryId,
				siteId: $siteId,
				ruleId: (int) $rule['id'],
				commentId: (int) $comment->getId(),
				providerKey: $providerKey,
				eventType: $eventType,
				payload: $payload,
				config: is_array($config) ? $config : [],
				fieldMapping: is_array($fieldMapping) ? $fieldMapping : [],
			));
		}
	}
}
