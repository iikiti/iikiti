<?php

declare(strict_types=1);

namespace iikiti\Extension\SemanticSearch\Command;

use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfigResolver;
use iikiti\Extension\SemanticSearch\Service\VectorSchemaManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:search:embeddings:init',
	description: 'Enable pgvector extension (when available) and create the search_embeddings table and HNSW index.',
)]
final class EmbeddingsInitCommand extends Command
{
	public function __construct(
		private readonly SemanticSearchConfigResolver $configResolver,
		private readonly VectorSchemaManager $schemaManager,
	) {
		parent::__construct();
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$config = $this->configResolver->resolve();
		$status = $this->schemaManager->ensureSchema($config);

		if (!$status->available) {
			$io->warning($status->message);

			return self::FAILURE;
		}

		if (!$status->schemaReady) {
			$io->error($status->message);

			return self::FAILURE;
		}

		$io->success($status->message);

		return self::SUCCESS;
	}
}
