<?php

declare(strict_types=1);

namespace iikiti\Extension\SemanticSearch\Command;

use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Search\Repository\SearchIndexRepository;
use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfig;
use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfigResolver;
use iikiti\Extension\SemanticSearch\Service\VectorSchemaManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:search:embeddings:status',
	description: 'Display pgvector capability, semantic search provider configuration, and embedding coverage.',
)]
final class EmbeddingsStatusCommand extends Command
{
	public function __construct(
		private readonly SemanticSearchConfigResolver $configResolver,
		private readonly PluginActivationChecker $activationChecker,
		private readonly VectorSchemaManager $schemaManager,
		private readonly SearchIndexRepository $indexRepository,
	) {
		parent::__construct();
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$application = $this->configResolver->resolveApplication();
		$active = $this->activationChecker->isActiveForApplication(SemanticSearchConfig::PLUGIN_SLUG, $application);
		$config = $this->configResolver->resolveForApplication($application);
		$cap = $this->schemaManager->probeCapability();

		$io->title('Semantic Search (pgvector) Status');
		$io->definitionList(
			['Plugin Active' => $active ? 'Yes' : 'No (enable with iikiti:plugin:enable iikiti-semantic-search)'],
			['pgvector Available' => $cap->available ? ($cap->availableVersion ?? 'yes') : 'No'],
			['pgvector Installed' => $cap->installed ? ($cap->installedVersion ?? 'yes') : 'No'],
			['Embeddings Table Ready' => $cap->schemaReady ? 'Yes' : 'No'],
			['halfvec / iterative_scan' => sprintf('%s / %s', $cap->halfvecSupported ? 'yes' : 'no', $cap->iterativeScanSupported ? 'yes' : 'no')],
			['Provider' => $config->provider],
			['Endpoint' => $config->resolvedEndpoint()],
			['Model / Dimensions' => sprintf('%s (%d)', $config->model, $config->dimensions)],
			['Credentials Configured' => $config->isConfigured() ? 'Yes' : 'No'],
			['Vision Captioning' => $config->visionCaptioningEnabled ? 'Enabled (opt-in)' : 'Disabled'],
		);

		$io->note($cap->message);

		$rows = [];
		foreach ($this->indexRepository->findBy(['isEnabled' => true]) as $index) {
			$coverage = $this->schemaManager->getIndexCoverage($index->getSlug(), $config);
			$rows[] = [
				$index->getSlug(),
				$index->getEngine(),
				$coverage['indexedObjects'],
				$coverage['embeddedObjects'],
				$coverage['chunkCount'],
			];
		}

		if ([] !== $rows) {
			$io->table(['Index Slug', 'Engine', 'Lexical Rows', 'Embedded Objects', 'Chunks'], $rows);
		}

		return self::SUCCESS;
	}
}
