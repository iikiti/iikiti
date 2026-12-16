<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration\Plugin;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Plugin\Migration\DoctrinePluginMigrationRunner;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;

final class DoctrinePluginMigrationRunnerIntegrationTest extends KernelTestCase
{
	private string $tempDir;
	private string $tableName;
	private string $namespace;

	#[\Override]
	protected function setUp(): void
	{
		self::bootKernel();
		$suffix = bin2hex(random_bytes(4));
		$this->tempDir = sys_get_temp_dir().'/iikiti-mig-int-'.$suffix;
		$this->tableName = 'plugin_mig_test_'.$suffix;
		$this->namespace = 'Acme\\MigTest'.strtoupper($suffix).'\\Migrations';
		mkdir($this->tempDir, 0o775, true);

		$classCode = sprintf(<<<'PHP'
			<?php
			declare(strict_types=1);
			namespace %s;
			use Doctrine\DBAL\Schema\Schema;
			use Doctrine\Migrations\AbstractMigration;
			final class Version20261213235959 extends AbstractMigration
			{
				public function up(Schema $schema): void
				{
					$this->addSql('CREATE TABLE IF NOT EXISTS %s (id BIGSERIAL PRIMARY KEY, label VARCHAR(64) NOT NULL)');
				}
				public function down(Schema $schema): void
				{
					$this->addSql('DROP TABLE IF EXISTS %s');
				}
			}
			PHP, $this->namespace, $this->tableName, $this->tableName);

		file_put_contents($this->tempDir.'/Version20261213235959.php', $classCode);
	}

	#[\Override]
	protected function tearDown(): void
	{
		/** @var Connection $conn */
		$conn = self::getContainer()->get(Connection::class);
		$conn->executeStatement('DROP TABLE IF EXISTS '.$this->tableName);
		$conn->executeStatement('DELETE FROM doctrine_migration_versions WHERE version LIKE :prefix', ['prefix' => $this->namespace.'\\%']);
		new Filesystem()->remove($this->tempDir);
		parent::tearDown();
	}

	public function testMigrateUpAndDownAreStrictlyNamespaceScoped(): void
	{
		/** @var Connection $conn */
		$conn = self::getContainer()->get(Connection::class);
		$coreCountBefore = (int) $conn->fetchOne("SELECT COUNT(*) FROM doctrine_migration_versions WHERE version LIKE 'DoctrineMigrations\\\\%'");

		$runner = new DoctrinePluginMigrationRunner($conn);
		$up = $runner->migrateUp($this->namespace, $this->tempDir);
		self::assertSame([$this->namespace.'\\Version20261213235959'], $up);
		self::assertTrue($conn->createSchemaManager()->tablesExist([$this->tableName]));

		$down = $runner->migrateDown($this->namespace, $this->tempDir);
		self::assertSame([$this->namespace.'\\Version20261213235959'], $down);
		self::assertFalse($conn->createSchemaManager()->tablesExist([$this->tableName]));

		// Verify core DoctrineMigrations were NEVER touched.
		$coreCountAfter = (int) $conn->fetchOne("SELECT COUNT(*) FROM doctrine_migration_versions WHERE version LIKE 'DoctrineMigrations\\\\%'");
		self::assertSame($coreCountBefore, $coreCountAfter);
	}
}
