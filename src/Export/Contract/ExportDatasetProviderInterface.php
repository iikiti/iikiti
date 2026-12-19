<?php

declare(strict_types=1);

namespace iikiti\CMS\Export\Contract;

interface ExportDatasetProviderInterface
{
	/**
	 * @return list<ExportDatasetDefinition>
	 */
	public function getDatasets(int $siteId): array;

	public function supports(string $datasetKey, int $siteId): bool;

	public function preview(ExportRequest $request, int $sampleLimit = 5): ExportPreviewResult;

	public function export(ExportRequest $request): ExportResult;
}
