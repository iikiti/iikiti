<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\SemanticSearch;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Plugin\PluginManifest;
use iikiti\CMS\Plugin\PluginRegistry;
use iikiti\CMS\Registry\ApplicationRegistry;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\ApplicationRepository;
use iikiti\CMS\Search\Entity\SearchIndex;
use iikiti\CMS\Search\Repository\SearchIndexRepository;
use iikiti\CMS\Search\Strategy\PostgreSQL\PostgreSQLSearchSqlHelper;
use iikiti\CMS\Service\Configuration;
use iikiti\Extension\SemanticSearch\Command\EmbeddingsBackfillCommand;
use iikiti\Extension\SemanticSearch\Command\EmbeddingsInitCommand;
use iikiti\Extension\SemanticSearch\Command\EmbeddingsPruneCommand;
use iikiti\Extension\SemanticSearch\Command\EmbeddingsStatusCommand;
use iikiti\Extension\SemanticSearch\Embedding\EmbeddingProviderRegistry;
use iikiti\Extension\SemanticSearch\Indexing\SearchDocumentExtractor;
use iikiti\Extension\SemanticSearch\Indexing\TextChunker;
use iikiti\Extension\SemanticSearch\Message\BackfillSearchEmbeddings;
use iikiti\Extension\SemanticSearch\MessageHandler\EmbedSearchObjectHandler;
use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfig;
use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfigResolver;
use iikiti\Extension\SemanticSearch\Service\VectorSchemaManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

