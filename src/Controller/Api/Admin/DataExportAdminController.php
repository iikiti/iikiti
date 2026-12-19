<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Admin;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Export\Condition\ConditionTreeParser;
use iikiti\CMS\Export\Condition\InvalidExportConditionException;
use iikiti\CMS\Export\Contract\ExportDatasetDefinition;
use iikiti\CMS\Export\Contract\ExportRequest;
use iikiti\CMS\Export\Registry\ExportDatasetRegistry;
use iikiti\CMS\Export\TabularExporter;
use iikiti\CMS\Export\TabularExportFormat;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\SiteAccessPolicy;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_EDITOR')]
#[Route('/api/admin/exports')]
final class DataExportAdminController extends AbstractController
{
	public function __construct(
		private readonly ExportDatasetRegistry $registry,
		private readonly ConditionTreeParser $conditionParser,
		private readonly TabularExporter $tabularExporter,
		private readonly AuditRecorder $auditRecorder,
		private readonly SiteAccessPolicy $siteAccessPolicy,
		#[Autowire(service: 'limiter.admin_data_export')]
		private readonly RateLimiterFactory $exportLimiter,
		#[Autowire(service: 'limiter.admin_data_export_preview')]
		private readonly RateLimiterFactory $previewLimiter,
	) {
	}

	#[Route('/datasets', name: 'api_admin_exports_datasets', methods: ['GET'])]
	public function listDatasets(): JsonResponse
	{
		$siteId = $this->resolveCurrentSiteId();
		$datasets = $this->registry->listAuthorized($siteId);

		// Hide site-scoped datasets if the user cannot manage the active site.
		$canManageSite = $this->canManageCurrentSite();
		$filtered = [];
		foreach ($datasets as $def) {
			if ($def->siteScoped && !$canManageSite) {
				continue;
			}
			$filtered[] = $def->toPublicArray();
		}

		return $this->json([
			'siteId' => $siteId,
			'datasets' => $filtered,
		]);
	}

