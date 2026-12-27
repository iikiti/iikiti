<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Transfer\Identity;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Result;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\ContentRelease;
use iikiti\CMS\Entity\Object\ContentTypeDefinition;
use iikiti\CMS\Entity\Object\ReusableBlock;
use iikiti\CMS\Entity\Pipeline\Pipeline;
use iikiti\CMS\Entity\Workflow\WorkflowDefinition;
use iikiti\CMS\Transfer\Identity\EntityKeyResolver;
use PHPUnit\Framework\TestCase;

final class EntityKeyResolverTest extends TestCase
{
	public function testResolveObjectsByUuidsUsesSingleBatchQueryAndNormalizesKeys(): void
	{
		$uuidA = '01950000-0000-7000-8000-000000000001';
		$uuidB = '01950000-0000-7000-8000-000000000002';

		$result = $this->createMock(Result::class);
		$result->expects(self::once())->
			method('fetchAllAssociative')->
			willReturn([
				['id' => '101', 'uuid' => strtoupper($uuidA), 'type' => 'page', 'site_id' => '5'],
				['id' => '202', 'uuid' => $uuidB, 'type' => 'template', 'site_id' => '5'],
			]);

		$connection = $this->createMock(Connection::class);
		$connection->method('quoteSingleIdentifier')->willReturnCallback(static fn (string $id): string => $id);
		$connection->expects(self::once())->
			method('executeQuery')->
			with(
				self::stringContains('WHERE uuid IN (?)'),
				[[$uuidA, $uuidB]],
				[ArrayParameterType::STRING],
			)->
			willReturn($result);

		$resolver = new EntityKeyResolver($connection, new DatabaseTableNameResolver($connection, 'public'));
		$resolved = $resolver->resolveObjectsByUuids([strtoupper($uuidA), $uuidB, 'not-a-uuid', $uuidA]);

		self::assertSame([
			$uuidA => ['id' => 101, 'type' => 'page', 'siteId' => 5],
			$uuidB => ['id' => 202, 'type' => 'template', 'siteId' => 5],
		], $resolved);
	}

	public function testResolveObjectsByUuidsSkipsQueryWhenEmptyOrInvalid(): void
	{
		$connection = $this->createMock(Connection::class);
		$connection->method('quoteSingleIdentifier')->willReturnCallback(static fn (string $id): string => $id);
		$connection->expects(self::never())->method('executeQuery');

		$resolver = new EntityKeyResolver($connection, new DatabaseTableNameResolver($connection, 'public'));
		self::assertSame([], $resolver->resolveObjectsByUuids(['', 'invalid-uuid']));
	}

	public function testResolveNaturalKeysForGlobalObjectType(): void
	{
		$result = self::createStub(Result::class);
		$result->method('fetchAllAssociative')->willReturn([
			['id' => '10', 'natural_key' => 'article'],
			['id' => '11', 'natural_key' => 'landing'],
		]);

		$connection = $this->createMock(Connection::class);
		$connection->method('quoteSingleIdentifier')->willReturnCallback(static fn (string $id): string => $id);
		$connection->expects(self::once())->
			method('executeQuery')->
			with(
				self::stringContains('ct_slug AS natural_key'),
				['contenttypedefinition', ['article', 'landing']],
				[ParameterType::STRING, ArrayParameterType::STRING],
			)->
			willReturn($result);

		$resolver = new EntityKeyResolver($connection, new DatabaseTableNameResolver($connection, 'cms'));
		self::assertSame(
			['article' => 10, 'landing' => 11],
			$resolver->resolveNaturalKeys(ContentTypeDefinition::class, ['article', 'landing']),
		);
	}

	public function testResolveNaturalKeysForSiteScopedContentRelease(): void
	{
		$result = self::createStub(Result::class);
		$result->method('fetchAllAssociative')->willReturn([
			['id' => '77', 'natural_key' => 'q1-launch'],
		]);

		$connection = $this->createMock(Connection::class);
		$connection->method('quoteSingleIdentifier')->willReturnCallback(static fn (string $id): string => $id);
		$connection->expects(self::once())->
			method('executeQuery')->
			with(
				self::stringContains('AND site_id = ?'),
				['contentrelease', ['q1-launch'], 3],
				[ParameterType::STRING, ArrayParameterType::STRING, ParameterType::INTEGER],
			)->
			willReturn($result);

		$resolver = new EntityKeyResolver($connection, new DatabaseTableNameResolver($connection, 'cms'));
		self::assertSame(
			['q1-launch' => 77],
			$resolver->resolveNaturalKeys(ContentRelease::class, ['q1-launch'], 3),
		);
	}

	public function testResolveNaturalKeysForPipelineUsesGlobalSentinelZero(): void
	{
		$result = self::createStub(Result::class);
		$result->method('fetchAllAssociative')->willReturn([
			['id' => '42', 'natural_key' => 'notify-slack'],
		]);

		$connection = $this->createMock(Connection::class);
		$connection->method('quoteSingleIdentifier')->willReturnCallback(static fn (string $id): string => $id);
		$connection->expects(self::once())->
			method('executeQuery')->
			with(
				self::stringContains('pipelines'),
				[0, ['notify-slack']],
				[ParameterType::INTEGER, ArrayParameterType::STRING],
			)->
			willReturn($result);

		$resolver = new EntityKeyResolver($connection, new DatabaseTableNameResolver($connection, 'cms'));
		self::assertSame(
			['notify-slack' => 42],
			$resolver->resolveNaturalKeys(Pipeline::class, ['notify-slack']),
		);
	}

	public function testResolveNaturalKeysForWorkflowDefinition(): void
	{
		$result = self::createStub(Result::class);
		$result->method('fetchAllAssociative')->willReturn([
			['id' => '9', 'owner_type' => 'core', 'owner_key' => 'cms', 'workflow_key' => 'editorial'],
		]);

		$connection = $this->createMock(Connection::class);
		$connection->method('quoteSingleIdentifier')->willReturnCallback(static fn (string $id): string => $id);
		$connection->expects(self::once())->
			method('executeQuery')->
			with(
				self::stringContains('workflow_definitions'),
				['core', 'cms', 'editorial'],
				[ParameterType::STRING, ParameterType::STRING, ParameterType::STRING],
			)->
			willReturn($result);

		$resolver = new EntityKeyResolver($connection, new DatabaseTableNameResolver($connection, 'cms'));
		self::assertSame(
			['core/cms/editorial' => 9],
			$resolver->resolveNaturalKeys(WorkflowDefinition::class, ['core/cms/editorial']),
		);
	}

	public function testResolveNaturalKeysRejectsUnsupportedType(): void
	{
		$connection = self::createStub(Connection::class);
		$connection->method('quoteSingleIdentifier')->willReturnCallback(static fn (string $id): string => $id);
		$resolver = new EntityKeyResolver($connection, new DatabaseTableNameResolver($connection, 'cms'));

		$this->expectException(\InvalidArgumentException::class);
		$resolver->resolveNaturalKeys(ReusableBlock::class === '' ? '' : \stdClass::class, ['foo']);
	}
}
