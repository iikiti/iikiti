<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoScim\Service;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\Extension\SsoScim\Controller\ScimDiscoveryController;
use iikiti\Extension\SsoScim\Dto\ScimClientContext;
use iikiti\Extension\SsoScim\Exception\ScimException;
use iikiti\Extension\SsoScim\Http\ScimErrorResponse;
use iikiti\Extension\SsoScim\Security\ScimRateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * RFC 7644 §3.7 `/api/scim/v2/Bulk` processor.
 *
 * Pre-validates schema, payload/operation limits, allowlisted paths/methods,
 * and charges the per-client rate limiter per operation. Resolves `bulkId:<id>`
 * references in topological order (cycles / failed dependencies -> 409 on
 * affected operations only) and dispatches each operation in-process to
 * ScimUserApi / ScimGroupApi in its own transaction.
 */
class ScimBulkApi
{
	public const string BULK_REQUEST_SCHEMA = 'urn:ietf:params:scim:api:messages:2.0:BulkRequest';
	public const string BULK_RESPONSE_SCHEMA = 'urn:ietf:params:scim:api:messages:2.0:BulkResponse';

	public function __construct(
		private readonly ScimUserApi $userApi,
		private readonly ScimGroupApi $groupApi,
		private readonly ScimRateLimiter $rateLimiter,
		private readonly ?AuditRecorder $auditRecorder = null,
		private readonly ?ProfilerTimer $timer = null,
	) {
	}

	/**
	 * @param array<string, mixed> $payload
	 *
	 * @return array<string, mixed>
	 */
	public function process(ScimClientContext $ctx, array $payload, string $baseUrl): array
	{
		$run = fn (): array => $this->doProcess($ctx, $payload, $baseUrl);

		return null !== $this->timer ?
			$this->timer->measure('iikiti.scim.bulk', $run, 'scim') :
			$run();
	}

