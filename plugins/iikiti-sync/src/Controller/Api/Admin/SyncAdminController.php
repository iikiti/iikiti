<?php

declare(strict_types=1);

namespace iikiti\Extension\Sync\Controller\Api\Admin;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Transfer\ChangeSet\ChangeAction;
use iikiti\CMS\Transfer\ChangeSet\ChangeItem;
use iikiti\CMS\Transfer\ChangeSet\ChangeSet;
use iikiti\CMS\Transfer\ChangeSet\ConfigSyncStateStore;
use iikiti\CMS\Transfer\Config\ApplyContext;
use iikiti\CMS\Transfer\Config\ConfigCodecRegistry;
use iikiti\CMS\Transfer\Config\ConfigItem;
use iikiti\CMS\Transfer\Config\ConfigRef;
use iikiti\Extension\Sync\Crypto\SyncCredentialKeyring;
use iikiti\Extension\Sync\Service\AutoSyncOrchestrator;
use iikiti\Extension\Sync\Service\SyncApplyContext;
use iikiti\Extension\Sync\Service\SyncChangeLogRecorder;
use iikiti\Extension\Sync\Service\SyncConflictManager;
use iikiti\Extension\Sync\Service\SyncLeaseManager;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Admin and peer-sync API endpoints for `iikiti-sync`.
 *
 * Security invariants:
 * - Production denies inbound push by default (`accepts_inbound_push = false`).
 * - Peer endpoints bind `peerInstanceId` to an authenticated per-peer service
 *   credential (`X-Sync-Peer-Token`), never trusting an unverified body field.
 * - `/bundles/apply` requires a valid fencing token unconditionally (`409` on
 *   missing/stale token), computes actual local hashes server-side for CAS,
 *   applies accepted items transactionally, and quarantines real conflicts.
 * - All JSON responses emit `Cache-Control: private, no-store`.
 */
#[Route('/api/admin/sync', name: 'api_admin_sync_')]
final class SyncAdminController extends AppController
{
	public function __construct(
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly SiteAccessPolicy $siteAccess,
		private readonly SyncLeaseManager $leases,
		private readonly SyncChangeLogRecorder $changeLog,
		private readonly SyncConflictManager $conflicts,
		private readonly AutoSyncOrchestrator $orchestrator,
		private readonly SyncApplyContext $applyContext,
		private readonly ConfigCodecRegistry $codecs,
		private readonly ConfigSyncStateStore $stateStore,
		private readonly SyncCredentialKeyring $keyring,
	) {
	}

	#[Route('/lease', name: 'lease', methods: ['POST'])]
	public function lease(Request $request): JsonResponse
	{
		$data = $this->decodeJson($request);
		$claimedPeerId = is_string($data['peerInstanceId'] ?? null) ? trim($data['peerInstanceId']) : '';
		$peerId = $this->authenticatePeerOrAdmin($request, $claimedPeerId);
		if (null === $peerId) {
			return $this->privateJson(['error' => 'Forbidden.'], Response::HTTP_FORBIDDEN);
		}

		$action = is_string($data['action'] ?? null) ? strtolower(trim($data['action'])) : 'acquire';

		if ('renew' === $action) {
			$token = isset($data['fencingToken']) && is_numeric($data['fencingToken']) ? (int) $data['fencingToken'] : 0;
			$ok = $this->leases->renew($peerId, $token);

			return $this->privateJson(['renewed' => $ok], $ok ? Response::HTTP_OK : Response::HTTP_CONFLICT);
		}

		if ('release' === $action) {
			$token = isset($data['fencingToken']) && is_numeric($data['fencingToken']) ? (int) $data['fencingToken'] : 0;
			$this->leases->release($peerId, $token);

			return $this->privateJson(['released' => true]);
		}

		$lease = $this->leases->acquire($peerId);
		if (null === $lease) {
			return $this->privateJson(['error' => 'Lease is currently held by an active coordinator.'], Response::HTTP_CONFLICT);
		}

		return $this->privateJson($lease);
	}

