<?php

declare(strict_types=1);

namespace iikiti\CMS\Settings;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Content\Revision\CanonicalJson;
use iikiti\CMS\ControlPlane\Settings\ControlPlaneSettingsSyncDispatcher;
use iikiti\CMS\ControlPlane\Settings\ProjectedSettingsStorageAdapter;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\SettingsRevision;
use iikiti\CMS\Entity\SettingsStateMeta;
use iikiti\CMS\Repository\Object\ApplicationRepository;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Repository\SettingsRevisionRepository;
use iikiti\CMS\Repository\SettingsStateMetaRepository;
use iikiti\CMS\Runtime\RuntimeModeContext;
use iikiti\CMS\Settings\Schema\SettingsPostSaveHookInterface;
use iikiti\CMS\Settings\Schema\SettingsSchema;
use iikiti\CMS\Settings\Schema\SettingsScope;
use iikiti\CMS\Settings\Schema\SettingsStorageAdapterInterface;
use iikiti\CMS\Settings\Storage\DbObjectSettingsStorageAdapter;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditingMode;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditingModeOverride;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditingModeResolver;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditorLockKey;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditorLockManager;
use iikiti\CMS\Web\BlockEditor\Collaboration\PresenceStore;
use iikiti\CMS\Web\BlockEditor\Collaboration\ResolvedEditingMode;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpFoundation\Response;

/**
 * Unified concurrency, secret-isolation, revision-history, and audit engine
 * for all Application, Site, User, and Plugin settings.
 */
