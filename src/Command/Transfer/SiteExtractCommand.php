<?php

declare(strict_types=1);

namespace iikiti\CMS\Command\Transfer;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Transfer\Extraction\SiteExtractionService;
use iikiti\CMS\Transfer\SiteTransferCatalog;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:site:extract',
	description: 'Extract an individual site into a signed, encrypted standalone application bundle.',
)]
final class SiteExtractCommand extends Command
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly SiteTransferCatalog $catalog,
		private readonly SiteExtractionService $extractor,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->
			addArgument('siteId', InputArgument::REQUIRED, 'Numeric site ID to extract.')->
			addOption('out', null, InputOption::VALUE_REQUIRED, 'Output bundle file path.')->
			addOption('recipient-key', null, InputOption::VALUE_REQUIRED, 'Recipient X25519 public key (base64).');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$siteIdRaw = (string) $input->getArgument('siteId');
		$out = (string) $input->getOption('out');
		$recipientKey = (string) $input->getOption('recipient-key');
		$envSigningKey = $_ENV['INSTANCE_SIGNING_KEY'] ?? getenv('INSTANCE_SIGNING_KEY');
		$signingKey = is_string($envSigningKey) ? $envSigningKey : '';

		if (!ctype_digit($siteIdRaw) || '' === trim($out) || '' === trim($recipientKey)) {
			$io->error('siteId, --out, and --recipient-key are required.');

			return Command::FAILURE;
		}
		if ('' === $signingKey) {
			$io->error('INSTANCE_SIGNING_KEY must be set to sign the extraction bundle.');

			return Command::FAILURE;
		}

		$site = $this->entityManager->find(Site::class, (int) $siteIdRaw);
		if (!$site instanceof Site) {
			$io->error(sprintf('Site #%s not found.', $siteIdRaw));

			return Command::FAILURE;
		}

		$types = array_keys($this->catalog->getSupportedTypes());
		$records = [];
		foreach ($this->catalog->records((int) $siteIdRaw, $types, []) as $record) {
			$records[] = $record;
		}

		try {
			$summary = $this->extractor->extractToFile(
				outputPath: $out,
				recipientPublicKey: $recipientKey,
				instanceSigningKey: $signingKey,
				schemaVersion: '20261227',
				site: ['id' => (int) $siteIdRaw, 'uuid' => $site->getUuid()],
				records: $records,
				globalDependencies: [],
				rawUsers: [],
				enabledPlugins: [],
			);
		} catch (\Throwable $e) {
			$io->error('Extraction failed: '.$e->getMessage());

			return Command::FAILURE;
		}

		$io->success(sprintf('Extracted %d record(s) to %s.', $summary['recordCount'], $summary['bundlePath']));

		return Command::SUCCESS;
	}
}
