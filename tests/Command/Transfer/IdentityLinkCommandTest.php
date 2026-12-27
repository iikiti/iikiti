<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Command\Transfer;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Result;
use iikiti\CMS\Command\Transfer\IdentityLinkCommand;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\ContentTypeDefinition;
use iikiti\CMS\Transfer\Identity\EntityKeyResolver;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class IdentityLinkCommandTest extends TestCase
{
	private string $tmpDir;

	protected function setUp(): void
	{
		$this->tmpDir = sys_get_temp_dir().'/iikiti-identity-link-'.bin2hex(random_bytes(4));
		mkdir($this->tmpDir, 0o775, true);
	}

	protected function tearDown(): void
	{
		foreach (glob($this->tmpDir.'/*') ?: [] as $file) {
			@unlink($file);
		}
		@rmdir($this->tmpDir);
	}

	public function testDryRunLinksSitesFirstAndDoesNotWrite(): void
	{
		$siteTargetUuid = '01950000-0000-7000-8000-000000000010';
		$ctTargetUuid = '01950000-0000-7000-8000-000000000020';

		file_put_contents($this->tmpDir.'/map.json', json_encode([
			'sites' => ['main' => ['local_id' => 1, 'target_uuid' => $siteTargetUuid]],
		], JSON_THROW_ON_ERROR));

		file_put_contents($this->tmpDir.'/bundle.ndjson', json_encode([
			'type' => ContentTypeDefinition::class,
			'uuid' => $ctTargetUuid,
			'fields' => ['slug' => 'article'],
		], JSON_THROW_ON_ERROR)."\n");

		$ctResult = self::createStub(Result::class);
		$ctResult->method('fetchAllAssociative')->willReturn([['id' => '55', 'natural_key' => 'article']]);

		$uuidCheckResult = self::createStub(Result::class);
		$uuidCheckResult->method('fetchAllAssociative')->willReturn([]);

		$connection = $this->createMock(Connection::class);
		$connection->method('quoteSingleIdentifier')->willReturnCallback(static fn (string $id): string => $id);
		$connection->method('fetchOne')->willReturnMap([
			['SELECT uuid FROM public.object_identity WHERE id = :id', ['id' => 1], [], '01950000-0000-7000-8000-000000000001'],
			['SELECT type FROM public.object_lookup WHERE id = :id', ['id' => 1], [], 'site'],
			['SELECT uuid FROM public.object_identity WHERE id = :id', ['id' => 55], [], '01950000-0000-7000-8000-000000000002'],
		]);
		$connection->method('executeQuery')->willReturnCallback(
			static function (string $sql, array $params, array $types) use ($ctResult, $uuidCheckResult): Result {
				if (str_contains($sql, 'ct_slug AS natural_key')) {
					return $ctResult;
				}

				return $uuidCheckResult;
			},
		);
		$connection->expects(self::never())->method('beginTransaction');
		$connection->expects(self::never())->method('executeStatement');

		$tableNames = new DatabaseTableNameResolver($connection, 'public');
		$resolver = new EntityKeyResolver($connection, $tableNames);
		$command = new IdentityLinkCommand($connection, $tableNames, $resolver);
		$tester = new CommandTester($command);

		$exitCode = $tester->execute([
			'--map' => $this->tmpDir.'/map.json',
			'--from-manifest' => $this->tmpDir,
		]);

		self::assertSame(Command::SUCCESS, $exitCode);
		$display = $tester->getDisplay();
		self::assertStringContainsString('Dry-run: 2 object(s) would be re-linked', $display);
		$sitePos = strpos($display, 'site');
		$naturalPos = strpos($display, 'natural');
		self::assertNotFalse($sitePos);
		self::assertNotFalse($naturalPos);
		self::assertLessThan($naturalPos, $sitePos);
	}

	public function testFailsClosedWhenTargetUuidBelongsToAnotherObject(): void
	{
		$targetUuid = '01950000-0000-7000-8000-000000000099';
		file_put_contents($this->tmpDir.'/map.json', json_encode([
			'sites' => ['main' => ['local_id' => 1, 'target_uuid' => $targetUuid]],
		], JSON_THROW_ON_ERROR));

		$uuidCheckResult = self::createStub(Result::class);
		$uuidCheckResult->method('fetchAllAssociative')->willReturn([
			['id' => '999', 'uuid' => $targetUuid, 'type' => 'page', 'site_id' => '1'],
		]);

		$connection = $this->createMock(Connection::class);
		$connection->method('quoteSingleIdentifier')->willReturnCallback(static fn (string $id): string => $id);
		$connection->method('fetchOne')->willReturnCallback(
			static function (string $sql): mixed {
				if (str_contains($sql, 'object_lookup')) {
					return 'site';
				}

				return '01950000-0000-7000-8000-000000000001';
			},
		);
		$connection->expects(self::once())->
			method('executeQuery')->
			with(
				self::stringContains('WHERE uuid IN (?)'),
				[[$targetUuid]],
				[ArrayParameterType::STRING],
			)->
			willReturn($uuidCheckResult);
		$connection->expects(self::never())->method('beginTransaction');

		$tableNames = new DatabaseTableNameResolver($connection, 'public');
		$resolver = new EntityKeyResolver($connection, $tableNames);
		$command = new IdentityLinkCommand($connection, $tableNames, $resolver);
		$tester = new CommandTester($command);

		$exitCode = $tester->execute([
			'--map' => $this->tmpDir.'/map.json',
			'--apply' => true,
		]);

		self::assertSame(Command::FAILURE, $exitCode);
		self::assertStringContainsString('already belongs to local object #999', $tester->getDisplay());
	}

	public function testApplyUpdatesUuidsInsideTransaction(): void
	{
		$targetUuid = '01950000-0000-7000-8000-000000000077';
		file_put_contents($this->tmpDir.'/map.json', json_encode([
			'sites' => ['main' => ['local_id' => 1, 'target_uuid' => $targetUuid]],
		], JSON_THROW_ON_ERROR));

		$uuidCheckResult = self::createStub(Result::class);
		$uuidCheckResult->method('fetchAllAssociative')->willReturn([]);

		$connection = $this->createMock(Connection::class);
		$connection->method('quoteSingleIdentifier')->willReturnCallback(static fn (string $id): string => $id);
		$connection->method('fetchOne')->willReturnCallback(
			static function (string $sql): mixed {
				if (str_contains($sql, 'pg_trigger')) {
					return false;
				}
				if (str_contains($sql, 'object_lookup')) {
					return 'site';
				}

				return '01950000-0000-7000-8000-000000000001';
			},
		);
		$connection->method('executeQuery')->willReturn($uuidCheckResult);
		$connection->expects(self::once())->method('beginTransaction');
		$connection->expects(self::once())->method('executeStatement')->with(
			'UPDATE public.object_identity SET uuid = :uuid WHERE id = :id',
			['uuid' => $targetUuid, 'id' => 1],
		);
		$connection->expects(self::once())->method('commit');

		$tableNames = new DatabaseTableNameResolver($connection, 'public');
		$resolver = new EntityKeyResolver($connection, $tableNames);
		$command = new IdentityLinkCommand($connection, $tableNames, $resolver);
		$tester = new CommandTester($command);

		$exitCode = $tester->execute([
			'--map' => $this->tmpDir.'/map.json',
			'--apply' => true,
		]);

		self::assertSame(Command::SUCCESS, $exitCode);
		self::assertStringContainsString('Linked 1 object UUID(s).', $tester->getDisplay());
	}
}
