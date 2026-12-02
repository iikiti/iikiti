<?php

declare(strict_types=1);

namespace iikiti\Extension\DamEnrichment\Command;

use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\DamEnrichment\Ocr\LocalTesseractOcrExtractor;
use iikiti\Extension\DamEnrichment\Repository\DamEnrichmentProposalRepository;
use iikiti\Extension\DamEnrichment\Service\DamEnrichmentConfig;
use iikiti\Extension\DamEnrichment\Service\DamEnrichmentConfigResolver;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:dam-enrichment:status',
	description: 'Inspect AI DAM Enrichment plugin status, OCR binaries, provider configuration, and pending review queue.',
)]
final class DamEnrichmentStatusCommand extends Command
{
	public function __construct(
		private readonly DamEnrichmentConfigResolver $configResolver,
		private readonly PluginActivationChecker $activationChecker,
		private readonly LocalTesseractOcrExtractor $localOcrExtractor,
		private readonly DamEnrichmentProposalRepository $proposals,
	) {
		parent::__construct();
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$application = $this->configResolver->resolveApplication();
		$active = $this->activationChecker->isActiveForApplication(DamEnrichmentConfig::PLUGIN_SLUG, $application);
		$config = $this->configResolver->resolveForApplication($application);

		$io->title('AI DAM Enrichment Processor Status');
		$io->definitionList(
			['Plugin Active' => $active ? 'yes' : 'no'],
			['Enrichment Enabled' => $config->enabled ? 'yes' : 'no'],
			['Provider' => $config->provider],
			['Model' => $config->model],
			['Endpoint' => $config->resolvedEndpoint()],
			['Configured' => $config->isConfigured() ? 'yes' : 'no'],
			['Endpoint Allowed (SSRF)' => $config->isEndpointAllowed() ? 'yes' : 'no'],
			['OCR Mode' => $config->ocrMode],
			['tesseract binary' => $this->localOcrExtractor->isTesseractAvailable() ? 'available' : 'missing'],
			['pdftoppm binary' => $this->localOcrExtractor->isPdftoppmAvailable() ? 'available' : 'missing'],
			['Publish Gate' => $config->requireReviewBeforePublish ? 'enabled' : 'disabled'],
			['Pending Proposals' => (string) $this->proposals->countPending()],
		);

		return Command::SUCCESS;
	}
}
