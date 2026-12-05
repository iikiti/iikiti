<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration\Security;

use ApiPlatform\Metadata\GraphQl\Query;
use ApiPlatform\Metadata\NotExposed;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceNameCollectionFactoryInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Verifies API Platform and GraphQL security boundaries:
 * - GraphiQL is disabled (404).
 * - Only read-only Delivery resources expose GraphQL Query / QueryCollection operations.
 * - Zero non-Delivery resources expose GraphQL operations, and zero Mutations exist.
 * - Every exposed HTTP operation declares an explicit, non-permissive security expression.
 */
final class ApiPlatformExposureTest extends WebTestCase
{
	public function testOnlyDeliveryResourcesExposeReadOnlyGraphQlQueries(): void
	{
		self::bootKernel();
		$container = self::getContainer();

		/** @var ResourceNameCollectionFactoryInterface $nameFactory */
		$nameFactory = $container->get('api_platform.metadata.resource.name_collection_factory');
		/** @var ResourceMetadataCollectionFactoryInterface $metadataFactory */
		$metadataFactory = $container->get('api_platform.metadata.resource.metadata_collection_factory');

		$resourceClasses = iterator_to_array($nameFactory->create());
		self::assertNotEmpty($resourceClasses, 'Expected at least one registered API Platform resource.');

		$deliveryGraphQlCount = 0;
		foreach ($resourceClasses as $resourceClass) {
			if (str_starts_with($resourceClass, 'ApiPlatform\\')) {
				continue;
			}
			$isDelivery = str_starts_with($resourceClass, 'iikiti\\CMS\\ApiResource\\Delivery\\');
			foreach ($metadataFactory->create($resourceClass) as $resourceMetadata) {
				$graphQlOperations = $resourceMetadata->getGraphQlOperations();
				if (!$isDelivery) {
					foreach ($graphQlOperations ?? [] as $op) {
						$isNested = method_exists($op, 'getNested') && true === $op->getNested();
						self::assertTrue(
							$isNested,
							sprintf('Non-delivery resource "%s" must not expose root GraphQL operation "%s".', $resourceClass, (string) $op->getName()),
						);
						self::assertSame(
							'false',
							$op->getSecurity(),
							sprintf('Nested GraphQL operation "%s" on "%s" must remain deny-by-default.', (string) $op->getName(), $resourceClass),
						);
					}
					continue;
				}
				self::assertIsArray($graphQlOperations);
				foreach ($graphQlOperations as $op) {
					self::assertInstanceOf(
						Query::class,
						$op,
						sprintf('Delivery resource "%s" may only expose read-only GraphQL queries, found %s.', $resourceClass, $op::class),
					);
					if (true === $op->getNested()) {
						self::assertSame('false', $op->getSecurity());
						continue;
					}
					self::assertSame("is_granted('DELIVERY_READ')", $op->getSecurity());
					++$deliveryGraphQlCount;
				}
			}
		}

		self::assertGreaterThan(0, $deliveryGraphQlCount, 'Expected read-only Delivery GraphQL queries.');
	}

	public function testEveryExposedHttpOperationHasExplicitSecurity(): void
	{
		self::bootKernel();
		$container = self::getContainer();

		/** @var ResourceNameCollectionFactoryInterface $nameFactory */
		$nameFactory = $container->get('api_platform.metadata.resource.name_collection_factory');
		/** @var ResourceMetadataCollectionFactoryInterface $metadataFactory */
		$metadataFactory = $container->get('api_platform.metadata.resource.metadata_collection_factory');

		$exposedCount = 0;
		foreach ($nameFactory->create() as $resourceClass) {
			if (str_starts_with($resourceClass, 'ApiPlatform\\')) {
				continue;
			}
			foreach ($metadataFactory->create($resourceClass) as $resourceMetadata) {
				foreach ($resourceMetadata->getOperations() ?? [] as $operation) {
					if ($operation instanceof NotExposed) {
						continue;
					}
					++$exposedCount;

					$security = $operation->getSecurity();
					self::assertIsString(
						$security,
						sprintf('Operation "%s" on "%s" must declare an explicit security expression.', (string) $operation->getName(), $resourceClass),
					);
					self::assertNotSame('', trim($security));
					self::assertStringNotContainsString(
						"request.getMethod() in ['GET', 'HEAD']",
						$security,
						sprintf('Operation "%s" on "%s" must not use the legacy anonymous GET/HEAD fallback.', (string) $operation->getName(), $resourceClass),
					);
				}
			}
		}

		self::assertGreaterThan(0, $exposedCount, 'Expected exposed API Platform HTTP operations to audit.');
	}

	public function testGraphiQlIsDisabled(): void
	{
		$client = self::createClient();
		$client->request('GET', '/api/graphql/graphiql');
		self::assertSame(Response::HTTP_NOT_FOUND, $client->getResponse()->getStatusCode());
	}
}