	#[Route('/changelog', name: 'changelog', methods: ['GET'])]
	public function changelog(Request $request): JsonResponse
	{
		$claimedPeerId = trim((string) $request->query->get('peerInstanceId', ''));
		$peerId = $this->authenticatePeerOrAdmin($request, $claimedPeerId);
		if (null === $peerId) {
			return $this->privateJson(['error' => 'Forbidden.'], Response::HTTP_FORBIDDEN);
		}

		$horizon = trim((string) $request->query->get('sinceHorizon', '0'));
		$limit = max(1, min(1000, (int) $request->query->get('limit', '500')));

		$policy = $this->findEnabledPolicyForPeer($peerId, requireInboundPush: false);
		if (null === $policy) {
			return $this->privateJson(['error' => 'No enabled sync policy covers this peer.'], Response::HTTP_FORBIDDEN);
		}

		$result = $this->changeLog->readSinceHorizon('' !== $horizon ? $horizon : '0', $limit);
		$filtered = [];
		foreach ($result['entries'] as $entry) {
			$type = (string) ($entry['type'] ?? '');
			$siteKey = (string) ($entry['site_key'] ?? 'global');
			if (!in_array($type, $policy['resource_types'], true)) {
				continue;
			}
			if (null !== $policy['site_uuid'] && '' !== $policy['site_uuid'] && strtolower($policy['site_uuid']) !== strtolower($siteKey)) {
				continue;
			}
			$filtered[] = $entry;
		}

		return $this->privateJson([
			'horizon' => $result['horizon'],
			'entries' => $filtered,
		]);
	}

