<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoScim\Controller;

use iikiti\Extension\SsoScim\Dto\ScimClientContext;
use iikiti\Extension\SsoScim\Exception\ScimException;
use iikiti\Extension\SsoScim\Http\ScimErrorResponse;
use iikiti\Extension\SsoScim\Service\ScimGroupApi;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
#[Route('/api/scim/v2/Groups')]
final readonly class ScimGroupsController
{
	private const int MAX_BODY_BYTES = 1048576; // 1 MiB

	public function __construct(
		private ScimGroupApi $groupApi,
	) {
	}

	#[Route('', name: 'api_scim_groups_list', methods: ['GET'])]
	public function list(ScimClientContext $ctx, Request $request): JsonResponse
	{
		if (null !== $request->query->get('sortBy')) {
			throw new ScimException(Response::HTTP_BAD_REQUEST, 'Sorting is not supported.', 'invalidSyntax');
		}

		$filter = $request->query->get('filter');
		$startIndex = max(1, $request->query->getInt('startIndex', 1));
		$count = min(200, max(0, $request->query->getInt('count', 100)));
		$excludeMembers = $this->wantsExcludedMembers($request);

		$data = $this->groupApi->listGroups($ctx, \is_string($filter) ? $filter : null, $startIndex, $count, $excludeMembers, $this->baseUrl($request));

		return ScimErrorResponse::json($data);
	}

	#[Route('', name: 'api_scim_groups_create', methods: ['POST'])]
	public function create(ScimClientContext $ctx, Request $request): JsonResponse
	{
		$payload = $this->decodePayload($request);
		$result = $this->groupApi->createGroup($ctx, $payload, $this->baseUrl($request));

		return ScimErrorResponse::json(
			$result['data'],
			Response::HTTP_CREATED,
			[
				'ETag' => $result['etag'],
				'Location' => (string) ($result['data']['meta']['location'] ?? ''),
			],
		);
	}

	#[Route('/{scimId}', name: 'api_scim_groups_get', methods: ['GET'])]
	public function get(ScimClientContext $ctx, string $scimId, Request $request): Response
	{
		$ifNoneMatch = $request->headers->get('If-None-Match');
		$result = $this->groupApi->getGroup($ctx, $scimId, $this->wantsExcludedMembers($request), $this->baseUrl($request), \is_string($ifNoneMatch) ? $ifNoneMatch : null);

		if (Response::HTTP_NOT_MODIFIED === $result['status']) {
			return new Response('', Response::HTTP_NOT_MODIFIED, ['ETag' => $result['etag'], 'Cache-Control' => 'no-store']);
		}

		return ScimErrorResponse::json($result['data'] ?? [], Response::HTTP_OK, ['ETag' => $result['etag']]);
	}

	#[Route('/{scimId}', name: 'api_scim_groups_put', methods: ['PUT'])]
	public function replace(ScimClientContext $ctx, string $scimId, Request $request): JsonResponse
	{
		$payload = $this->decodePayload($request);
		$ifMatch = $request->headers->get('If-Match');
		$result = $this->groupApi->replaceGroup($ctx, $scimId, $payload, $this->baseUrl($request), \is_string($ifMatch) ? $ifMatch : null);

		return ScimErrorResponse::json($result['data'], Response::HTTP_OK, ['ETag' => $result['etag']]);
	}

	#[Route('/{scimId}', name: 'api_scim_groups_patch', methods: ['PATCH'])]
	public function patch(ScimClientContext $ctx, string $scimId, Request $request): JsonResponse
	{
		$payload = $this->decodePayload($request);
		$ifMatch = $request->headers->get('If-Match');
		$result = $this->groupApi->patchGroup($ctx, $scimId, $payload, $this->baseUrl($request), \is_string($ifMatch) ? $ifMatch : null);

		return ScimErrorResponse::json($result['data'], Response::HTTP_OK, ['ETag' => $result['etag']]);
	}

	#[Route('/{scimId}', name: 'api_scim_groups_delete', methods: ['DELETE'])]
	public function delete(ScimClientContext $ctx, string $scimId, Request $request): Response
	{
		$ifMatch = $request->headers->get('If-Match');
		$this->groupApi->deleteGroup($ctx, $scimId, $this->baseUrl($request), \is_string($ifMatch) ? $ifMatch : null);

		return new Response('', Response::HTTP_NO_CONTENT, ['Cache-Control' => 'no-store']);
	}

	private function wantsExcludedMembers(Request $request): bool
	{
		$excluded = (string) $request->query->get('excludedAttributes', '');
		$parts = array_map(static fn (string $s): string => strtolower(trim($s)), explode(',', $excluded));

		return \in_array('members', $parts, true);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function decodePayload(Request $request): array
	{
		$contentType = strtolower((string) $request->headers->get('Content-Type', ''));
		if (!str_contains($contentType, 'application/scim+json') && !str_contains($contentType, 'application/json')) {
			throw new ScimException(Response::HTTP_UNSUPPORTED_MEDIA_TYPE, 'Content-Type must be application/scim+json or application/json.', 'invalidSyntax');
		}

		$raw = $request->getContent();
		if (strlen($raw) > self::MAX_BODY_BYTES) {
			throw new ScimException(Response::HTTP_REQUEST_ENTITY_TOO_LARGE, 'Request body exceeds 1 MiB limit.', 'tooLarge');
		}

		try {
			$decoded = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			throw new ScimException(Response::HTTP_BAD_REQUEST, 'Invalid JSON payload.', 'invalidSyntax');
		}
		if (!\is_array($decoded)) {
			throw new ScimException(Response::HTTP_BAD_REQUEST, 'Expected JSON object.', 'invalidSyntax');
		}

		return $decoded;
	}

	private function baseUrl(Request $request): string
	{
		return rtrim($request->getSchemeAndHttpHost(), '/').'/api/scim/v2';
	}
}
