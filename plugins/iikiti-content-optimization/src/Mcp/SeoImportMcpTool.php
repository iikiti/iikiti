<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\Mcp;

use iikiti\CMS\Mcp\McpApiToolInterface;
use iikiti\Extension\ContentOptimization\Service\SeoImportExportService;

final readonly class SeoImportMcpTool implements McpApiToolInterface
{
	public function __construct(
		private SeoImportExportService $importExport,
	) {
	}

	public function getName(): string
	{
		return 'iikiti.content_optimization.import_seo_data';
	}

	public function getTitle(): string
	{
		return 'Import SEO Data';
	}

	public function getDescription(): string
	{
		return 'Validates and parses CSV SEO data rows through PageSeoSettingsNormalizer (supports dryRun validation).';
	}

	public function getRequiredPermission(): string
	{
		return 'ROLE_EDITOR';
	}

	public function getInputSchema(): array
	{
		return [
			'type' => 'object',
			'required' => ['csv'],
			'properties' => [
				'csv' => ['type' => 'string', 'description' => 'UTF-8 CSV payload containing object SEO data rows.'],
				'dryRun' => ['type' => 'boolean', 'description' => 'When true, validates rows without persisting changes.'],
			],
		];
	}

	public function getOutputSchema(): ?array
	{
		return null;
	}

	public function getAnnotations(): array
	{
		return ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true];
	}

	public function execute(array $arguments): mixed
	{
		$csv = is_string($arguments['csv'] ?? null) ? $arguments['csv'] : '';
		$result = $this->importExport->parseCsv($csv);

		return [
			'dryRun' => true === ($arguments['dryRun'] ?? true),
			'validCount' => count($result['rows']),
			'errors' => $result['errors'],
			'rows' => $result['rows'],
		];
	}
}