	#[Route('/bundles/apply', name: 'bundle_apply', methods: ['POST'])]
	public function applyBundle(Request $request): JsonResponse
	{
		$data = $this->decodeJson($request);
		$claimedPeerId = is_string($data['peerInstanceId'] ?? null) ? trim($data['peerInstanceId']) : '';
		$peerId = $this->authenticatePeerOrAdmin($request, $claimedPeerId);
		if (null === $peerId) {
			return $this->privateJson(['error' => 'Forbidden.'], Response::HTTP_FORBIDDEN);
		}

		$policy = $this->findEnabledPolicyForPeer($peerId, requireInboundPush: true);
		if (null === $policy) {
			return $this->privateJson(['error' => 'Inbound push is denied for this peer.'], Response::HTTP_FORBIDDEN);
		}

		// Fencing token is unconditionally required on inbound push.
		$fencingToken = $data['fencingToken'] ?? null;
		if (!is_int($fencingToken) && !(is_string($fencingToken) && ctype_digit($fencingToken))) {
			return $this->privateJson(['error' => 'A valid fencingToken is required for inbound push.'], Response::HTTP_CONFLICT);
		}
		if ((int) $fencingToken <= 0 || !$this->leases->isValidFencingToken($peerId, (int) $fencingToken)) {
			return $this->privateJson(['error' => 'Stale or expired fencing token.'], Response::HTTP_CONFLICT);
		}

		$rawItems = is_array($data['items'] ?? null) ? $data['items'] : [];
		$parsedItems = [];
		$changeItems = [];

		foreach ($rawItems as $raw) {
			if (!is_array($raw) || !is_string($raw['type'] ?? null) || !is_string($raw['key'] ?? null)) {
				return $this->privateJson(['error' => 'Malformed sync bundle item.'], Response::HTTP_BAD_REQUEST);
			}
			$item = ConfigItem::fromPayload(
				type: $raw['type'],
				key: $raw['key'],
				displayKey: is_string($raw['displayKey'] ?? null) ? $raw['displayKey'] : $raw['key'],
				siteKey: is_string($raw['siteKey'] ?? null) ? $raw['siteKey'] : ConfigRef::GLOBAL_SITE_KEY,
				payload: is_array($raw['payload'] ?? null) ? $raw['payload'] : [],
			);

			if (!$this->orchestrator->isItemAuthorizedByPolicy($policy, $item, isInboundPush: true)) {
				return $this->privateJson(
					['error' => sprintf('Item "%s:%s" is outside the authorized inbound policy scope.', $item->type, $item->key)],
					Response::HTTP_FORBIDDEN,
				);
			}

			$parsedItems[] = [
				'item' => $item,
				'baseHash' => is_string($raw['baseHash'] ?? null) ? $raw['baseHash'] : null,
			];
			$changeItems[] = new ChangeItem(ChangeAction::UPDATE, $item->ref(), $item);
		}

		$breaker = $this->orchestrator->checkCircuitBreaker(
			new ChangeSet('remote:'.$peerId, $changeItems),
			$policy['max_changes_per_run'],
			$policy['max_deletes_per_run'],
		);
		if ($breaker['tripped']) {
			return $this->privateJson(['error' => $breaker['reason'], 'circuitBreakerTripped' => true], Response::HTTP_TOO_MANY_REQUESTS);
		}

		$correlationId = is_string($data['correlationId'] ?? null) ? $data['correlationId'] : bin2hex(random_bytes(8));
		$visited = is_array($data['visitedInstanceIds'] ?? null) ?
			array_values(array_filter($data['visitedInstanceIds'], 'is_string')) :
			[];

		$siteIdByUuid = $this->loadSiteIdByUuid();
		$sourceLabel = 'remote:'.$peerId;
		$applyCtx = new ApplyContext(
			dryRun: false,
			allowDelete: false,
			allowBreaking: false,
			actorId: 'system',
			sourceLabel: $sourceLabel,
			siteIdByUuid: $siteIdByUuid,
			publishOnSync: $policy['publish_on_sync'],
		);

		$results = $this->applyContext->run($peerId, $visited, $correlationId, function () use ($parsedItems, $policy, $applyCtx, $sourceLabel, $peerId, $visited, $correlationId): array {
			$summary = ['apply' => 0, 'converged' => 0, 'skip_deleted' => 0, 'conflict' => 0, 'conflicts' => []];

			$this->connection->beginTransaction();
			try {
				foreach ($parsedItems as $entry) {
					/** @var ConfigItem $item */
					$item = $entry['item'];
					$codec = $this->codecs->require($item->type);

					// Compute actual local hash server-side; never trust client-supplied hash.
					$localItem = $codec->findAndNormalize($item->ref());
					$currentLocalHash = $localItem?->hash;

					$outcome = $this->orchestrator->evaluateInboundItem($item, $currentLocalHash, $entry['baseHash']);
					++$summary[$outcome];

					if ('apply' === $outcome) {
						$codec->apply($item, $applyCtx);
						$postApply = $codec->findAndNormalize($item->ref());
						$targetHash = null !== $postApply ? $postApply->hash : $item->hash;
						$this->stateStore->record($sourceLabel, $item->type, $item->key, $item->hash, $targetHash, 'system');
						$this->changeLog->record($item->type, $item->key, $item->siteKey, 'upsert', $targetHash, $peerId, $visited, $correlationId);
					} elseif ('converged' === $outcome && null !== $currentLocalHash) {
						$this->stateStore->record($sourceLabel, $item->type, $item->key, $item->hash, $currentLocalHash, 'system');
					} elseif ('conflict' === $outcome) {
						$this->conflicts->quarantine(
							$policy['id'],
							'update_update',
							$item->type,
							$item->key,
							$item->siteKey,
							$entry['baseHash'],
							$currentLocalHash,
							$item->hash,
							$localItem?->payload,
							$item->payload,
						);
						$summary['conflicts'][] = ['type' => $item->type, 'key' => $item->key];
					}
				}
				$this->connection->commit();
			} catch (\Throwable $e) {
				if ($this->connection->isTransactionActive()) {
					$this->connection->rollBack();
				}
				throw $e;
			}

			return $summary;
		});

		return $this->privateJson($results);
	}

