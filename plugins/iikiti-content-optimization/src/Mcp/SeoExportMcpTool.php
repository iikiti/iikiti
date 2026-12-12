<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\Mcp;

use iikiti\CMS\Mcp\McpApiToolInterface;
use iikiti\Extension\ContentOptimization\Service\SeoImportExportService;

final readonly class SeoExportMcpTool implements McpApiToolInterface
{
	public function __construct(
		private SeoImportExportService $importExport,
	) {
	}

	public function getName(): string
	{
		return 'iikiti.content_optimization.export_seo_data';
	}

	public function getTitle(): string
	{
		return 'Export SEO Data';
	}

	public function getDescription(): string
	{
		return 'Exports normalized object SEO data as formula-safe CSV or JSON.';
	}

	public function getRequiredPermission(): string
	{
		return 'ROLE_EDITOR';
	}

	public function getInputSchema(): array
	{
		return [
			'type' => 'object',
			'properties' => [
				'format' => ['type' => 'string', 'description' => 'Export format: csv or json.', 'enum' => ['csv', 'json']],
				'rows' => ['type' => 'array', 'description' => 'SEO data rows to serialize.', 'items' => ['type' => 'object']],
			],
		];
	}

	public function getOutputSchema(): ?array
	{
		return null;
	}

	public function getAnnotations(): array
	{
		return ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true];
	}

	public function execute(array $arguments): mixed
	{
		$rows = is_array($arguments['rows'] ?? null) ? array_values($arguments['rows']) : [];
		$format = is_string($arguments['format'] ?? null) ? strtolower($arguments['format']) : 'json';

		if ('csv' === $format) {
			return ['format' => 'csv', 'csv' => $this->importExport->exportCsv($rows)];
		}

		return ['format' => 'json', 'rows' => $rows];
	}
}