	/**
	 * @param array<string, mixed> $payload
	 *
	 * @return array<string, mixed>
	 */
	private function doProcess(ScimClientContext $ctx, array $payload, string $baseUrl): array
	{
		$schemas = $payload['schemas'] ?? [];
		if (!\is_array($schemas) || !\in_array(self::BULK_REQUEST_SCHEMA, $schemas, true)) {
			throw new ScimException(Response::HTTP_BAD_REQUEST, 'BulkRequest schema is required.', 'invalidSyntax');
		}

		$rawOps = $payload['Operations'] ?? null;
		if (!\is_array($rawOps) || !array_is_list($rawOps)) {
			throw new ScimException(Response::HTTP_BAD_REQUEST, 'BulkRequest requires an "Operations" JSON array.', 'invalidSyntax');
		}
		if (\count($rawOps) > ScimDiscoveryController::MAX_BULK_OPERATIONS) {
			throw new ScimException(Response::HTTP_REQUEST_ENTITY_TOO_LARGE, sprintf('BulkRequest exceeds maximum of %d operations.', ScimDiscoveryController::MAX_BULK_OPERATIONS), 'tooLarge');
		}

		// Charge rate limiter per operation (auth listener already charged 1).
		$extraCost = max(0, \count($rawOps) - 1);
		if ($extraCost > 0) {
			$budget = $this->rateLimiter->consumeClientBudget($ctx->clientId, $extraCost);
			if (!$budget['allowed']) {
				throw new ScimException(Response::HTTP_TOO_MANY_REQUESTS, 'SCIM client rate limit exceeded for Bulk request.', headers: ['Retry-After' => (string) $budget['retryAfter']]);
			}
		}

		$failOnErrors = isset($payload['failOnErrors']) && is_numeric($payload['failOnErrors']) ?
			max(0, (int) $payload['failOnErrors']) :
			0;

		/** @var list<array<string, mixed>> $ops */
		$ops = [];
		$bulkIdToIndex = [];
		foreach ($rawOps as $idx => $op) {
			if (!\is_array($op)) {
				throw new ScimException(Response::HTTP_BAD_REQUEST, sprintf('Operation #%d must be an object.', $idx), 'invalidSyntax');
			}
			$method = strtoupper(trim((string) ($op['method'] ?? '')));
			$path = trim((string) ($op['path'] ?? ''));
			if (!\in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
				throw new ScimException(Response::HTTP_BAD_REQUEST, sprintf('Unsupported Bulk method "%s".', $method), 'invalidSyntax');
			}
			$this->assertAllowedPath($path);

			$bulkId = isset($op['bulkId']) && \is_string($op['bulkId']) && '' !== trim($op['bulkId']) ? trim($op['bulkId']) : null;
			if ('POST' === $method) {
				if (null === $bulkId) {
					throw new ScimException(Response::HTTP_BAD_REQUEST, sprintf('POST operation #%d requires a bulkId.', $idx), 'invalidSyntax');
				}
				if (isset($bulkIdToIndex[$bulkId])) {
					throw new ScimException(Response::HTTP_BAD_REQUEST, sprintf('Duplicate bulkId "%s".', $bulkId), 'invalidValue');
				}
				$bulkIdToIndex[$bulkId] = $idx;
			}

			$ops[] = [
				'index' => $idx,
				'method' => $method,
				'path' => $path,
				'bulkId' => $bulkId,
				'version' => isset($op['version']) && \is_string($op['version']) ? $op['version'] : null,
				'data' => \is_array($op['data'] ?? null) ? $op['data'] : [],
			];
		}

		// Build dependency graph from bulkId:<id> references and topologically sort.
		$deps = [];
		foreach ($ops as $idx => $op) {
			$refs = $this->findBulkIdReferences($op['path'], $op['data']);
			$deps[$idx] = $refs;
		}

		[$order, $cycleIndices] = $this->topologicalSort(\count($ops), $deps, $bulkIdToIndex);

		$resolvedBulkIds = [];
		$failedBulkIds = [];
		$results = [];
		$errorCount = 0;
		$successCount = 0;

		foreach ($order as $idx) {
			if ($failOnErrors > 0 && $errorCount >= $failOnErrors) {
				break;
			}

			$op = $ops[$idx];
			if (\in_array($idx, $cycleIndices, true)) {
				$results[] = $this->errorResult($op, Response::HTTP_CONFLICT, 'Circular bulkId dependency detected.', 'invalidValue');
				if (null !== $op['bulkId']) {
					$failedBulkIds[$op['bulkId']] = true;
				}
				++$errorCount;
				continue;
			}

			// Check for unknown or failed bulkId dependencies.
			$depError = null;
			foreach ($deps[$idx] as $refId) {
				if (!isset($bulkIdToIndex[$refId])) {
					$depError = sprintf('Unknown bulkId reference "%s".', $refId);
					break;
				}
				if (isset($failedBulkIds[$refId]) || !isset($resolvedBulkIds[$refId])) {
					$depError = sprintf('Referenced bulkId "%s" did not succeed.', $refId);
					break;
				}
			}

			if (null !== $depError) {
				$results[] = $this->errorResult($op, Response::HTTP_CONFLICT, $depError, 'invalidValue');
				if (null !== $op['bulkId']) {
					$failedBulkIds[$op['bulkId']] = true;
				}
				++$errorCount;
				continue;
			}

			$resolvedPath = $this->substituteBulkIdsInString((string) $op['path'], $resolvedBulkIds);
			$resolvedData = $this->substituteBulkIdsInArray($op['data'], $resolvedBulkIds);

			try {
				$opResult = $this->dispatchOperation($ctx, (string) $op['method'], $resolvedPath, $resolvedData, $op['version'], $baseUrl);
				if (null !== $op['bulkId'] && isset($opResult['id'])) {
					$resolvedBulkIds[$op['bulkId']] = (string) $opResult['id'];
				}
				$entry = [
					'method' => $op['method'],
					'status' => (string) $opResult['status'],
				];
				if (null !== $op['bulkId']) {
					$entry['bulkId'] = $op['bulkId'];
				}
				if (isset($opResult['location'])) {
					$entry['location'] = $opResult['location'];
				}
				if (isset($opResult['version'])) {
					$entry['version'] = $opResult['version'];
				}
				$results[] = $entry;
				++$successCount;
			} catch (ScimException $e) {
				$results[] = $this->errorResult($op, $e->getStatusCode(), $e->getMessage(), $e->getScimType());
				if (null !== $op['bulkId']) {
					$failedBulkIds[$op['bulkId']] = true;
				}
				++$errorCount;
			}
		}

		$this->auditRecorder?->record(
			summary: sprintf('Processed SCIM /Bulk request (%d succeeded, %d failed, client #%d)', $successCount, $errorCount, $ctx->clientId),
			action: 'scim_bulk_processed',
			objectType: 'ScimClient',
			objectId: $ctx->clientId,
			details: [
				'client_id' => $ctx->clientId,
				'total_operations' => \count($ops),
				'succeeded' => $successCount,
				'failed' => $errorCount,
			],
			actorType: 'system',
			siteId: $ctx->siteId > 0 ? $ctx->siteId : null,
		);

		return [
			'schemas' => [self::BULK_RESPONSE_SCHEMA],
			'Operations' => $results,
		];
	}

