<?php

declare(strict_types=1);

namespace iikiti\CMS\Command\Transfer;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Backup\BackupCrypto;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Transfer\Extraction\SiteAdoptionService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:site:adopt',
	description: 'Adopt a signed, encrypted site extraction bundle onto a fresh standalone install.',
)]
final class SiteAdoptCommand extends Command
{
	public function __construct(
		private readonly SiteAdoptionService $adoptionService,
		private readonly ?Connection $connection = null,
		private readonly ?DatabaseTableNameResolver $tableNames = null,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->
			addArgument('bundle', InputArgument::OPTIONAL, 'Path to the extraction bundle file.')->
			addOption('init-key', null, InputOption::VALUE_NONE, 'Generate a recipient X25519 keypair once and exit.')->
			addOption('source-key', null, InputOption::VALUE_REQUIRED, 'Expected source instance Ed25519 signing public key (base64).')->
			addOption('skip-plugin', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Allow skipping specific missing plugin slug(s).');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);

		if ((bool) $input->getOption('init-key')) {
			$keys = BackupCrypto::generateKeys();
			$io->warning('Store RECIPIENT_PRIVATE_KEY securely until adoption completes. Never commit keys to Git.');
			$output->writeln('RECIPIENT_PUBLIC_KEY='.$keys['encryptionPublic']);
			$output->writeln('RECIPIENT_PRIVATE_KEY='.$keys['encryptionPrivate']);

			return Command::SUCCESS;
		}

		$bundle = $input->getArgument('bundle');
		$sourceKey = $input->getOption('source-key');
		if (!is_string($bundle) || '' === trim($bundle)) {
			$io->error('Provide a bundle path or pass --init-key.');

			return Command::FAILURE;
		}
		if (!is_string($sourceKey) || '' === trim($sourceKey)) {
			$io->error('--source-key is required to authenticate the extraction bundle signature.');

			return Command::FAILURE;
		}

		$recipientPub = $this->readEnv('RECIPIENT_PUBLIC_KEY');
		$recipientPriv = $this->readEnv('RECIPIENT_PRIVATE_KEY');
		if ('' === $recipientPub || '' === $recipientPriv) {
			$io->error('RECIPIENT_PUBLIC_KEY and RECIPIENT_PRIVATE_KEY environment variables are required.');

			return Command::FAILURE;
		}

		$existingSites = 0;
		$existingContent = 0;
		if (null !== $this->connection && null !== $this->tableNames) {
			$existingSites = (int) $this->connection->fetchOne(
				'SELECT COUNT(*) FROM '.$this->tableNames->resolve('object_lookup').' WHERE type = :type',
				['type' => 'site'],
			);
			$existingContent = (int) $this->connection->fetchOne(
				'SELECT COUNT(*) FROM '.$this->tableNames->resolve('object_lookup').' WHERE type IN (\'page\', \'customcontententry\')',
			);
		}

		/** @var list<string> $skipPlugins */
		$skipPlugins = array_values(array_filter((array) $input->getOption('skip-plugin'), 'is_string'));

		try {
			$report = $this->adoptionService->openAndValidate(
				bundlePath: $bundle,
				sourceSigningPublicKey: $sourceKey,
				recipientPublicKey: $recipientPub,
				recipientPrivateKey: $recipientPriv,
				existingSiteCount: $existingSites,
				existingContentCount: $existingContent,
				installedPlugins: [],
				skipPlugins: $skipPlugins,
			);
		} catch (\Throwable $e) {
			$io->error('Site adoption rejected: '.$e->getMessage());

			return Command::FAILURE;
		}

		$io->success(sprintf(
			'Verified bundle for site "%s": %d record(s), %d global dep(s), %d user(s) requiring MFA re-enrollment.',
			$report['siteUuid'],
			$report['recordCount'],
			$report['globalDependencyCount'],
			count($report['usersRequiringMfaReenrollment']),
		));

		return Command::SUCCESS;
	}

	private function readEnv(string $name): string
	{
		$val = $_ENV[$name] ?? getenv($name);

		return is_string($val) ? $val : '';
	}
}