final readonly class SettingsManager
{
	/**
	 * @param iterable<SettingsStorageAdapterInterface> $storageAdapters
	 * @param iterable<SettingsPostSaveHookInterface>   $postSaveHooks
	 */
	public function __construct(
		private EntityManagerInterface $entityManager,
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private SettingsSchemaRegistry $registry,
		private SettingsValidator $validator,
		private SettingsSecretFilter $secretFilter,
		private SettingsDiffer $differ,
		private SettingsStateMetaRepository $metaRepository,
		private SettingsRevisionRepository $revisionRepository,
		private EditingModeResolver $editingModeResolver,
		private EditorLockManager $lockManager,
		private PresenceStore $presenceStore,
		private AuditRecorder $auditRecorder,
		private SiteRepository $sites,
		private ApplicationRepository $applications,
		#[AutowireIterator('iikiti.cms.settings_storage_adapter')]
		private iterable $storageAdapters = [],
		#[AutowireIterator('iikiti.cms.settings_post_save_hook')]
		private iterable $postSaveHooks = [],
		#[Autowire('%content_revisions_autosave_window%')]
		private int $autosaveWindowSeconds = 600,
		private ?RuntimeModeContext $runtimeMode = null,
		private ?ProjectedSettingsStorageAdapter $projectedAdapter = null,
		private ?ControlPlaneSettingsSyncDispatcher $settingsSyncDispatcher = null,
	) {
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public function read(SettingsScope $scope, int $targetId, string $namespace): ?array
	{
		$schema = $this->registry->get($namespace);
		if (null === $schema || !$schema->supportsScope($scope)) {
			return null;
		}

		$adapter = $this->resolveAdapter($schema, $scope);
		$raw = $adapter->read($schema, $scope, $targetId);
		$merged = array_merge($schema->defaults(), $raw);
		$masked = $this->secretFilter->redactForSnapshot($schema, $merged);

		$meta = $this->metaRepository->find([
			'scope' => $scope->value,
			'targetId' => $targetId,
			'namespace' => $namespace,
		]);
		$version = $meta instanceof SettingsStateMeta ? $meta->getVersion() : 1;
		$epoch = $meta instanceof SettingsStateMeta ? $meta->getContentEpoch() : 0;
		$editingModeOverride = $meta instanceof SettingsStateMeta ?
			(EditingModeOverride::tryFromNullable($meta->getEditingMode()) ?? EditingModeOverride::Inherit) :
			EditingModeOverride::Inherit;
		$resolvedMode = $this->resolveEditingMode($scope, $targetId, $editingModeOverride);
		$etag = sprintf('W/"settings-%s-%d-%s-v%d-e%d"', $scope->value, $targetId, $namespace, $version, $epoch);

		return [
			'schema' => $schema->toArray(),
			'values' => $masked,
			'version' => $version,
			'contentEpoch' => $epoch,
			'etag' => $etag,
			'editingMode' => $resolvedMode->toArray(),
		];
	}

	/**
	 * @param array<string,mixed> $incoming
	 * @param list<string>        $clearSecrets
	 *
	 * @return array{ok:bool, status:int, body:array<string,mixed>, etag?:string}
	 */
	public function save(
		SettingsScope $scope,
		int $targetId,
		string $namespace,
		array $incoming,
		?User $actor,
		?string $ifMatch = null,
		?string $lockToken = null,
		?string $tabId = null,
		?int $expectedEpoch = null,
		string $saveMode = 'manual',
		?string $note = null,
		array $clearSecrets = [],
		bool $requirePrecondition = true,
		bool $allowUnknownKeys = false,
	): array {
		$schema = $this->registry->get($namespace);
		if (null === $schema || !$schema->supportsScope($scope)) {
			return ['ok' => false, 'status' => Response::HTTP_NOT_FOUND, 'body' => ['error' => 'Settings namespace not found.']];
		}

		if (SettingsScope::Application === $scope && true === $this->runtimeMode?->isSiteRuntime()) {
			return ['ok' => false, 'status' => Response::HTTP_FORBIDDEN, 'body' => ['error' => 'Application settings are read-only on a Site Runtime.']];
		}

		$siteId = $this->resolveSiteId($scope, $targetId);
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$adapter = $this->resolveAdapter($schema, $scope);

		/** @var array{ok:bool, status:int, body:array<string,mixed>, etag?:string} $result */
		$result = $this->entityManager->wrapInTransaction(function () use (
			$schema,
			$scope,
			$targetId,
			$namespace,
			$siteId,
			$incoming,
			$actor,
			$ifMatch,
			$lockToken,
			$tabId,
			$expectedEpoch,
			$saveMode,
			$note,
			$clearSecrets,
			$requirePrecondition,
			$allowUnknownKeys,
			$now,
			$adapter,
		): array {
			$meta = $this->lockMeta($scope, $targetId, $namespace, $siteId);
			$preconditionError = $this->assertWritePreconditions(
				$meta,
				$scope,
				$targetId,
				$namespace,
				$siteId,
				$actor,
				$ifMatch,
				$lockToken,
				$tabId,
				$expectedEpoch,
				$requirePrecondition,
				$schema,
				$adapter,
			);
			if (null !== $preconditionError) {
				return $preconditionError;
			}

			$adapter->lock($schema, $scope, $targetId);
			$currentLive = array_merge($schema->defaults(), $adapter->read($schema, $scope, $targetId));
			$secretResult = $this->secretFilter->mergePreservingSecrets($schema, $incoming, $currentLive, $clearSecrets);

			$validated = $this->validator->validateAndNormalize(
				$schema,
				$scope,
				$targetId,
				$secretResult['merged'],
				$currentLive,
				$allowUnknownKeys,
			);
			if ([] !== $validated['errors']) {
				return [
					'ok' => false,
					'status' => Response::HTTP_UNPROCESSABLE_ENTITY,
					'body' => ['error' => 'Validation failed.', 'details' => $validated['errors']],
				];
			}

			$preSaveRedacted = $this->secretFilter->redactForSnapshot($schema, $currentLive);
			$nextValues = $validated['values'];
			$nextRedacted = $this->secretFilter->redactForSnapshot($schema, $nextValues);

			// Capture pre-save autosave if coalescing rules trigger
			if ('autosave' === $saveMode) {
				$this->maybeCapturePreSaveAutosave($meta, $preSaveRedacted, $actor, $now);
			}

			$adapter->write(
				$schema,
				$scope,
				$targetId,
				$nextValues,
				$secretResult['rotatedKeys'],
				$secretResult['clearedKeys'],
			);
			$meta->incrementVersion();
			$meta->setLastSavedBy(null !== $actor?->getId() ? (int) $actor->getId() : null);
			$meta->setLastSavedAt($now);

			$revision = null;
			if ('autosave' !== $saveMode) {
				$revision = $this->recordRevision(
					$meta,
					'save',
					$nextRedacted,
					$actor,
					$now,
					$note,
					[
						'rotatedSecrets' => $secretResult['rotatedKeys'],
						'clearedSecrets' => $secretResult['clearedKeys'],
					],
				);
			}

			$this->entityManager->flush();

			foreach ($this->postSaveHooks as $hook) {
				if ($hook->supports($namespace)) {
					$hook->onAfterSave($schema, $scope, $targetId, $nextRedacted);
				}
			}

			$diff = $this->differ->diff($schema, $preSaveRedacted, $nextRedacted);
			$changedKeys = array_values(array_unique([
				...array_keys($diff['added']),
				...array_keys($diff['removed']),
				...array_keys($diff['changed']),
				...$secretResult['rotatedKeys'],
				...$secretResult['clearedKeys'],
			]));

			$this->auditRecorder->record(
				summary: sprintf('Updated %s settings (%s #%d)', $namespace, $scope->value, $targetId),
				action: 'settings_updated',
				objectType: 'settings_state_meta',
				objectId: $targetId,
				details: [
					'scope' => $scope->value,
					'namespace' => $namespace,
					'version' => $meta->getVersion(),
					'revisionNumber' => $revision?->getRevisionNumber(),
					'saveMode' => $saveMode,
					'changedKeys' => $changedKeys,
				],
				siteId: $siteId > 0 ? $siteId : null,
				actorType: null === $actor ? 'system' : 'user',
			);

			$etag = $meta->computeEtag();

			return [
				'ok' => true,
				'status' => Response::HTTP_OK,
				'etag' => $etag,
				'body' => [
					'values' => $nextRedacted,
					'version' => $meta->getVersion(),
					'contentEpoch' => $meta->getContentEpoch(),
					'etag' => $etag,
					'revision' => $revision?->toMetadataArray(),
				],
			];
		});

		if ($result['ok']) {
			$this->settingsSyncDispatcher?->onSettingsCommitted($scope, $targetId, $namespace);
		}

		return $result;
	}

	/**
	 * @return array{ok:bool, status:int, body:array<string,mixed>, etag?:string}
	 */
	public function updateEditingMode(
		SettingsScope $scope,
		int $targetId,
		string $namespace,
		string $editingMode,
		User $actor,
		?string $ifMatch = null,
		?string $lockToken = null,
		?string $tabId = null,
	): array {
		$schema = $this->registry->get($namespace);
		if (null === $schema || !$schema->supportsScope($scope)) {
			return ['ok' => false, 'status' => Response::HTTP_NOT_FOUND, 'body' => ['error' => 'Settings namespace not found.']];
		}
		$parsed = EditingModeOverride::tryFromNullable($editingMode);
		if (null === $parsed) {
			return ['ok' => false, 'status' => Response::HTTP_BAD_REQUEST, 'body' => ['error' => 'Invalid editing mode.']];
		}
		if (SettingsScope::Application === $scope && true === $this->runtimeMode?->isSiteRuntime()) {
			return ['ok' => false, 'status' => Response::HTTP_FORBIDDEN, 'body' => ['error' => 'Application settings are read-only on a Site Runtime.']];
		}

		$siteId = $this->resolveSiteId($scope, $targetId);
		$adapter = $this->resolveAdapter($schema, $scope);

		/** @var array{ok:bool, status:int, body:array<string,mixed>, etag?:string} $result */
		$result = $this->entityManager->wrapInTransaction(function () use (
			$schema,
			$scope,
			$targetId,
			$namespace,
			$siteId,
			$parsed,
			$actor,
			$ifMatch,
			$lockToken,
			$tabId,
			$adapter,
		): array {
			$meta = $this->lockMeta($scope, $targetId, $namespace, $siteId);
			$preconditionError = $this->assertWritePreconditions(
				$meta,
				$scope,
				$targetId,
				$namespace,
				$siteId,
				$actor,
				$ifMatch,
				$lockToken,
				$tabId,
				null,
				false,
				$schema,
				$adapter,
			);
			if (null !== $preconditionError) {
				return $preconditionError;
			}

			$meta->setEditingMode($parsed->value);
			$meta->incrementVersion();
			$this->entityManager->flush();

			$resolved = $this->resolveEditingMode($scope, $targetId, $parsed);
			$this->auditRecorder->record(
				summary: sprintf('Updated editing mode for %s settings (%s #%d) to %s', $namespace, $scope->value, $targetId, $parsed->value),
				action: 'settings_editing_mode_updated',
				objectType: 'settings_state_meta',
				objectId: $targetId,
				details: ['scope' => $scope->value, 'namespace' => $namespace, 'editingMode' => $parsed->value],
				siteId: $siteId > 0 ? $siteId : null,
			);

			$etag = $meta->computeEtag();

			return [
				'ok' => true,
				'status' => Response::HTTP_OK,
				'etag' => $etag,
				'body' => [
					'editingMode' => $resolved->toArray(),
					'version' => $meta->getVersion(),
					'contentEpoch' => $meta->getContentEpoch(),
					'etag' => $etag,
				],
			];
		});

		return $result;
	}

	/**
	 * @return array{ok:bool, status:int, body:array<string,mixed>}
	 */
	public function createCheckpoint(
		SettingsScope $scope,
		int $targetId,
		string $namespace,
		User $actor,
		?string $note,
	): array {
		$schema = $this->registry->get($namespace);
		if (null === $schema || !$schema->supportsScope($scope)) {
			return ['ok' => false, 'status' => Response::HTTP_NOT_FOUND, 'body' => ['error' => 'Settings namespace not found.']];
		}
		if (SettingsScope::Application === $scope && true === $this->runtimeMode?->isSiteRuntime()) {
			return ['ok' => false, 'status' => Response::HTTP_FORBIDDEN, 'body' => ['error' => 'Application settings are read-only on a Site Runtime.']];
		}
		$siteId = $this->resolveSiteId($scope, $targetId);
		$adapter = $this->resolveAdapter($schema, $scope);
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

		$result = $this->entityManager->wrapInTransaction(function () use ($schema, $scope, $targetId, $namespace, $siteId, $actor, $note, $adapter, $now): array {
			$meta = $this->lockMeta($scope, $targetId, $namespace, $siteId);
			$current = array_merge($schema->defaults(), $adapter->read($schema, $scope, $targetId));
			$redacted = $this->secretFilter->redactForSnapshot($schema, $current);
			$revision = $this->recordRevision($meta, 'checkpoint', $redacted, $actor, $now, $note, force: true);
			$this->entityManager->flush();

			$this->auditRecorder->record(
				summary: sprintf('Created checkpoint revision #%d for %s settings', $revision?->getRevisionNumber() ?? 0, $namespace),
				action: 'settings_revision_checkpoint',
				objectType: 'settings_revisions',
				objectId: $targetId,
				details: ['scope' => $scope->value, 'namespace' => $namespace, 'revisionNumber' => $revision?->getRevisionNumber(), 'note' => $note],
				siteId: $siteId > 0 ? $siteId : null,
			);

			return [
				'ok' => true,
				'status' => Response::HTTP_CREATED,
				'body' => ['revision' => $revision?->toFullArray()],
			];
		});

		return $result;
	}

	/**
	 * @return array{ok:bool, status:int, body:array<string,mixed>, etag?:string}
	 */
	public function restoreRevision(
		SettingsScope $scope,
		int $targetId,
		string $namespace,
		int $revisionNumber,
		User $actor,
		?string $note = null,
		?string $ifMatch = null,
		?string $lockToken = null,
		?string $tabId = null,
	): array {
		$schema = $this->registry->get($namespace);
		if (null === $schema || !$schema->supportsScope($scope)) {
			return ['ok' => false, 'status' => Response::HTTP_NOT_FOUND, 'body' => ['error' => 'Settings namespace not found.']];
		}

		if (SettingsScope::Application === $scope && true === $this->runtimeMode?->isSiteRuntime()) {
			return ['ok' => false, 'status' => Response::HTTP_FORBIDDEN, 'body' => ['error' => 'Application settings are read-only on a Site Runtime.']];
		}

		$siteId = $this->resolveSiteId($scope, $targetId);
		$adapter = $this->resolveAdapter($schema, $scope);
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

		/** @var array{ok:bool, status:int, body:array<string,mixed>, etag?:string} $result */
		$result = $this->entityManager->wrapInTransaction(function () use (
			$schema,
			$scope,
			$targetId,
			$namespace,
			$siteId,
			$revisionNumber,
			$actor,
			$note,
			$ifMatch,
			$lockToken,
			$tabId,
			$adapter,
			$now,
		): array {
			$meta = $this->lockMeta($scope, $targetId, $namespace, $siteId);
			$preconditionError = $this->assertWritePreconditions(
				$meta,
				$scope,
				$targetId,
				$namespace,
				$siteId,
				$actor,
				$ifMatch,
				$lockToken,
				$tabId,
				null,
				true,
				$schema,
				$adapter,
			);
			if (null !== $preconditionError) {
				return $preconditionError;
			}

			$targetRevision = $this->revisionRepository->findOneByNumber($scope->value, $targetId, $namespace, $revisionNumber);
			if (!$targetRevision instanceof SettingsRevision) {
				return ['ok' => false, 'status' => Response::HTTP_NOT_FOUND, 'body' => ['error' => 'Revision not found.']];
			}

			$adapter->lock($schema, $scope, $targetId);
			$currentLive = array_merge($schema->defaults(), $adapter->read($schema, $scope, $targetId));
			// Preserve live secrets untouched when rolling back to a redacted snapshot
			$secretResult = $this->secretFilter->mergePreservingSecrets($schema, $targetRevision->getSnapshot(), $currentLive);
			$validated = $this->validator->validateAndNormalize($schema, $scope, $targetId, $secretResult['merged'], $currentLive, allowUnknownKeys: true);
			if ([] !== $validated['errors']) {
				return [
					'ok' => false,
					'status' => Response::HTTP_UNPROCESSABLE_ENTITY,
					'body' => ['error' => 'Cannot restore revision: validation failed.', 'details' => $validated['errors']],
				];
			}

			$adapter->write($schema, $scope, $targetId, $validated['values'], [], []);
			$meta->incrementVersion();
			$meta->incrementContentEpoch();
			$meta->setLastSavedBy(null !== $actor->getId() ? (int) $actor->getId() : null);
			$meta->setLastSavedAt($now);

			$restoredRedacted = $this->secretFilter->redactForSnapshot($schema, $validated['values']);
			$newRevision = $this->recordRevision(
				$meta,
				'restore',
				$restoredRedacted,
				$actor,
				$now,
				$note,
				['restored_from_revision' => $revisionNumber],
				force: true,
			);
			$this->entityManager->flush();

			foreach ($this->postSaveHooks as $hook) {
				if ($hook->supports($namespace)) {
					$hook->onAfterSave($schema, $scope, $targetId, $restoredRedacted);
				}
			}

			$contextType = self::contextType($scope, $namespace);
			$this->presenceStore->setContentReplaced(
				$contextType,
				$targetId,
				$meta->getContentEpoch(),
				$newRevision?->getRevisionNumber() ?? 0,
				$actor->getUsername() ?? $actor->getUserIdentifier(),
			);

			$this->auditRecorder->record(
				summary: sprintf('Restored %s settings (%s #%d) to revision #%d', $namespace, $scope->value, $targetId, $revisionNumber),
				action: 'settings_revision_restored',
				objectType: 'settings_revisions',
				objectId: $targetId,
				details: [
					'scope' => $scope->value,
					'namespace' => $namespace,
					'restoredFrom' => $revisionNumber,
					'newRevision' => $newRevision?->getRevisionNumber(),
					'version' => $meta->getVersion(),
					'contentEpoch' => $meta->getContentEpoch(),
				],
				siteId: $siteId > 0 ? $siteId : null,
			);

			$etag = $meta->computeEtag();

			return [
				'ok' => true,
				'status' => Response::HTTP_OK,
				'etag' => $etag,
				'body' => [
					'values' => $restoredRedacted,
					'version' => $meta->getVersion(),
					'contentEpoch' => $meta->getContentEpoch(),
					'etag' => $etag,
					'revision' => $newRevision?->toMetadataArray(),
				],
			];
		});

		if ($result['ok']) {
			$this->settingsSyncDispatcher?->onSettingsCommitted($scope, $targetId, $namespace);
		}

		return $result;
	}

	/**
	 * @return list<array<string,mixed>>
	 */
	public function listRevisions(SettingsScope $scope, int $targetId, string $namespace, ?int $before = null, ?string $kind = null, int $limit = 30): array
	{
		return array_map(
			static fn (SettingsRevision $r): array => $r->toMetadataArray(),
			$this->revisionRepository->findForTarget($scope->value, $targetId, $namespace, $before, $kind, $limit),
		);
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public function getRevision(SettingsScope $scope, int $targetId, string $namespace, int $revisionNumber): ?array
	{
		$schema = $this->registry->get($namespace);
		$rev = $this->revisionRepository->findOneByNumber($scope->value, $targetId, $namespace, $revisionNumber);
		if (!$rev instanceof SettingsRevision) {
			return null;
		}
		$full = $rev->toFullArray();
		if (null !== $schema) {
			$full['snapshot'] = $this->secretFilter->redactForSnapshot($schema, $rev->getSnapshot());
		}

		return $full;
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public function diffRevisions(SettingsScope $scope, int $targetId, string $namespace, string $fromRef, string $toRef): ?array
	{
		$schema = $this->registry->get($namespace);
		if (null === $schema || !$schema->supportsScope($scope)) {
			return null;
		}
		$from = $this->resolveSnapshotRef($schema, $scope, $targetId, $namespace, $fromRef);
		$to = $this->resolveSnapshotRef($schema, $scope, $targetId, $namespace, $toRef);
		if (null === $from || null === $to) {
			return null;
		}

		return [
			'from' => $fromRef,
			'to' => $toRef,
			'diff' => $this->differ->diff($schema, $from, $to),
		];
	}

	public function redactAuthor(int|string $userId): int
	{
		return (int) $this->connection->executeStatement(
			sprintf('UPDATE %s SET author_id = NULL, author_label = NULL WHERE author_id = :uid', $this->tableNames->resolve('settings_revisions')),
			['uid' => $userId],
		);
	}

	public function resolveEditingMode(SettingsScope $scope, int $targetId, EditingModeOverride $override): ResolvedEditingMode
	{
		$site = SettingsScope::Site === $scope ? $this->sites->find($targetId, null, null, ['filterBySite' => false]) : null;
		$app = SettingsScope::Application === $scope ? $this->applications->find($targetId) : null;

		return $this->editingModeResolver->resolveForOverride(
			$override,
			$site instanceof Site ? $site : null,
			$app instanceof Application ? $app : null,
		);
	}

	public static function contextType(SettingsScope $scope, string $namespace): string
	{
		return sprintf('settings:%s:%s', $scope->value, $namespace);
	}

	public static function parseIfMatchVersion(?string $ifMatch): ?int
	{
		if (null === $ifMatch || '' === trim($ifMatch)) {
			return null;
		}
		$trimmed = trim($ifMatch);
		if (ctype_digit($trimmed)) {
			return (int) $trimmed;
		}
		if (1 === preg_match('/-v(\d+)-e\d+"?$/', $trimmed, $m)) {
			return (int) $m[1];
		}

		return null;
	}

	public static function parseIfMatchEpoch(?string $ifMatch): ?int
	{
		if (null === $ifMatch || '' === trim($ifMatch)) {
			return null;
		}
		if (1 === preg_match('/-v\d+-e(\d+)"?$/', trim($ifMatch), $m)) {
			return (int) $m[1];
		}

		return null;
	}

	private function lockMeta(SettingsScope $scope, int $targetId, string $namespace, int $siteId): SettingsStateMeta
	{
		$table = $this->tableNames->resolve('settings_state_meta');
		// First-write-safe upsert followed by row lock
		$this->connection->executeStatement(
			sprintf(
				'INSERT INTO %s (scope, target_id, namespace, site_id, version, content_epoch, editing_mode) VALUES (:scope, :targetId, :ns, :siteId, 1, 0, \'inherit\') ON CONFLICT (scope, target_id, namespace) DO NOTHING',
				$table,
			),
			['scope' => $scope->value, 'targetId' => $targetId, 'ns' => $namespace, 'siteId' => $siteId],
		);
		$this->connection->fetchOne(
			sprintf('SELECT version FROM %s WHERE scope = :scope AND target_id = :targetId AND namespace = :ns FOR UPDATE', $table),
			['scope' => $scope->value, 'targetId' => $targetId, 'ns' => $namespace],
		);

		$meta = $this->metaRepository->find([
			'scope' => $scope->value,
			'targetId' => $targetId,
			'namespace' => $namespace,
		]);
		if (!$meta instanceof SettingsStateMeta) {
			throw new \RuntimeException(sprintf('Unable to lock settings_state_meta for %s/%d/%s.', $scope->value, $targetId, $namespace));
		}
		$this->entityManager->refresh($meta);

		return $meta;
	}

	/**
	 * @return array{ok:bool, status:int, body:array<string,mixed>}|null
	 */
	private function assertWritePreconditions(
		SettingsStateMeta $meta,
		SettingsScope $scope,
		int $targetId,
		string $namespace,
		int $siteId,
		?User $actor,
		?string $ifMatch,
		?string $lockToken,
		?string $tabId,
		?int $expectedEpoch,
		bool $requirePrecondition,
		SettingsSchema $schema,
		SettingsStorageAdapterInterface $adapter,
	): ?array {
		$override = EditingModeOverride::tryFromNullable($meta->getEditingMode()) ?? EditingModeOverride::Inherit;
		$resolvedMode = $this->resolveEditingMode($scope, $targetId, $override);
		if (EditingMode::Exclusive === $resolvedMode->effectiveMode && $actor instanceof User) {
			$lockKey = EditorLockKey::for($siteId, self::contextType($scope, $namespace), $targetId);
			$userId = (int) ($actor->getId() ?? 0);
			if (null === $lockToken || '' === trim($lockToken) || null === $tabId || '' === trim($tabId)) {
				return [
					'ok' => false,
					'status' => Response::HTTP_LOCKED,
					'body' => [
						'error' => 'Exclusive editing lock required.',
						'lockStatus' => 'missing',
						'lockHolder' => $this->lockManager->currentHolder($lockKey),
					],
				];
			}
			$validation = $this->lockManager->validateWriteAccess($lockKey, $userId, $tabId, $lockToken);
			if (!$validation->allowed) {
				return [
					'ok' => false,
					'status' => Response::HTTP_LOCKED,
					'body' => [
						'error' => 'Exclusive editing lock is expired or held by another editor.',
						'lockStatus' => null !== $validation->holder ? 'locked_by_other' : 'expired',
						'lockHolder' => $validation->holder,
					],
				];
			}
		}

		if (null !== $expectedEpoch && $expectedEpoch !== $meta->getContentEpoch()) {
			return [
				'ok' => false,
				'status' => Response::HTTP_CONFLICT,
				'body' => [
					'error' => 'stale_epoch',
					'currentEpoch' => $meta->getContentEpoch(),
					'currentVersion' => $meta->getVersion(),
					'etag' => $meta->computeEtag(),
					'contentReplaced' => $this->presenceStore->getContentReplaced(self::contextType($scope, $namespace), $targetId),
				],
			];
		}

		if (null === $ifMatch || '' === trim($ifMatch)) {
			if ($requirePrecondition) {
				return [
					'ok' => false,
					'status' => Response::HTTP_PRECONDITION_REQUIRED,
					'body' => [
						'error' => 'precondition_required',
						'currentVersion' => $meta->getVersion(),
						'currentEpoch' => $meta->getContentEpoch(),
						'etag' => $meta->computeEtag(),
					],
				];
			}

			return null;
		}

		$expectedVersion = self::parseIfMatchVersion($ifMatch);
		$ifMatchEpoch = self::parseIfMatchEpoch($ifMatch);
		if (null !== $ifMatchEpoch && $ifMatchEpoch !== $meta->getContentEpoch()) {
			return [
				'ok' => false,
				'status' => Response::HTTP_CONFLICT,
				'body' => [
					'error' => 'stale_epoch',
					'currentEpoch' => $meta->getContentEpoch(),
					'currentVersion' => $meta->getVersion(),
					'etag' => $meta->computeEtag(),
					'contentReplaced' => $this->presenceStore->getContentReplaced(self::contextType($scope, $namespace), $targetId),
				],
			];
		}
		if (null === $expectedVersion || $expectedVersion !== $meta->getVersion()) {
			$current = array_merge($schema->defaults(), $adapter->read($schema, $scope, $targetId));

			return [
				'ok' => false,
				'status' => Response::HTTP_CONFLICT,
				'body' => [
					'error' => 'version_conflict',
					'currentVersion' => $meta->getVersion(),
					'currentEpoch' => $meta->getContentEpoch(),
					'etag' => $meta->computeEtag(),
					'values' => $this->secretFilter->redactForSnapshot($schema, $current),
				],
			];
		}

		return null;
	}

	/**
	 * @param array<string,mixed> $preSaveSnapshot
	 */
	private function maybeCapturePreSaveAutosave(
		SettingsStateMeta $meta,
		array $preSaveSnapshot,
		?User $incomingActor,
		\DateTimeImmutable $now,
	): void {
		$hash = CanonicalJson::hash($preSaveSnapshot);
		if ($meta->getLastCapturedHash() === $hash) {
			return;
		}
		$incomingId = null !== $incomingActor?->getId() ? (int) $incomingActor->getId() : null;
		$authorChanged = null !== $meta->getLastSavedBy() && $meta->getLastSavedBy() !== $incomingId;
		$windowExpired = null === $meta->getLastSavedAt() ||
			($now->getTimestamp() - $meta->getLastSavedAt()->getTimestamp()) >= $this->autosaveWindowSeconds;

		if (!$authorChanged && !$windowExpired) {
			return;
		}

		$prevAuthor = null !== $meta->getLastSavedBy() ? $this->entityManager->find(User::class, $meta->getLastSavedBy()) : null;
		$this->recordRevision(
			$meta,
			'autosave',
			$preSaveSnapshot,
			$prevAuthor instanceof User ? $prevAuthor : null,
			$now,
		);
	}

	/**
	 * @param array<string,mixed>      $redactedSnapshot
	 * @param array<string,mixed>|null $metadata
	 */
	private function recordRevision(
		SettingsStateMeta $meta,
		string $kind,
		array $redactedSnapshot,
		?User $author,
		\DateTimeImmutable $now,
		?string $note = null,
		?array $metadata = null,
		bool $force = false,
	): ?SettingsRevision {
		$hash = CanonicalJson::hash($redactedSnapshot);
		$latest = $this->revisionRepository->findLatest($meta->getScope(), $meta->getTargetId(), $meta->getNamespace());
		$explicitCheckpoint = 'checkpoint' === $kind && null !== SettingsRevision::normalizeNote($note);
		if (!$force && !$explicitCheckpoint && null !== $latest && trim($latest->getContentHash()) === $hash) {
			$meta->setLastCapturedHash($hash);

			return null;
		}

		$revNumber = (int) $this->connection->fetchOne(
			sprintf(
				'INSERT INTO %s (scope, target_id, namespace, last_revision_number) VALUES (:scope, :targetId, :ns, 1) '.
				'ON CONFLICT (scope, target_id, namespace) DO UPDATE SET last_revision_number = %s.last_revision_number + 1 '.
				'RETURNING last_revision_number',
				$this->tableNames->resolve('settings_revision_heads'),
				$this->tableNames->resolve('settings_revision_heads'),
			),
			['scope' => $meta->getScope(), 'targetId' => $meta->getTargetId(), 'ns' => $meta->getNamespace()],
		);

		$revision = new SettingsRevision(
			siteId: $meta->getSiteId(),
			scope: $meta->getScope(),
			targetId: $meta->getTargetId(),
			namespace: $meta->getNamespace(),
			revisionNumber: $revNumber,
			kind: $kind,
			snapshot: $redactedSnapshot,
			contentHash: $hash,
			authorId: null !== $author?->getId() ? (int) $author->getId() : null,
			authorLabel: $author?->getUsername() ?? $author?->getUserIdentifier(),
			changeNote: $note,
			metadata: $metadata,
			createdAt: $now,
		);
		$this->entityManager->persist($revision);
		$meta->setLastCapturedHash($hash);

		return $revision;
	}

	/**
	 * @return array<string,mixed>|null
	 */
	private function resolveSnapshotRef(SettingsSchema $schema, SettingsScope $scope, int $targetId, string $namespace, string $ref): ?array
	{
		if ('current' === $ref) {
			$current = array_merge($schema->defaults(), $this->resolveAdapter($schema, $scope)->read($schema, $scope, $targetId));

			return $this->secretFilter->redactForSnapshot($schema, $current);
		}
		if (ctype_digit($ref)) {
			$rev = $this->revisionRepository->findOneByNumber($scope->value, $targetId, $namespace, (int) $ref);

			return $rev?->getSnapshot();
		}

		return null;
	}

	private function resolveAdapter(SettingsSchema $schema, ?SettingsScope $scope = null): SettingsStorageAdapterInterface
	{
		if (
			SettingsScope::Application === $scope &&
			true === $this->runtimeMode?->isSiteRuntime() &&
			null !== $this->projectedAdapter
		) {
			return $this->projectedAdapter;
		}

		$key = $schema->storageAdapterKey ?? DbObjectSettingsStorageAdapter::KEY;
		foreach ($this->storageAdapters as $adapter) {
			if ($adapter->key() === $key) {
				return $adapter;
			}
		}

		throw new \RuntimeException(sprintf('Settings storage adapter "%s" not found.', $key));
	}

	private function resolveSiteId(SettingsScope $scope, int $targetId): int
	{
		return SettingsScope::Site === $scope ? $targetId : 0;
	}
}