	/**
	 * @param array<string, mixed> $data
	 *
	 * @return array{status: int, id?: string, location?: string, version?: string}
	 */
	private function dispatchOperation(
		ScimClientContext $ctx,
		string $method,
		string $path,
		array $data,
		?string $version,
		string $baseUrl,
	): array {
		if ('/Users' === $path && 'POST' === $method) {
			$res = $this->userApi->createUser($ctx, $data, $baseUrl);

			return [
				'status' => Response::HTTP_CREATED,
				'id' => (string) ($res['data']['id'] ?? ''),
				'location' => (string) ($res['data']['meta']['location'] ?? ''),
				'version' => $res['etag'],
			];
		}

		if (1 === preg_match('#^/Users/([^/]+)$#', $path, $m)) {
			$scimId = $m[1];
			if ('PUT' === $method) {
				$res = $this->userApi->replaceUser($ctx, $scimId, $data, $baseUrl, $version);

				return ['status' => Response::HTTP_OK, 'location' => (string) ($res['data']['meta']['location'] ?? ''), 'version' => $res['etag']];
			}
			if ('PATCH' === $method) {
				$res = $this->userApi->patchUser($ctx, $scimId, $data, $baseUrl, $version);

				return ['status' => Response::HTTP_OK, 'location' => (string) ($res['data']['meta']['location'] ?? ''), 'version' => $res['etag']];
			}
			if ('DELETE' === $method) {
				$this->userApi->deleteUser($ctx, $scimId, $baseUrl, $version);

				return ['status' => Response::HTTP_NO_CONTENT];
			}
		}

		if ('/Groups' === $path && 'POST' === $method) {
			$res = $this->groupApi->createGroup($ctx, $data, $baseUrl);

			return [
				'status' => Response::HTTP_CREATED,
				'id' => (string) ($res['data']['id'] ?? ''),
				'location' => (string) ($res['data']['meta']['location'] ?? ''),
				'version' => $res['etag'],
			];
		}

		if (1 === preg_match('#^/Groups/([^/]+)$#', $path, $m)) {
			$scimId = $m[1];
			if ('PUT' === $method) {
				$res = $this->groupApi->replaceGroup($ctx, $scimId, $data, $baseUrl, $version);

				return ['status' => Response::HTTP_OK, 'location' => (string) ($res['data']['meta']['location'] ?? ''), 'version' => $res['etag']];
			}
			if ('PATCH' === $method) {
				$res = $this->groupApi->patchGroup($ctx, $scimId, $data, $baseUrl, $version);

				return ['status' => Response::HTTP_OK, 'location' => (string) ($res['data']['meta']['location'] ?? ''), 'version' => $res['etag']];
			}
			if ('DELETE' === $method) {
				$this->groupApi->deleteGroup($ctx, $scimId, $baseUrl, $version);

				return ['status' => Response::HTTP_NO_CONTENT];
			}
		}

		throw new ScimException(Response::HTTP_BAD_REQUEST, sprintf('Unsupported Bulk operation %s %s.', $method, $path), 'invalidPath');
	}