final class SemanticSearchCommandsTest extends TestCase
{
	public function testStatusInitBackfillAndPruneCommands(): void
	{
		$connection = self::createStub(Connection::class);
		$connection->method('quote')->willReturnCallback(static fn (mixed $v): string => "'".(string) $v."'");
		$connection->method('fetchAssociative')->willReturn(['default_version' => '0.8.0', 'installed_version' => '0.8.0']);
		$connection->method('fetchOne')->willReturn(1);
		$connection->method('executeStatement')->willReturn(3);
		$connection->method('fetchAllAssociative')->willReturn([
			['object_type' => 'page', 'object_id' => 10],
		]);

		$em = self::createStub(EntityManagerInterface::class);
		$em->method('getConnection')->willReturn($connection);

		$app = new Application();
		$cfg = new Configuration([]);
		$cfg->enablePlugin(SemanticSearchConfig::PLUGIN_SLUG);
		$app->setConfiguration($cfg);

		$appRepo = self::createStub(ApplicationRepository::class);
		$appRepo->method('findOneBy')->willReturn($app);

		$registry = new PluginRegistry();
		$registry->add(new PluginManifest(
			'Semantic Search',
			SemanticSearchConfig::PLUGIN_SLUG,
			'iikiti\\Extension\\SemanticSearch',
			'iikiti\\Extension\\SemanticSearch\\SemanticSearchBundle',
			'1.0.0',
			'>=1.0.0',
			activationMode: PluginManifest::ACTIVATION_OPT_IN,
			scope: PluginManifest::SCOPE_APPLICATION,
		));

		$checker = new PluginActivationChecker($registry, self::createStub(SiteRegistry::class), self::createStub(ApplicationRegistry::class), $appRepo);
		$resolver = new SemanticSearchConfigResolver(self::createStub(ApplicationRegistry::class), $appRepo, null, 'openai', 'https://api.openai.com/v1', 'text-embedding-3-small', 64, 'sk-test');
		$tableNames = new DatabaseTableNameResolver($connection, 'cms');
		$sqlHelper = new PostgreSQLSearchSqlHelper();
		$schemaManager = new VectorSchemaManager($em, $tableNames, $sqlHelper);

		$frontend = new SearchIndex('frontend', 'Frontend');
		$indexRepo = self::createStub(SearchIndexRepository::class);
		$indexRepo->method('findBy')->willReturn([$frontend]);
		$indexRepo->method('findBySlug')->willReturnCallback(static fn (string $s): ?SearchIndex => 'frontend' === $s ? $frontend : null);

		$statusCmd = new EmbeddingsStatusCommand($resolver, $checker, $schemaManager, $indexRepo);
		$statusTester = new CommandTester($statusCmd);
		self::assertSame(Command::SUCCESS, $statusTester->execute([]));
		self::assertStringContainsString('Semantic Search (pgvector) Status', $statusTester->getDisplay());

		$initCmd = new EmbeddingsInitCommand($resolver, $schemaManager);
		$initTester = new CommandTester($initCmd);
		self::assertSame(Command::SUCCESS, $initTester->execute([]));

		$dispatched = [];
		$bus = self::createStub(MessageBusInterface::class);
		$bus->method('dispatch')->willReturnCallback(static function (object $m) use (&$dispatched): Envelope {
			$dispatched[] = $m;

			return new Envelope($m);
		});

		$handler = new EmbedSearchObjectHandler(
			$em,
			$indexRepo,
			$resolver,
			$checker,
			$schemaManager,
			new SearchDocumentExtractor($em, $tableNames, $sqlHelper),
			new TextChunker(),
			new EmbeddingProviderRegistry([]),
		);

		$backfillCmd = new EmbeddingsBackfillCommand($em, $tableNames, $indexRepo, $resolver, $checker, $schemaManager, $handler, $bus, $sqlHelper);
		$backfillTester = new CommandTester($backfillCmd);
		self::assertSame(Command::FAILURE, $backfillTester->execute(['slug' => 'missing_slug']));
		self::assertSame(Command::SUCCESS, $backfillTester->execute(['slug' => 'frontend']));
		self::assertCount(1, $dispatched);
		self::assertInstanceOf(BackfillSearchEmbeddings::class, $dispatched[0]);

		$pruneCmd = new EmbeddingsPruneCommand($em, $tableNames, $resolver, $schemaManager, $sqlHelper);
		$pruneTester = new CommandTester($pruneCmd);
		self::assertSame(Command::SUCCESS, $pruneTester->execute([]));
		self::assertStringContainsString('Pruned 3 orphaned row(s) and 0 stale-model row(s)', (string) preg_replace('/\s+/', ' ', $pruneTester->getDisplay()));

		// Cover --all-models prune branch
		self::assertSame(Command::SUCCESS, $pruneTester->execute(['--all-models' => true]));
		self::assertStringContainsString('Pruned 3 orphaned row(s) and 3 stale-model row(s)', (string) preg_replace('/\s+/', ' ', $pruneTester->getDisplay()));

		// Cover --sync backfill branch (composite keyset SQL + ParameterType::INTEGER + outcome summary)
		$syncQueries = [];
		$syncConn = self::createStub(Connection::class);
		$syncConn->method('quote')->willReturnCallback(static fn (mixed $v): string => "'".(string) $v."'");
		$syncConn->method('fetchAssociative')->willReturn(['default_version' => '0.8.0', 'installed_version' => '0.8.0']);
		$syncConn->method('fetchOne')->willReturn(1);
		$syncConn->method('fetchAllAssociative')->willReturnCallback(
			static function (string $sql, array $params, array $types) use (&$syncQueries): array {
				$syncQueries[] = ['sql' => $sql, 'types' => $types];
				if (1 === count($syncQueries)) {
					return [
						['object_type' => 'page', 'object_id' => 10],
					];
				}

				return [];
			},
		);
		$syncEm = self::createStub(EntityManagerInterface::class);
		$syncEm->method('getConnection')->willReturn($syncConn);

		$syncHandler = new EmbedSearchObjectHandler(
			$syncEm,
			$indexRepo,
			$resolver,
			$checker,
			new VectorSchemaManager($syncEm, $tableNames, $sqlHelper),
			new SearchDocumentExtractor($syncEm, $tableNames, $sqlHelper),
			new TextChunker(),
			new EmbeddingProviderRegistry([]),
		);
		$syncBackfillCmd = new EmbeddingsBackfillCommand($syncEm, $tableNames, $indexRepo, $resolver, $checker, new VectorSchemaManager($syncEm, $tableNames, $sqlHelper), $syncHandler, $bus, $sqlHelper);
		$syncTester = new CommandTester($syncBackfillCmd);
		self::assertSame(Command::SUCCESS, $syncTester->execute(['slug' => 'frontend', '--sync' => true]));
		self::assertNotEmpty($syncQueries);
		self::assertStringContainsString('(object_type, object_id) > (:last_type, :last_id)', $syncQueries[0]['sql']);
		self::assertSame(ParameterType::INTEGER, $syncQueries[0]['types']['last_id'] ?? null);
		$normalizedSyncDisplay = (string) preg_replace('/\s+/', ' ', $syncTester->getDisplay());
		self::assertStringContainsString('Synchronously processed embeddings: 0 embedded, 0 unchanged, 1 deleted, 0 skipped.', $normalizedSyncDisplay);

		// Cover blocked private endpoint failure
		$privateResolver = new SemanticSearchConfigResolver(self::createStub(ApplicationRegistry::class), $appRepo, null, 'ollama', 'http://127.0.0.1:11434', 'nomic-embed-text', 768, '');
		$blockedCmd = new EmbeddingsBackfillCommand($em, $tableNames, $indexRepo, $privateResolver, $checker, $schemaManager, $handler, $bus, $sqlHelper);
		$blockedTester = new CommandTester($blockedCmd);
		self::assertSame(Command::FAILURE, $blockedTester->execute(['slug' => 'frontend']));
		self::assertStringContainsString('private-network policy', $blockedTester->getDisplay());
	}
}