	#[Route('/policies', name: 'policies', methods: ['GET'])]
	public function policies(): JsonResponse
	{
		if (null === $this->requireGlobalAdmin()) {
			return $this->privateJson(['error' => 'Forbidden.'], Response::HTTP_FORBIDDEN);
		}

		$rows = $this->connection->fetchAllAssociative(
			'SELECT id, name, remote_id, site_uuid, direction, role, accepts_inbound_push, publish_on_sync, trigger_mode, enabled, paused_reason, last_synced_at FROM '.$this->tableNames->resolve('sync_policies').' ORDER BY id ASC',
		);

		return $this->privateJson(['policies' => $rows]);
	}

	#[Route('/conflicts', name: 'conflicts', methods: ['GET'])]
	public function conflicts(Request $request): JsonResponse
	{
		if (null === $this->requireGlobalAdmin()) {
			return $this->privateJson(['error' => 'Forbidden.'], Response::HTTP_FORBIDDEN);
		}

		$policyId = $request->query->get('policyId');
		$filter = is_string($policyId) && ctype_digit($policyId) ? (int) $policyId : null;

		return $this->privateJson(['conflicts' => $this->conflicts->listOpen($filter)]);
	}

	#[Route('/conflicts/{id}/resolve', name: 'conflict_resolve', requirements: ['id' => '\\d+'], methods: ['POST'])]
	public function resolveConflict(int $id, Request $request): JsonResponse
	{
		$user = $this->requireGlobalAdmin();
		if (null === $user) {
			return $this->privateJson(['error' => 'Forbidden.'], Response::HTTP_FORBIDDEN);
		}
		if (!$this->hasJsonMutationHeader($request)) {
			return $this->privateJson(['error' => 'JSON Content-Type header is required.'], Response::HTTP_UNSUPPORTED_MEDIA_TYPE);
		}

		$data = $this->decodeJson($request);
		$winner = is_string($data['winner'] ?? null) ? strtolower(trim($data['winner'])) : '';
		try {
			$this->conflicts->markResolved($id, $winner, (string) ($user->getId() ?? 'admin'));
		} catch (\InvalidArgumentException $e) {
			return $this->privateJson(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
		}

		return $this->privateJson(['resolved' => true, 'id' => $id, 'winner' => $winner]);
	}

	/**
	 * Authenticates a peer service token (`X-Sync-Peer-Token`) bound to
	 * `sync_remotes.instance_id`. Falls back to session/API global admin only
	 * when no peer token header is sent and `claimedPeerId` is explicitly given.
	 */
	private function authenticatePeerOrAdmin(Request $request, string $claimedPeerId): ?string
	{
		$peerToken = trim((string) $request->headers->get('X-Sync-Peer-Token', ''));
		if ('' !== $peerToken) {
			if ('' === $claimedPeerId) {
				return null;
			}
			$remote = $this->connection->fetchAssociative(
				'SELECT label, instance_id, credential_ciphertext, credential_key_id FROM '.$this->tableNames->resolve('sync_remotes').' WHERE instance_id = :peer AND enabled = TRUE LIMIT 1',
				['peer' => $claimedPeerId],
			);
			if (!is_array($remote)) {
				return null;
			}
			try {
				$expected = $this->keyring->unwrap(
					(string) $remote['credential_ciphertext'],
					(string) ($remote['credential_key_id'] ?? ''),
					'sync_remote:'.$remote['label'],
				);
			} catch (\Throwable) {
				return null;
			}

			return hash_equals($expected, $peerToken) ? (string) $remote['instance_id'] : null;
		}

		$admin = $this->requireGlobalAdmin();
		if (null === $admin || '' === $claimedPeerId) {
			return null;
		}

		return $claimedPeerId;
	}

	/**
	 * @return array{id: int, enabled: bool, accepts_inbound_push: bool, publish_on_sync: bool, resource_types: list<string>, site_uuid: ?string, max_changes_per_run: int, max_deletes_per_run: int}|null
	 */
	private function findEnabledPolicyForPeer(string $peerInstanceId, bool $requireInboundPush): ?array
	{
		if ('' === $peerInstanceId) {
			return null;
		}

		$sql = sprintf(
			'SELECT p.id, p.enabled, p.accepts_inbound_push, p.publish_on_sync, p.resource_types, p.site_uuid, p.max_changes_per_run, p.max_deletes_per_run
			 FROM %s p
			 INNER JOIN %s r ON r.id = p.remote_id
			 WHERE r.instance_id = :peer AND r.enabled = TRUE AND p.enabled = TRUE',
			$this->tableNames->resolve('sync_policies'),
			$this->tableNames->resolve('sync_remotes'),
		);
		if ($requireInboundPush) {
			$sql .= ' AND p.accepts_inbound_push = TRUE';
		}
		$sql .= ' LIMIT 1';

		$row = $this->connection->fetchAssociative($sql, ['peer' => $peerInstanceId]);
		if (!is_array($row)) {
			return null;
		}

		$decodedTypes = is_string($row['resource_types'] ?? null) ?
			json_decode($row['resource_types'], true) :
			($row['resource_types'] ?? []);

		return [
			'id' => (int) ($row['id'] ?? 0),
			'enabled' => (bool) $row['enabled'],
			'accepts_inbound_push' => (bool) $row['accepts_inbound_push'],
			'publish_on_sync' => (bool) ($row['publish_on_sync'] ?? false),
			'resource_types' => is_array($decodedTypes) ? array_values(array_filter($decodedTypes, 'is_string')) : [],
			'site_uuid' => is_string($row['site_uuid'] ?? null) ? $row['site_uuid'] : null,
			'max_changes_per_run' => (int) ($row['max_changes_per_run'] ?? 500),
			'max_deletes_per_run' => (int) ($row['max_deletes_per_run'] ?? 25),
		];
	}

	/** @return array<string, int> */
	private function loadSiteIdByUuid(): array
	{
		$rows = $this->connection->fetchAllAssociative(
			'SELECT id, uuid FROM '.$this->tableNames->resolve('object_lookup').' WHERE type = :type',
			['type' => 'site'],
		);
		$map = [];
		foreach ($rows as $row) {
			if (isset($row['uuid']) && is_string($row['uuid'])) {
				$map[strtolower($row['uuid'])] = (int) $row['id'];
			}
		}

		return $map;
	}

	private function hasJsonMutationHeader(Request $request): bool
	{
		$contentType = strtolower((string) $request->headers->get('Content-Type', ''));

		return str_contains($contentType, 'application/json') ||
			'XMLHttpRequest' === $request->headers->get('X-Requested-With');
	}

	private function requireGlobalAdmin(): ?User
	{
		$user = $this->getUser();
		if (!$user instanceof User || !$this->siteAccess->isGlobalAdmin($user)) {
			return null;
		}

		return $user;
	}

	/** @return array<string, mixed> */
	private function decodeJson(Request $request): array
	{
		$content = $request->getContent();
		if ('' === trim($content)) {
			return [];
		}
		try {
			$decoded = json_decode($content, true, 64, JSON_THROW_ON_ERROR);

			return is_array($decoded) ? $decoded : [];
		} catch (\JsonException) {
			return [];
		}
	}

	/** @param array<string, mixed> $payload */
	private function privateJson(array $payload, int $status = Response::HTTP_OK): JsonResponse
	{
		$response = new JsonResponse($payload, $status);
		$response->headers->set('Cache-Control', 'private, no-store');

		return $response;
	}
}
