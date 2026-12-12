<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\Controller\Api\Admin;

use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\Extension\ContentOptimization\Service\ContentOptimizationSettings;
use iikiti\Extension\ContentOptimization\StructuredData\Vocabulary\SchemaOutputFormatter;
use iikiti\Extension\ContentOptimization\StructuredData\Vocabulary\SchemaPropertyValidator;
use iikiti\Extension\ContentOptimization\StructuredData\Vocabulary\SchemaVocabularyRegistry;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[RequiresPlugin(ContentOptimizationSettings::PLUGIN_SLUG)]
#[IsGranted('ROLE_EDITOR')]
#[Route('/api/admin/content-optimization/schema-vocabulary')]
final readonly class SchemaVocabularyController
{
	public function __construct(
		private SchemaVocabularyRegistry $vocabulary,
		private SchemaPropertyValidator $validator,
		private SchemaOutputFormatter $formatter,
	) {
	}

	#[Route('/search', name: 'api_admin_seo_schema_vocab_search', methods: ['GET'])]
	public function search(Request $request): JsonResponse
	{
		$q = $request->query->getString('q', '');
		$limit = max(1, min(100, (int) $request->query->get('limit', '40')));

		return new JsonResponse([
			'meta' => $this->vocabulary->metadata(),
			'types' => $this->vocabulary->searchTypes($q, $limit),
		]);
	}

	#[Route('/type/{type}', name: 'api_admin_seo_schema_vocab_type', methods: ['GET'])]
	public function typeDetails(string $type): JsonResponse
	{
		if (!$this->vocabulary->hasType($type)) {
			return new JsonResponse(['error' => sprintf('Unknown schema type "%s".', $type)], Response::HTTP_NOT_FOUND);
		}

		return new JsonResponse([
			'type' => $type,
			'baseType' => $this->vocabulary->resolveBaseType($type),
			'ancestors' => $this->vocabulary->getAncestors($type),
			'properties' => array_values($this->vocabulary->getPropertiesForType($type)),
		]);
	}

	#[Route('/validate', name: 'api_admin_seo_schema_vocab_validate', methods: ['POST'])]
	public function validate(Request $request): JsonResponse
	{
		$decoded = json_decode($request->getContent(), true);
		$data = is_array($decoded) ? $decoded : [];
		$type = is_string($data['type'] ?? null) ? trim($data['type']) : '';
		$properties = is_array($data['properties'] ?? null) ? $data['properties'] : [];

		$result = $this->validator->validate($type, $properties);

		return new JsonResponse([
			'valid' => [] === $result['errors'],
			'errors' => $result['errors'],
			'warnings' => $result['warnings'],
			'jsonLdPreview' => [] === $result['errors'] ? $this->formatter->toJsonLdNode($type, $result['normalized']) : null,
		]);
	}
}
