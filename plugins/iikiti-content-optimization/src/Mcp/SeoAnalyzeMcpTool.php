<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\Mcp;

use iikiti\CMS\Mcp\McpApiToolInterface;
use iikiti\Extension\ContentOptimization\Service\SeoAnalyzerService;

final readonly class SeoAnalyzeMcpTool implements McpApiToolInterface
{
	public function __construct(
		private SeoAnalyzerService $analyzer,
	) {
	}

	public function getName(): string
	{
		return 'iikiti.content_optimization.analyze_object_seo';
	}

	public function getTitle(): string
	{
		return 'Analyze Object SEO';
	}

	public function getDescription(): string
	{
		return 'Runs the iikiti SEO analyzer on an object payload (metadata, schema, primary/secondary keywords, and HTML structure) and returns score, warnings, and remediation hints.';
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
				'seoTitle' => ['type' => 'string', 'description' => 'SEO title to evaluate.'],
				'description' => ['type' => 'string', 'description' => 'Meta description to evaluate.'],
				'path' => ['type' => 'string', 'description' => 'Public URL path or slug of the object.'],
				'focusKeyword' => ['type' => 'string', 'description' => 'Primary focus keyword.'],
				'secondaryKeywords' => ['type' => 'array', 'description' => 'Up to 10 secondary focus keywords.', 'items' => ['type' => 'string']],
				'htmlContent' => ['type' => 'string', 'description' => 'Rendered HTML body content of the object.'],
				'schemaType' => ['type' => 'string', 'description' => 'Assigned Schema.org or Google structured data type.'],
				'schemaProperties' => ['type' => 'object', 'description' => 'Structured data property key-value map.'],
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
		return $this->analyzer->analyze($arguments);
	}
}
