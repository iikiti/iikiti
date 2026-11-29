<?php

declare(strict_types=1);

namespace iikiti\Extension\SemanticSearch\MessageHandler;

use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Search\Strategy\PostgreSQL\PostgreSQLSearchSqlHelper;
use iikiti\Extension\SemanticSearch\Message\BackfillSearchEmbeddings;
use iikiti\Extension\SemanticSearch\Message\EmbedSearchObject;
use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfig;
use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfigResolver;
use iikiti\Extension\SemanticSearch\Service\VectorSchemaManager;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Keyset-paginated async backfill dispatcher that fans out {@see EmbedSearchObject}
 * messages across bounded pages of indexed search objects.
 */
#[AsMessageHandler]
final class BackfillSearchEmbeddingsHandler
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly SemanticSearchConfigResolver $configResolver,
		private readonly PluginActivationChecker $activationChecker,
		private readonly VectorSchemaManager $schemaManager,
		private readonly MessageBusInterface $messageBus,
		private readonly PostgreSQLSearchSqlHelper $sqlHelper = new PostgreSQLSearchSqlHelper(),
	) {
	}

	public function __invoke(BackfillSearchEmbeddings $message): void
	{
		$application = $this->configResolver->resolveApplication();
		if (!$this->activationChecker->isActiveForApplication(SemanticSearchConfig::PLUGIN_SLUG, $application)) {
			return;
		}

		$config = $this->configResolver->resolveForApplication($application);
		if (!$config->isConfigured() || !$config->isEndpointAllowed()) {
			return;
		}

		if (!$this->schemaManager->probeCapability()->schemaReady) {
			return;
		}

		$batchSize = max(1, min(100, $message->batchSize));
		$prefix = $this->sqlHelper->resolveSchemaPrefix($this->tableNames->getSchema());
		$searchTable = $prefix.'search_'.$this->sqlHelper->sanitizeIdentifier($message->indexSlug);
		$connection = $this->entityManager->getConnection();

		try {
			$rows = $connection->fetchAllAssociative(
				sprintf(
					'SELECT object_type, object_id FROM %s '.
					'WHERE (object_type, object_id) > (:last_type, :last_id) '.
					'ORDER BY object_type ASC, object_id ASC LIMIT :limit',
					$searchTable,
				),
				[
					'last_type' => $message->lastObjectType,
					'last_id' => $message->lastObjectId,
					'limit' => $batchSize,
				],
				[
					'last_type' => ParameterType::STRING,
					'last_id' => ParameterType::INTEGER,
					'limit' => ParameterType::INTEGER,
				],
			);
		} catch (TableNotFoundException) {
			return;
		}

		if ([] === $rows) {
			return;
		}

		$lastType = $message->lastObjectType;
		$lastId = $message->lastObjectId;
		foreach ($rows as $row) {
			$objectType = (string) ($row['object_type'] ?? '');
			$objectId = $row['object_id'] ?? null;
			if ('' === $objectType || null === $objectId) {
				continue;
			}
			$lastType = $objectType;
			$lastId = $objectId;
			$this->messageBus->dispatch(new EmbedSearchObject(
				$message->indexSlug,
				$objectType,
				$objectId,
				$message->force,
			));
		}

		if (count($rows) === $batchSize) {
			$this->messageBus->dispatch(new BackfillSearchEmbeddings(
				$message->indexSlug,
				$lastId,
				$batchSize,
				$message->force,
				$lastType,
			));
		}
	}
}
