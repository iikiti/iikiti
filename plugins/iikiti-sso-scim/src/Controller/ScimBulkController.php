<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoScim\Controller;

use iikiti\Extension\SsoScim\Dto\ScimClientContext;
use iikiti\Extension\SsoScim\Exception\ScimException;
use iikiti\Extension\SsoScim\Http\ScimErrorResponse;
use iikiti\Extension\SsoScim\Service\ScimBulkApi;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
#[Route('/api/scim/v2/Bulk')]
final readonly class ScimBulkController
{
	public function __construct(
		private ScimBulkApi $bulkApi,
	) {
	}

	#[Route('', name: 'api_scim_bulk', methods: ['POST'])]
	public function bulk(ScimClientContext $ctx, Request $request): JsonResponse
	{
		$contentType = strtolower((string) $request->headers->get('Content-Type', ''));
		if (!str_contains($contentType, 'application/scim+json') && !str_contains($contentType, 'application/json')) {
			throw new ScimException(Response::HTTP_UNSUPPORTED_MEDIA_TYPE, 'Content-Type must be application/scim+json or application/json.', 'invalidSyntax');
		}

		$raw = $request->getContent();
		if (strlen($raw) > ScimDiscoveryController::MAX_BULK_PAYLOAD_BYTES) {
			throw new ScimException(Response::HTTP_REQUEST_ENTITY_TOO_LARGE, 'BulkRequest exceeds 2 MiB payload limit.', 'tooLarge');
		}

		try {
			$decoded = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			throw new ScimException(Response::HTTP_BAD_REQUEST, 'Invalid JSON payload.', 'invalidSyntax');
		}
		if (!\is_array($decoded)) {
			throw new ScimException(Response::HTTP_BAD_REQUEST, 'Expected JSON object.', 'invalidSyntax');
		}

		$baseUrl = rtrim($request->getSchemeAndHttpHost(), '/').'/api/scim/v2';
		$response = $this->bulkApi->process($ctx, $decoded, $baseUrl);

		return ScimErrorResponse::json($response, Response::HTTP_OK);
	}
}