	#[Route('/preview', name: 'api_admin_exports_preview', methods: ['POST'])]
	public function preview(Request $request): JsonResponse
	{
		$payload = $this->decodeJsonBody($request);
		if (null === $payload) {
			return $this->json(['error' => 'Invalid JSON body.'], 400);
		}

		$siteId = $this->resolveCurrentSiteId();
		$limiterKey = $this->buildRateLimiterKey($siteId, $request);
		if (!$this->previewLimiter->create($limiterKey)->consume(1)->isAccepted()) {
			return $this->json(['error' => 'Preview rate limit exceeded. Please wait a moment and try again.'], 429);
		}

		try {
			[$definition, $provider, $exportRequest] = $this->buildRequest($payload, allowPreviewLimit: true);
		} catch (NotFoundHttpException $e) {
			return $this->json(['error' => $e->getMessage()], 404);
		} catch (AccessDeniedException $e) {
			return $this->json(['error' => $e->getMessage()], 403);
		} catch (InvalidExportConditionException|\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], 422);
		}

		$preview = $provider->preview($exportRequest, $exportRequest->limit ?? 5);

		return $this->json(array_merge([
			'dataset' => $definition->key,
			'label' => $definition->label,
		], $preview->toArray()));
	}

	#[Route('/download', name: 'api_admin_exports_download', methods: ['POST'])]
	public function download(Request $request): Response
	{
		$payload = $this->decodeJsonBody($request);
		if (null === $payload) {
			return $this->json(['error' => 'Invalid JSON body.'], 400);
		}

		$siteId = $this->resolveCurrentSiteId();
		$limiterKey = $this->buildRateLimiterKey($siteId, $request);
		if (!$this->exportLimiter->create($limiterKey)->consume(1)->isAccepted()) {
			return $this->json(['error' => 'Export rate limit exceeded. Please wait a moment and try again.'], 429);
		}

		try {
			[$definition, $provider, $exportRequest] = $this->buildRequest($payload, allowPreviewLimit: false);
		} catch (NotFoundHttpException $e) {
			return $this->json(['error' => $e->getMessage()], 404);
		} catch (AccessDeniedException $e) {
			return $this->json(['error' => $e->getMessage()], 403);
		} catch (InvalidExportConditionException|\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], 422);
		}

		$result = $provider->export($exportRequest);
		$exportedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM);

		$this->auditRecorder->record(
			action: 'data_exported',
			summary: sprintf(
				'Exported %d row(s) from dataset "%s" as %s (%s mode).',
				$result->rowCount,
				$definition->key,
				strtoupper($exportRequest->format->value),
				$exportRequest->mode,
			),
			objectType: 'export',
			siteId: $definition->siteScoped ? $siteId : 0,
			details: [
				'dataset' => $definition->key,
				'format' => $exportRequest->format->value,
				'mode' => $exportRequest->mode,
				'rowCount' => $result->rowCount,
				'totalMatching' => $result->totalMatching,
				'truncated' => $result->truncated,
				'selectedCount' => count($exportRequest->selectedIds),
				'columnCount' => count($result->columnKeys),
			],
		);

		$filenameBase = str_replace([':', '/'], '-', $definition->key).'-export';

		return $this->tabularExporter->createDownloadResponse(
			format: $exportRequest->format,
			filenameBase: $filenameBase,
			sheetTitle: $definition->label,
			headers: $result->headers,
			rows: $result->rows,
			columnKeys: $result->columnKeys,
			metadata: [
				'dataset' => $definition->key,
				'rowCount' => $result->rowCount,
				'truncated' => $result->truncated,
				'exportedAt' => $exportedAt,
			],
		);
	}

	/**
	 * @param array<string, mixed> $payload
	 *
	 * @return array{0: ExportDatasetDefinition, 1: \iikiti\CMS\Export\Contract\ExportDatasetProviderInterface, 2: ExportRequest}
	 */
	private function buildRequest(array $payload, bool $allowPreviewLimit): array
	{
		$datasetKey = is_string($payload['dataset'] ?? null) ? trim($payload['dataset']) : '';
		if ('' === $datasetKey) {
			throw new \InvalidArgumentException('Dataset key is required.');
		}

		$siteId = $this->resolveCurrentSiteId();
		$resolved = $this->registry->resolveAuthorized($datasetKey, $siteId);
		$definition = $resolved['definition'];
		$provider = $resolved['provider'];

		if ($definition->siteScoped) {
			if ($siteId <= 0) {
				throw new NotFoundHttpException('Valid site context is required for this dataset.');
			}
			if (!$this->canManageCurrentSite()) {
				throw new AccessDeniedException('Site access required for this dataset.');
			}
		} else {
			$user = $this->getUser();
			if (!$user instanceof User || !$this->siteAccessPolicy->isGlobalAdmin($user)) {
				throw new AccessDeniedException('Global administrator access required for global datasets.');
			}
		}

		$rawFormat = is_string($payload['format'] ?? null) ? $payload['format'] : null;
		$format = TabularExportFormat::fromQuery($rawFormat, TabularExportFormat::Csv);

		$rawMode = is_string($payload['mode'] ?? null) ? strtolower(trim($payload['mode'])) : ExportRequest::MODE_ALL;
		if (!in_array($rawMode, [ExportRequest::MODE_ALL, ExportRequest::MODE_SELECTED, ExportRequest::MODE_FILTERED], true)) {
			throw new \InvalidArgumentException(sprintf('Invalid export mode "%s". Allowed modes: all, selected, filtered.', $rawMode));
		}

		$selectedIds = [];
		if (ExportRequest::MODE_SELECTED === $rawMode) {
			if (!$definition->supportsSelection) {
				throw new \InvalidArgumentException(sprintf('Dataset "%s" does not support row selection exports.', $definition->key));
			}
			$rawIds = $payload['selectedIds'] ?? null;
			if (!is_array($rawIds) || [] === $rawIds) {
				throw new \InvalidArgumentException('selectedIds must be a non-empty list of IDs when mode is "selected".');
			}
			if (count($rawIds) > ExportRequest::MAX_SELECTED_IDS) {
				throw new \InvalidArgumentException(sprintf('Too many selectedIds (maximum %d).', ExportRequest::MAX_SELECTED_IDS));
			}
			$seen = [];
			foreach ($rawIds as $id) {
				if (!is_int($id) && !(is_string($id) && 1 === preg_match('/^\d+$/', $id))) {
					throw new \InvalidArgumentException('Each selectedId must be a positive integer.');
				}
				$intId = (int) $id;
				if ($intId <= 0 || isset($seen[$intId])) {
					continue;
				}
				$seen[$intId] = true;
				$selectedIds[] = $intId;
			}
			if ([] === $selectedIds) {
				throw new \InvalidArgumentException('At least one valid positive integer selectedId is required.');
			}
		}

		$conditions = null;
		if (ExportRequest::MODE_FILTERED === $rawMode) {
			$rawConditions = $payload['conditions'] ?? null;
			if (null !== $rawConditions && !is_array($rawConditions)) {
				throw new \InvalidArgumentException('conditions must be an object.');
			}
			$conditions = $this->conditionParser->parse($rawConditions, $definition);
		}

		$columns = [];
		if (isset($payload['columns'])) {
			if (!is_array($payload['columns'])) {
				throw new \InvalidArgumentException('columns must be an array of field keys.');
			}
			foreach ($payload['columns'] as $col) {
				if (is_string($col) && '' !== trim($col)) {
					$columns[] = trim($col);
				}
			}
		}
		// Validate that requested columns resolve to at least one allowed field.
		$definition->resolveSelectedFields($columns);

		$limit = null;
		if ($allowPreviewLimit && isset($payload['limit']) && is_int($payload['limit'])) {
			$limit = max(1, min(20, $payload['limit']));
		}

		return [
			$definition,
			$provider,
			new ExportRequest(
				datasetKey: $definition->key,
				siteId: $siteId,
				format: $format,
				mode: $rawMode,
				selectedIds: $selectedIds,
				conditions: $conditions,
				columns: $columns,
				limit: $limit,
			),
		];
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function decodeJsonBody(Request $request): ?array
	{
		$content = trim($request->getContent());
		if ('' === $content) {
			return [];
		}

		$decoded = json_decode($content, true);

		return is_array($decoded) ? $decoded : null;
	}

	private function resolveCurrentSiteId(): int
	{
		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			return 0;
		}

		return (int) SiteRegistry::getCurrent()->getId();
	}

	private function buildRateLimiterKey(int $siteId, Request $request): string
	{
		$user = $this->getUser();
		if ($user instanceof User && null !== $user->getId()) {
			return sprintf('u:%d:s:%d', (int) $user->getId(), $siteId);
		}

		return sprintf('ip:%s:s:%d', $request->getClientIp() ?? 'unknown', $siteId);
	}

	private function canManageCurrentSite(): bool
	{
		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			$user = $this->getUser();

			return $user instanceof User && $this->siteAccessPolicy->isGlobalAdmin($user);
		}
		$user = $this->getUser();
		if (!$user instanceof User) {
			return false;
		}

		// Allow editors and site managers who belong to the current site; per-dataset
		// requiredPermission is enforced by ExportDatasetRegistry::isAuthorized().
		return $this->siteAccessPolicy->canManageSite(
			$user,
			SiteRegistry::getCurrent(),
			['ROLE_EDITOR', 'ROLE_SITE_MANAGER', 'ROLE_ADMIN', 'ROLE_SYSTEM'],
		);
	}
}
