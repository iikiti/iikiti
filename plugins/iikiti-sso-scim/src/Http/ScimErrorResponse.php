<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoScim\Http;

use iikiti\Extension\SsoScim\Exception\ScimException;
use Symfony\Component\HttpFoundation\JsonResponse;

final class ScimErrorResponse
{
	public const string CONTENT_TYPE = 'application/scim+json';
	public const string ERROR_SCHEMA = 'urn:ietf:params:scim:api:messages:2.0:Error';

	/**
	 * @param array<string, string> $headers
	 */
	public static function create(int $status, string $detail, ?string $scimType = null, array $headers = []): JsonResponse
	{
		$payload = [
			'schemas' => [self::ERROR_SCHEMA],
			'status' => (string) $status,
			'detail' => $detail,
		];
		if (null !== $scimType && '' !== $scimType) {
			$payload['scimType'] = $scimType;
		}

		$response = new JsonResponse($payload, $status, $headers);
		$response->headers->set('Content-Type', self::CONTENT_TYPE);
		$response->headers->set('Cache-Control', 'no-store');

		return $response;
	}

	public static function fromException(ScimException $e): JsonResponse
	{
		return self::create($e->getStatusCode(), $e->getMessage(), $e->getScimType(), $e->getHeaders());
	}

	/**
	 * @param array<string, mixed>  $data
	 * @param array<string, string> $headers
	 */
	public static function json(array $data, int $status = 200, array $headers = []): JsonResponse
	{
		$response = new JsonResponse($data, $status, $headers);
		$response->headers->set('Content-Type', self::CONTENT_TYPE);
		$response->headers->set('Cache-Control', 'no-store');

		return $response;
	}
}
