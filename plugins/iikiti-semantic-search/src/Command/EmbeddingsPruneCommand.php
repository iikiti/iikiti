<?php

declare(strict_types=1);

namespace iikiti\Extension\SemanticSearch\Command;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Search\Strategy\PostgreSQL\PostgreSQLSearchSqlHelper;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\Extension\RelatedContent\Cache\EmbeddingsGenerationMarker;
use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfigResolver;
use iikiti\Extension\SemanticSearch\Service\VectorSchemaManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:search:embeddings:prune',
	description: 'Prune orphaned embedding rows and optionally embeddings from non-active models/dimensions.',
)]
final class EmbeddingsPruneCommand extends Command
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly SemanticSearchConfigResolver $configResolver,
		private readonly VectorSchemaManager $schemaManager,
		private readonly PostgreSQLSearchSqlHelper $sqlHelper = new PostgreSQLSearchSqlHelper(),
		private readonly ?AuditRecorder $auditRecorder = null,
		private readonly ?DatabaseCacheManager $cacheManager = null,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->addOption('all-models', null, InputOption::VALUE_NONE, 'Also delete embeddings belonging to models/providers/dimensions other than the active configuration.');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$connection = $this->entityManager->getConnection();
		$table = $this->schemaManager->getTableName();

		if (!$this->sqlHelper->tableExists($connection, $table)) {
			$io->info('search_embeddings table does not exist; nothing to prune.');

			return self::SUCCESS;
		}

		$prefix = $this->sqlHelper->resolveSchemaPrefix($this->tableNames->getSchema());
		$orphans = (int) $connection->executeStatement(
			sprintf(
				'DELETE FROM %s emb WHERE NOT EXISTS (SELECT 1 FROM %sobject_lookup o WHERE o.id = emb.object_id)',
				$table,
				$prefix,
			),
		);

		$staleModels = 0;
		if ((bool) $input->getOption('all-models')) {
			$config = $this->configResolver->resolve();
			$staleModels = (int) $connection->executeStatement(
				sprintf('DELETE FROM %s WHERE provider <> :provider OR model <> :model OR dimensions <> :dimensions', $table),
				[
					'provider' => $config->provider,
					'model' => $config->model,
					'dimensions' => $config->dimensions,
				],
			);
		}

		if ($orphans + $staleModels > 0) {
			$this->cacheManager?->bumpGeneration(EmbeddingsGenerationMarker::class);
			$this->auditRecorder?->record(
				summary: sprintf('Pruned %d orphaned and %d stale-model semantic embedding row(s)', $orphans, $staleModels),
				action: 'semantic_embeddings_pruned',
				objectType: 'search_embeddings',
				details: [
					'orphans' => $orphans,
					'stale_models' => $staleModels,
					'all_models' => (bool) $input->getOption('all-models'),
				],
				actorType: 'system',
			);
		}

		$io->success(sprintf('Pruned %d orphaned row(s) and %d stale-model row(s).', $orphans, $staleModels));

		return self::SUCCESS;
	}
}
