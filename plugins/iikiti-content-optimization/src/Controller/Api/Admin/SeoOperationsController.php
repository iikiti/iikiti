<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\Controller\Api\Admin;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\ContentOptimization\Service\ContentOptimizationSettings;
use iikiti\Extension\ContentOptimization\Service\InternalLinkBuilderService;
use iikiti\Extension\ContentOptimization\Service\OrphanPageDetector;
use iikiti\Extension\ContentOptimization\Service\PageSeoSettingsNormalizer;
use iikiti\Extension\ContentOptimization\Service\SeoAnalyzerService;
use iikiti\Extension\ContentOptimization\Service\SeoImportExportService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[RequiresPlugin(ContentOptimizationSettings::PLUGIN_SLUG)]
#[IsGranted('ROLE_EDITOR')]
#[Route('/api/admin/content-optimization')]
final readonly class SeoOperationsController
{
	private const MAX_BODY_BYTES = 2 * 1024 * 1024;
	private const MAX_ITEMS = 500;

	public function __construct(
		private SeoAnalyzerService $analyzer,
		private OrphanPageDetector $orphanDetector,
		private InternalLinkBuilderService $linkBuilder,
		private SeoImportExportService $importExport,
		private PageSeoSettingsNormalizer $normalizer,
		private AuditRecorder $audit,
	) {
	}

	#[Route('/analyze', name: 'api_admin_seo_analyze', methods: ['POST'])]
	public function analyze(Request $request): JsonResponse
	{
		$data = $this->decodeJson($request);

		return new JsonResponse($this->analyzer->analyze($data));
	}

	#[Route('/orphans', name: 'api_admin_seo_orphans', methods: ['POST'])]
	public function orphans(Request $request): JsonResponse
	{
		$data = $this->decodeJson($request);
		$objects = is_array($data['objects'] ?? null) ? array_values($data['objects']) : [];
		$hosts = is_array($data['siteHosts'] ?? null) ? array_values(array_filter($data['siteHosts'], 'is_string')) : [];

		return new JsonResponse($this->orphanDetector->detect($objects, $hosts));
	}

	#[Route('/internal-links/suggestions', name: 'api_admin_seo_internal_link_suggestions', methods: ['POST'])]
	public function internalLinkSuggestions(Request $request): JsonResponse
	{
		$data = $this->decodeJson($request);
		$direction = is_string($data['direction'] ?? null) ? $data['direction'] : 'outgoing';
		$limit = max(1, min(50, (int) ($data['limit'] ?? 10)));

		if ('incoming' === $direction) {
			$target = is_array($data['target'] ?? null) ? $data['target'] : [];
			$siteObjects = is_array($data['siteObjects'] ?? null) ? array_values($data['siteObjects']) : [];
			if (!isset($target['objectType'], $target['objectId'], $target['title'], $target['path'])) {
				return new JsonResponse(['error' => 'Target object metadata is required.'], Response::HTTP_UNPROCESSABLE_ENTITY);
			}

			return new JsonResponse([
				'suggestions' => $this->linkBuilder->suggestIncomingLinksForOrphan($target, $siteObjects, $limit),
			]);
		}

		$source = is_array($data['source'] ?? null) ? $data['source'] : [];
		$candidates = is_array($data['candidates'] ?? null) ? array_values($data['candidates']) : [];
		if (!isset($source['objectType'], $source['objectId'], $source['text'])) {
			return new JsonResponse(['error' => 'Source object metadata is required.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		return new JsonResponse([
			'suggestions' => $this->linkBuilder->suggestOutgoingLinks($source, $candidates, $limit),
		]);
	}

	#[Route('/bulk-seo', name: 'api_admin_seo_bulk_update', methods: ['POST'])]
	public function bulkUpdate(Request $request): JsonResponse
	{
		$data = $this->decodeJson($request);
		$dryRun = true === ($data['dryRun'] ?? false);
		$items = is_array($data['items'] ?? null) ? $data['items'] : [];
		$settingsPatch = is_array($data['settings'] ?? null) ? $data['settings'] : [];

		try {
			$normalized = $this->normalizer->normalize($settingsPatch);
		} catch (\InvalidArgumentException $e) {
			return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$siteId = SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0;
		if (!$dryRun) {
			$this->audit->record(
				action: 'seo_bulk_update',
				summary: sprintf('Bulk SEO update validated/applied for %d item(s).', count($items)),
				objectType: 'site',
				objectId: $siteId,
				siteId: $siteId,
			);
		}

		return new JsonResponse([
			'dryRun' => $dryRun,
			'itemCount' => count($items),
			'normalizedSettings' => $normalized,
		]);
	}

	#[Route('/seo-data/export', name: 'api_admin_seo_export', methods: ['GET', 'POST'])]
	public function export(Request $request): Response
	{
		$siteId = SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0;
		if ($siteId < 1) {
			return new JsonResponse(['error' => 'No active site context.'], Response::HTTP_BAD_REQUEST);
		}
		$data = 'POST' === $request->getMethod() ? $this->decodeJson($request) : [];
		$format = is_string($data['format'] ?? null)
			? strtolower($data['format'])
			: strtolower($request->query->getString('format', 'csv'));
		$rows = is_array($data['rows'] ?? null) ? array_slice(array_values($data['rows']), 0, self::MAX_ITEMS) : [];

		$this->audit->record(
			action: 'seo_data_export',
			summary: sprintf('Exported %d SEO row(s) as %s.', count($rows), $format),
			objectType: 'site',
			objectId: $siteId,
			siteId: $siteId,
		);

		if ('json' === $format) {
			return new JsonResponse(['rows' => $rows]);
		}

		$csv = $this->importExport->exportCsv($rows);

		return new Response($csv, Response::HTTP_OK, [
			'Content-Type' => 'text/csv; charset=UTF-8',
			'Content-Disposition' => 'attachment; filename="seo-export.csv"',
		]);
	}

	#[Route('/seo-data/import', name: 'api_admin_seo_import', methods: ['POST'])]
	public function import(Request $request): JsonResponse
	{
		$data = $this->decodeJson($request);
		$dryRun = true === ($data['dryRun'] ?? true);
		$csv = is_string($data['csv'] ?? null) ? $data['csv'] : '';
		if ('' === trim($csv)) {
			return new JsonResponse(['error' => 'CSV content is required.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$result = $this->importExport->parseCsv($csv);
		$siteId = SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0;
		if (!$dryRun && [] === $result['errors']) {
			$this->audit->record(
				action: 'seo_data_import',
				summary: sprintf('Imported SEO data for %d row(s).', count($result['rows'])),
				objectType: 'site',
				objectId: $siteId,
				siteId: $siteId,
			);
		}

		return new JsonResponse([
			'dryRun' => $dryRun,
			'validCount' => count($result['rows']),
			'errors' => $result['errors'],
			'rows' => $result['rows'],
		]);
	}

	/** @return array<string, mixed> */
	private function decodeJson(Request $request): array
	{
		$raw = $request->getContent();
		if (strlen($raw) > self::MAX_BODY_BYTES) {
			return [];
		}
		$decoded = json_decode($raw, true);

		return is_array($decoded) ? $decoded : [];
	}
}
