<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoScim\Controller;

use iikiti\Extension\SsoScim\Dto\ScimClientContext;
use iikiti\Extension\SsoScim\Http\ScimErrorResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
#[Route('/api/scim/v2')]
final readonly class ScimDiscoveryController
{
	public const int MAX_FILTER_RESULTS = 200;
	public const int MAX_BULK_OPERATIONS = 200;
	public const int MAX_BULK_PAYLOAD_BYTES = 2097152; // 2 MiB

	#[Route('/ServiceProviderConfig', name: 'api_scim_service_provider_config', methods: ['GET'])]
	public function serviceProviderConfig(ScimClientContext $context, Request $request): JsonResponse
	{
		$baseUrl = $this->baseUrl($request);

		return ScimErrorResponse::json([
			'schemas' => ['urn:ietf:params:scim:schemas:core:2.0:ServiceProviderConfig'],
			'documentationUri' => $baseUrl.'/ServiceProviderConfig',
			'patch' => ['supported' => true],
			'bulk' => [
				'supported' => true,
				'maxOperations' => self::MAX_BULK_OPERATIONS,
				'maxPayloadSize' => self::MAX_BULK_PAYLOAD_BYTES,
			],
			'filter' => [
				'supported' => true,
				'maxResults' => self::MAX_FILTER_RESULTS,
			],
			'changePassword' => ['supported' => false],
			'sort' => ['supported' => false],
			'etag' => ['supported' => true],
			'authenticationSchemes' => [
				[
					'type' => 'oauthbearertoken',
					'name' => 'OAuth Bearer Token',
					'description' => 'Authentication scheme using the SCIM Bearer Token standard',
					'primary' => true,
				],
			],
			'meta' => [
				'resourceType' => 'ServiceProviderConfig',
				'location' => $baseUrl.'/ServiceProviderConfig',
			],
		]);
	}

	#[Route('/ResourceTypes', name: 'api_scim_resource_types', methods: ['GET'])]
	public function resourceTypes(ScimClientContext $context, Request $request): JsonResponse
	{
		$baseUrl = $this->baseUrl($request);

		return ScimErrorResponse::json([
			'schemas' => ['urn:ietf:params:scim:api:messages:2.0:ListResponse'],
			'totalResults' => 2,
			'startIndex' => 1,
			'itemsPerPage' => 2,
			'Resources' => [
				[
					'schemas' => ['urn:ietf:params:scim:schemas:core:2.0:ResourceType'],
					'id' => 'User',
					'name' => 'User',
					'endpoint' => '/Users',
					'schema' => 'urn:ietf:params:scim:schemas:core:2.0:User',
					'schemaExtensions' => [
						[
							'schema' => 'urn:ietf:params:scim:schemas:extension:enterprise:2.0:User',
							'required' => false,
						],
					],
					'meta' => [
						'resourceType' => 'ResourceType',
						'location' => $baseUrl.'/ResourceTypes/User',
					],
				],
				[
					'schemas' => ['urn:ietf:params:scim:schemas:core:2.0:ResourceType'],
					'id' => 'Group',
					'name' => 'Group',
					'endpoint' => '/Groups',
					'schema' => 'urn:ietf:params:scim:schemas:core:2.0:Group',
					'meta' => [
						'resourceType' => 'ResourceType',
						'location' => $baseUrl.'/ResourceTypes/Group',
					],
				],
			],
		]);
	}

	#[Route('/Schemas', name: 'api_scim_schemas', methods: ['GET'])]
	public function schemas(ScimClientContext $context, Request $request): JsonResponse
	{
		$baseUrl = $this->baseUrl($request);

		return ScimErrorResponse::json([
			'schemas' => ['urn:ietf:params:scim:api:messages:2.0:ListResponse'],
			'totalResults' => 3,
			'startIndex' => 1,
			'itemsPerPage' => 3,
			'Resources' => [
				[
					'id' => 'urn:ietf:params:scim:schemas:core:2.0:User',
					'name' => 'User',
					'description' => 'User Account',
					'meta' => ['resourceType' => 'Schema', 'location' => $baseUrl.'/Schemas/urn:ietf:params:scim:schemas:core:2.0:User'],
				],
				[
					'id' => 'urn:ietf:params:scim:schemas:extension:enterprise:2.0:User',
					'name' => 'EnterpriseUser',
					'description' => 'Enterprise User Extension',
					'meta' => ['resourceType' => 'Schema', 'location' => $baseUrl.'/Schemas/urn:ietf:params:scim:schemas:extension:enterprise:2.0:User'],
				],
				[
					'id' => 'urn:ietf:params:scim:schemas:core:2.0:Group',
					'name' => 'Group',
					'description' => 'Group',
					'meta' => ['resourceType' => 'Schema', 'location' => $baseUrl.'/Schemas/urn:ietf:params:scim:schemas:core:2.0:Group'],
				],
			],
		]);
	}

	#[Route('/Me', name: 'api_scim_me_not_implemented', methods: ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'])]
	public function me(ScimClientContext $context): JsonResponse
	{
		return ScimErrorResponse::create(Response::HTTP_NOT_IMPLEMENTED, 'The /Me endpoint is not supported.');
	}

	private function baseUrl(Request $request): string
	{
		return rtrim($request->getSchemeAndHttpHost(), '/').'/api/scim/v2';
	}
}
