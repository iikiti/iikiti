<?php

declare(strict_types=1);

namespace iikiti\Extension\FormsPartial\EventSubscriber;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Forms\Event\FormSubmissionEvent;
use iikiti\Extension\Forms\Service\FormSubmissionTokenService;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

final readonly class PartialCompletionSubscriber implements EventSubscriberInterface
{
	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private FormSubmissionTokenService $tokens,
	) {
	}

	#[\Override]
	public static function getSubscribedEvents(): array
	{
		return [
			FormSubmissionEvent::SUBMISSION_SUCCEEDED_AFTER => 'onSubmissionSucceeded',
		];
	}

	public function onSubmissionSucceeded(FormSubmissionEvent $event): void
	{
		$partialToken = is_string($event->context['partialToken'] ?? null) ? trim($event->context['partialToken']) : '';
		if ('' === $partialToken) {
			return;
		}
		$claims = $this->tokens->verifyToken($event->siteId, $event->formSlug, $partialToken, 'partial', consumeReplay: false);
		if (null === $claims || !is_string($claims['pid'] ?? null)) {
			return;
		}

		$table = $this->tableNames->resolve('form_partial_submissions');
		$this->connection->executeStatement(
			sprintf("UPDATE %s SET status = 'completed', completed_submission_id = :subId, abandoned_dispatch_at = NULL, updated_at = NOW() WHERE partial_uuid = :uuid AND site_id = :siteId", $table),
			['subId' => $event->submissionId, 'uuid' => $claims['pid'], 'siteId' => $event->siteId],
		);
	}
}