	private function assertAllowedPath(string $path): void
	{
		if (1 !== preg_match('#^/(Users|Groups)(/[^/]+)?$#', $path)) {
			throw new ScimException(Response::HTTP_BAD_REQUEST, sprintf('Bulk path "%s" is not allowed.', $path), 'invalidPath');
		}
	}

	/**
	 * @param array<string, mixed> $data
	 *
	 * @return list<string>
	 */
	private function findBulkIdReferences(string $path, array $data): array
	{
		$found = [];
		$scan = function (mixed $v) use (&$scan, &$found): void {
			if (\is_string($v)) {
				if (preg_match_all('/bulkId:([A-Za-z0-9._-]+)/', $v, $m)) {
					foreach ($m[1] as $id) {
						$found[] = $id;
					}
				}
			} elseif (\is_array($v)) {
				foreach ($v as $item) {
					$scan($item);
				}
			}
		};
		$scan($path);
		$scan($data);

		return array_values(array_unique($found));
	}

	/**
	 * @param array<int, list<string>> $deps
	 * @param array<string, int>       $bulkIdToIndex
	 *
	 * @return array{0: list<int>, 1: list<int>} [executionOrder, cycleIndices]
	 */
	private function topologicalSort(int $count, array $deps, array $bulkIdToIndex): array
	{
		$inDegree = array_fill(0, $count, 0);
		$adj = array_fill(0, $count, []);

		for ($i = 0; $i < $count; ++$i) {
			foreach ($deps[$i] as $refId) {
				if (isset($bulkIdToIndex[$refId])) {
					$depIdx = $bulkIdToIndex[$refId];
					$adj[$depIdx][] = $i;
					++$inDegree[$i];
				}
			}
		}

		$queue = [];
		for ($i = 0; $i < $count; ++$i) {
			if (0 === $inDegree[$i]) {
				$queue[] = $i;
			}
		}

		$order = [];
		while ([] !== $queue) {
			sort($queue);
			$curr = array_shift($queue);
			$order[] = $curr;
			foreach ($adj[$curr] as $next) {
				--$inDegree[$next];
				if (0 === $inDegree[$next]) {
					$queue[] = $next;
				}
			}
		}

		$cycles = [];
		if (\count($order) < $count) {
			for ($i = 0; $i < $count; ++$i) {
				if (!\in_array($i, $order, true)) {
					$cycles[] = $i;
					$order[] = $i;
				}
			}
		}

		return [$order, $cycles];
	}

	/**
	 * @param array<string, string> $map
	 */
	private function substituteBulkIdsInString(string $value, array $map): string
	{
		return (string) preg_replace_callback('/bulkId:([A-Za-z0-9._-]+)/', static fn (array $m): string => $map[$m[1]] ?? $m[0], $value);
	}

	/**
	 * @param array<string, mixed>  $data
	 * @param array<string, string> $map
	 *
	 * @return array<string, mixed>
	 */
	private function substituteBulkIdsInArray(array $data, array $map): array
	{
		foreach ($data as $k => $v) {
			if (\is_string($v)) {
				$data[$k] = $this->substituteBulkIdsInString($v, $map);
			} elseif (\is_array($v)) {
				$data[$k] = $this->substituteBulkIdsInArray($v, $map);
			}
		}

		return $data;
	}

	/**
	 * @param array<string, mixed> $op
	 *
	 * @return array<string, mixed>
	 */
	private function errorResult(array $op, int $status, string $detail, ?string $scimType): array
	{
		$error = [
			'schemas' => [ScimErrorResponse::ERROR_SCHEMA],
			'status' => (string) $status,
			'detail' => $detail,
		];
		if (null !== $scimType) {
			$error['scimType'] = $scimType;
		}

		$entry = [
			'method' => $op['method'],
			'status' => (string) $status,
			'response' => $error,
		];
		if (null !== $op['bulkId']) {
			$entry['bulkId'] = $op['bulkId'];
		}

		return $entry;
	}
}
