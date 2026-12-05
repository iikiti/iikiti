<?php

declare(strict_types=1);

namespace iikiti\Extension\SemanticSearch\Command;

use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Search\Repository\SearchIndexRepository;
use iikiti\CMS\Search\Strategy\PostgreSQL\PostgreSQLSearchSqlHelper;
use iikiti\Extension\SemanticSearch\Message\BackfillSearchEmbeddings;
use iikiti\Extension\SemanticSearch\Message\EmbedSearchObject;
use iikiti\Extension\SemanticSearch\MessageHandler\EmbedSearchObjectHandler;
use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfig;
use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfigResolver;
use iikiti\Extension\SemanticSearch\Service\VectorSchemaManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsCommand(
	name: 'iikiti:search:embeddings:backfill',
	description: 'Backfill vector embeddings for enabled hybrid/semantic search indexes.',
)]
final class EmbeddingsBackfillCommand extends Command
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly SearchIndexRepository $indexRepository,
		private readonly SemanticSearchConfigResolver $configResolver,
		private readonly PluginActivationChecker $activationChecker,
		private readonly VectorSchemaManager $schemaManager,
		private readonly EmbedSearchObjectHandler $embedHandler,
		private readonly MessageBusInterface $messageBus,
		private readonly PostgreSQLSearchSqlHelper $sqlHelper = new PostgreSQLSearchSqlHelper(),
		private readonly ?AuditRecorder $auditRecorder = null,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->
			addArgument('slug', InputArgument::OPTIONAL, 'Specific search index slug to backfill (defaults to all hybrid-enabled indexes).')->
			addOption('sync', null, InputOption::VALUE_NONE, 'Process embeddings synchronously in this CLI process instead of queueing async jobs.')->
			addOption('batch-size', null, InputOption::VALUE_REQUIRED, 'Batch size per page.', '25')->
			addOption('force', null, InputOption::VALUE_NONE, 'Re-embed even if content_hash is unchanged.');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$application = $this->configResolver->resolveApplication();
		if (!$this->activationChecker->isActiveForApplication(SemanticSearchConfig::PLUGIN_SLUG, $application)) {
			$io->error('Plugin "iikiti-semantic-search" is not active. Enable it first.');

			return self::FAILURE;
		}

		$config = $this->configResolver->resolveForApplication($application);
		if (!$config->isConfigured()) {
			$io->error('Embedding provider is not configured.');

			return self::FAILURE;
		}
		if (!$config->isEndpointAllowed()) {
			$io->error(sprintf('Embedding provider endpoint "%s" is blocked by private-network policy. Set %s=true if targeting localhost or a LAN endpoint.', $config->resolvedEndpoint(), SemanticSearchConfig::ALLOW_PRIVATE_ENDPOINTS_ENV));

			return self::FAILURE;
		}

		$status = $this->schemaManager->ensureSchema($config);
		if (!$status->schemaReady) {
			$io->error($status->message);

			return self::FAILURE;
		}

		$rawBatch = (string) $input->getOption('batch-size');
		if (!ctype_digit($rawBatch) || (int) $rawBatch < 1 || (int) $rawBatch > 100) {
			$io->error('--batch-size must be between 1 and 100.');

			return self::FAILURE;
		}
		$batchSize = (int) $rawBatch;
		$sync = (bool) $input->getOption('sync');
		$force = (bool) $input->getOption('force');
		$slugArg = $input->getArgument('slug');

		if (is_string($slugArg) && '' !== trim($slugArg)) {
			$requestedSlug = strtolower(trim($slugArg));
			$matchingIndex = $this->indexRepository->findBySlug($requestedSlug) ??
				$this->indexRepository->findOneBy(['slug' => $requestedSlug, 'isEnabled' => true]);
			if (null === $matchingIndex || !$matchingIndex->isEnabled()) {
				$io->error(sprintf('Search index "%s" does not exist or is disabled.', $requestedSlug));

				return self::FAILURE;
			}
			$slugs = [$matchingIndex->getSlug()];
		} else {
			$slugs = $this->resolveHybridSlugs($config);
		}

		if ([] === $slugs) {
			$io->warning('No enabled hybrid search indexes found.');

			return self::SUCCESS;
		}

		if (!$sync) {
			foreach ($slugs as $slug) {
				$this->messageBus->dispatch(new BackfillSearchEmbeddings($slug, 0, $batchSize, $force));
				$io->writeln(sprintf('Queued async embedding backfill for index "%s".', $slug));
			}

			$this->auditRecorder?->record(
				summary: sprintf('Queued async semantic embedding backfill for %d index(es)', count($slugs)),
				action: 'semantic_backfill_triggered',
				objectType: 'search_embeddings',
				details: [
					'mode' => 'async',
					'slugs' => $slugs,
					'batch_size' => $batchSize,
					'force' => $force,
				],
				actorType: 'system',
			);

			return self::SUCCESS;
		}

		$connection = $this->entityManager->getConnection();
		$prefix = $this->sqlHelper->resolveSchemaPrefix($this->tableNames->getSchema());
		$counts = ['embedded' => 0, 'unchanged' => 0, 'deleted' => 0, 'skipped' => 0];

		foreach ($slugs as $slug) {
			$searchTable = $prefix.'search_'.$this->sqlHelper->sanitizeIdentifier($slug);
			if (!$this->sqlHelper->tableExists($connection, $searchTable)) {
				$io->warning(sprintf('Index table "%s" does not exist; skipping.', $searchTable));
				continue;
			}

			$lastType = '';
			$lastId = 0;
			do {
				$rows = $connection->fetchAllAssociative(
					sprintf(
						'SELECT object_type, object_id FROM %s '.
						'WHERE (object_type, object_id) > (:last_type, :last_id) '.
						'ORDER BY object_type ASC, object_id ASC LIMIT :limit',
						$searchTable,
					),
					['last_type' => $lastType, 'last_id' => $lastId, 'limit' => $batchSize],
					['last_type' => ParameterType::STRING, 'last_id' => ParameterType::INTEGER, 'limit' => ParameterType::INTEGER],
				);

				foreach ($rows as $row) {
					$rowType = (string) ($row['object_type'] ?? '');
					$rowId = $row['object_id'] ?? null;
					if ('' === $rowType || null === $rowId) {
						continue;
					}
					$lastType = $rowType;
					$lastId = $rowId;
					$outcome = $this->embedHandler->process(new EmbedSearchObject($slug, $rowType, $rowId, $force));
					$counts[$outcome] = $counts[$outcome] + 1;
				}
			} while (count($rows) === $batchSize);
		}

		$this->auditRecorder?->record(
			summary: sprintf('Ran synchronous semantic embedding backfill for %d index(es) (%d embedded)', count($slugs), $counts['embedded']),
			action: 'semantic_backfill_triggered',
			objectType: 'search_embeddings',
			details: [
				'mode' => 'sync',
				'slugs' => $slugs,
				'batch_size' => $batchSize,
				'force' => $force,
				'counts' => $counts,
			],
			actorType: 'system',
		);

		$io->success(sprintf(
			'Synchronously processed embeddings: %d embedded, %d unchanged, %d deleted, %d skipped.',
			$counts['embedded'],
			$counts['unchanged'],
			$counts['deleted'],
			$counts['skipped'],
		));

		return self::SUCCESS;
	}

	/**
	 * @return list<string>
	 */
	private function resolveHybridSlugs(SemanticSearchConfig $config): array
	{
		$slugs = [];
		foreach ($this->indexRepository->findBy(['isEnabled' => true]) as $index) {
			$slug = $index->getSlug();
			if ('postgresql_hybrid' === $index->getEngine() ||
				true === $index->getOption('hybrid_enabled', false) ||
				in_array(strtolower($slug), $config->hybridIndexSlugs, true)
			) {
				$slugs[] = $slug;
			}
		}

		return array_values(array_unique($slugs));
	}
}
