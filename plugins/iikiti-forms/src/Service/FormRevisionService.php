<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Service;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Content\Revision\CanonicalJson;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\User;
use iikiti\Extension\Forms\Entity\FormDefinition;
use iikiti\Extension\Forms\Entity\FormRevision;
use iikiti\Extension\Forms\Repository\FormRevisionRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Append-only revision history, structured diffing, snapshot restore,
 * autosave coalescing/pruning, and author redaction for {@see FormDefinition}.
 */
final readonly class FormRevisionService
{
	private const METADATA_KEYS = [
		'slug',
		'title',
		'description',
		'formType',
		'status',
		'ajaxEnabled',
		'captureWorkflowKey',
		'editingMode',
	];

	private const CONFIG_KEYS = [
		'typeConfig',
		'a11yConfig',
		'confirmationConfig',
		'spamConfig',
		'uploadConfig',
		'retentionConfig',
		'saveResumeConfig',
		'pdfConfig',
		'objectMappings',
	];

	public function __construct(
		private EntityManagerInterface $entityManager,
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private FormRevisionRepository $revisions,
		private FormConfirmationResolver $confirmationResolver,
		private AuditRecorder $audit,
		#[Autowire('%content_revisions_autosave_window%')]
		private int $autosaveWindowSeconds = 600,
	) {
	}

	/** @return array<string,mixed> */
	public function snapshotFrom(FormDefinition $form): array
	{
		return [
			'slug' => $form->getSlug(),
			'title' => $form->getTitle(),
			'description' => $form->getDescription(),
			'formType' => $form->getFormType(),
			'status' => $form->getStatus(),
			'ajaxEnabled' => $form->isAjaxEnabled(),
			'fieldsSchema' => $form->getFieldsSchema(),
			'typeConfig' => $form->getTypeConfig(),
			'a11yConfig' => $form->getA11yConfig(),
			'confirmationConfig' => $form->getConfirmationConfig(),
			'spamConfig' => $form->getSpamConfig(),
			'uploadConfig' => $form->getUploadConfig(),
			'retentionConfig' => $form->getRetentionConfig(),
			'saveResumeConfig' => $form->getSaveResumeConfig(),
			'pdfConfig' => $form->getPdfConfig(),
			'objectMappings' => $form->getObjectMappings(),
			'captureWorkflowKey' => $form->getCaptureWorkflowKey(),
			'editingMode' => $form->getEditingMode(),
		];
	}

	/** @param array<string,mixed> $snapshot */
	public function applySnapshot(FormDefinition $form, array $snapshot): void
	{
		if (is_string($snapshot['slug'] ?? null) && '' !== trim($snapshot['slug'])) {
			$form->setSlug($snapshot['slug']);
		}
		if (is_string($snapshot['title'] ?? null) && '' !== trim($snapshot['title'])) {
			$form->setTitle($snapshot['title']);
		}
		if (array_key_exists('description', $snapshot)) {
			$form->setDescription(is_string($snapshot['description']) ? $snapshot['description'] : null);
		}
		if (is_string($snapshot['formType'] ?? null)) {
			$form->setFormType($snapshot['formType']);
		}
		if (is_string($snapshot['status'] ?? null)) {
			$form->setStatus($snapshot['status']);
		}
		if (is_bool($snapshot['ajaxEnabled'] ?? null)) {
			$form->setAjaxEnabled($snapshot['ajaxEnabled']);
		}
		if (is_array($snapshot['fieldsSchema'] ?? null)) {
			/** @var list<array<string,mixed>> $schema */
			$schema = array_values(array_filter($snapshot['fieldsSchema'], 'is_array'));
			$form->setFieldsSchema($schema);
		}
		if (is_array($snapshot['typeConfig'] ?? null)) {
			$form->setTypeConfig($snapshot['typeConfig']);
		}
		if (is_array($snapshot['a11yConfig'] ?? null)) {
			$form->setA11yConfig($snapshot['a11yConfig']);
		}
		if (is_array($snapshot['confirmationConfig'] ?? null)) {
			$conf = $snapshot['confirmationConfig'];
			if (isset($conf['redirectUrl']) && is_string($conf['redirectUrl'])) {
				$conf['redirectUrl'] = $this->confirmationResolver->sanitizeRedirectUrl($conf['redirectUrl']);
			}
			$form->setConfirmationConfig($conf);
		}
		if (is_array($snapshot['spamConfig'] ?? null)) {
			$form->setSpamConfig($snapshot['spamConfig']);
		}
		if (is_array($snapshot['uploadConfig'] ?? null)) {
			$form->setUploadConfig($snapshot['uploadConfig']);
		}
		if (is_array($snapshot['retentionConfig'] ?? null)) {
			$form->setRetentionConfig($snapshot['retentionConfig']);
		}
		if (is_array($snapshot['saveResumeConfig'] ?? null)) {
			$form->setSaveResumeConfig($snapshot['saveResumeConfig']);
		}
		if (is_array($snapshot['pdfConfig'] ?? null)) {
			$form->setPdfConfig($snapshot['pdfConfig']);
		}
		if (is_array($snapshot['objectMappings'] ?? null)) {
			/** @var list<array<string,mixed>> $mappings */
			$mappings = array_values(array_filter($snapshot['objectMappings'], 'is_array'));
			$form->setObjectMappings($mappings);
		}
		if (array_key_exists('captureWorkflowKey', $snapshot)) {
			$form->setCaptureWorkflowKey(is_string($snapshot['captureWorkflowKey']) ? $snapshot['captureWorkflowKey'] : null);
		}
		if (is_string($snapshot['editingMode'] ?? null)) {
			$form->setEditingMode($snapshot['editingMode']);
		}
	}

	/**
	 * @param array<string,mixed>|null $metadata
	 */
	public function record(
		FormDefinition $form,
		string $kind,
		?User $author,
		\DateTimeImmutable $now,
		?string $note = null,
		?array $metadata = null,
		bool $force = false,
	): ?FormRevision {
		$formId = (int) $form->getId();
		$snapshot = $this->snapshotFrom($form);
		$hash = CanonicalJson::hash($snapshot);
		$latest = $this->revisions->findLatestForForm($form->getSiteId(), $formId);
		$explicitCheckpoint = 'checkpoint' === $kind && null !== FormRevision::normalizeNote($note);

		if (!$force && !$explicitCheckpoint && null !== $latest && trim($latest->getContentHash()) === $hash) {
			$form->setLastCapturedHash($hash);

			return null;
		}

		$headsTable = $this->tableNames->resolve('form_revision_heads');
		$revNumber = (int) $this->connection->fetchOne(
			sprintf(
				'INSERT INTO %s (form_id, last_revision_number) VALUES (:formId, 1) '.
				'ON CONFLICT (form_id) DO UPDATE SET last_revision_number = %s.last_revision_number + 1 '.
				'RETURNING last_revision_number',
				$headsTable,
				$headsTable,
			),
			['formId' => $formId],
		);

		$revision = new FormRevision(
			siteId: $form->getSiteId(),
			formId: $formId,
			revisionNumber: $revNumber,
			kind: $kind,
			snapshot: $snapshot,
			contentHash: $hash,
			authorId: null !== $author?->getId() ? (int) $author->getId() : null,
			authorLabel: $author?->getUsername() ?? $author?->getUserIdentifier(),
			changeNote: $note,
			metadata: $metadata,
			createdAt: $now,
		);
		$this->entityManager->persist($revision);
		$form->setLastCapturedHash($hash);

		return $revision;
	}

	public function maybeCapturePreSaveAutosave(FormDefinition $form, ?User $incomingAuthor, \DateTimeImmutable $now): ?FormRevision
	{
		$snapshot = $this->snapshotFrom($form);
		$hash = CanonicalJson::hash($snapshot);
		if ($form->getLastCapturedHash() === $hash) {
			return null;
		}
		$incomingId = null !== $incomingAuthor?->getId() ? (int) $incomingAuthor->getId() : null;
		$authorChanged = null !== $form->getLastSavedBy() && $form->getLastSavedBy() !== $incomingId;
		$windowExpired = null === $form->getLastSavedAt() ||
			($now->getTimestamp() - $form->getLastSavedAt()->getTimestamp()) >= $this->autosaveWindowSeconds;

		if (!$authorChanged && !$windowExpired) {
			return null;
		}

		$prevAuthor = null !== $form->getLastSavedBy() ? $this->entityManager->find(User::class, $form->getLastSavedBy()) : null;

		return $this->record($form, 'autosave', $prevAuthor instanceof User ? $prevAuthor : null, $now);
	}

	/**
	 * @param array<string,mixed> $from
	 * @param array<string,mixed> $to
	 *
	 * @return array{metadata: array<string,array{from:mixed,to:mixed}>, fields: array{added:list<array<string,mixed>>, removed:list<array<string,mixed>>, modified:list<array{id:string,from:array<string,mixed>,to:array<string,mixed>}>, reordered:bool}, configs: array<string,array{from:mixed,to:mixed}>}
	 */
	public function diff(array $from, array $to): array
	{
		$metadata = [];
		foreach (self::METADATA_KEYS as $key) {
			$a = $from[$key] ?? null;
			$b = $to[$key] ?? null;
			if (CanonicalJson::encode($a) !== CanonicalJson::encode($b)) {
				$metadata[$key] = ['from' => $a, 'to' => $b];
			}
		}

		$fromFields = $this->indexFields(is_array($from['fieldsSchema'] ?? null) ? $from['fieldsSchema'] : []);
		$toFields = $this->indexFields(is_array($to['fieldsSchema'] ?? null) ? $to['fieldsSchema'] : []);

		$added = [];
		$removed = [];
		$modified = [];
		foreach ($toFields['map'] as $id => $field) {
			if (!isset($fromFields['map'][$id])) {
				$added[] = $field;
			} elseif (CanonicalJson::encode($fromFields['map'][$id]) !== CanonicalJson::encode($field)) {
				$modified[] = ['id' => $id, 'from' => $fromFields['map'][$id], 'to' => $field];
			}
		}
		foreach ($fromFields['map'] as $id => $field) {
			if (!isset($toFields['map'][$id])) {
				$removed[] = $field;
			}
		}
		$commonFrom = array_values(array_intersect($fromFields['order'], $toFields['order']));
		$commonTo = array_values(array_intersect($toFields['order'], $fromFields['order']));
		$reordered = $commonFrom !== $commonTo;

		$configs = [];
		foreach (self::CONFIG_KEYS as $key) {
			$a = $from[$key] ?? [];
			$b = $to[$key] ?? [];
			if (CanonicalJson::encode($a) !== CanonicalJson::encode($b)) {
				$configs[$key] = ['from' => $a, 'to' => $b];
			}
		}

		return [
			'metadata' => $metadata,
			'fields' => [
				'added' => $added,
				'removed' => $removed,
				'modified' => $modified,
				'reordered' => $reordered,
			],
			'configs' => $configs,
		];
	}

	public function pruneAutosaves(?int $siteId, int $olderThanDays, bool $dryRun = false): int
	{
		$days = max(1, $olderThanDays);
		$cutoff = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->modify(sprintf('-%d days', $days))->format('Y-m-d H:i:sP');
		$table = $this->tableNames->resolve('form_revisions');
		$where = "kind = 'autosave' AND created_at < :cutoff";
		$params = ['cutoff' => $cutoff];
		if (null !== $siteId && $siteId > 0) {
			$where .= ' AND site_id = :siteId';
			$params['siteId'] = $siteId;
		}

		if ($dryRun) {
			return (int) $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s WHERE %s', $table, $where), $params);
		}

		$deleted = (int) $this->connection->executeStatement(sprintf('DELETE FROM %s WHERE %s', $table, $where), $params);
		if ($deleted > 0) {
			$this->audit->record(
				summary: sprintf('Pruned %d form autosave revision(s) older than %d day(s)', $deleted, $days),
				action: 'form_revisions_pruned',
				objectType: 'form_revisions',
				details: ['deleted' => $deleted, 'olderThanDays' => $days],
				siteId: null !== $siteId && $siteId > 0 ? $siteId : null,
				actorType: 'system',
			);
		}

		return $deleted;
	}

	public function redactAuthor(int|string $userId): int
	{
		return (int) $this->connection->executeStatement(
			sprintf('UPDATE %s SET author_id = NULL, author_label = NULL WHERE author_id = :uid', $this->tableNames->resolve('form_revisions')),
			['uid' => $userId],
		);
	}

	/**
	 * @param array<int|string,mixed> $fields
	 *
	 * @return array{order: list<string>, map: array<string,array<string,mixed>>}
	 */
	private function indexFields(array $fields): array
	{
		$order = [];
		$map = [];
		$idx = 0;
		foreach ($fields as $field) {
			if (!is_array($field)) {
				continue;
			}
			$id = is_string($field['id'] ?? null) && '' !== trim($field['id']) ? trim($field['id']) :
				(is_string($field['name'] ?? null) && '' !== trim($field['name']) ? trim($field['name']) : 'field_'.$idx);
			$order[] = $id;
			$map[$id] = $field;
			++$idx;
		}

		return ['order' => $order, 'map' => $map];
	}
}
