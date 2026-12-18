<?php

declare(strict_types=1);

namespace iikiti\Extension\Importers\Command;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Batch\BatchAccessPolicy;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Repository\Object\UserRepository;
use iikiti\Extension\Importers\Driver\ImporterDriverRegistry;
use iikiti\Extension\Importers\Dto\ImportMapping;
use iikiti\Extension\Importers\Dto\ImportOptions;
use iikiti\Extension\Importers\Dto\ImportSource;
use iikiti\Extension\Importers\Entity\ImportRun;
use iikiti\Extension\Importers\ImportersBundle;
use iikiti\Extension\Importers\Service\ImportCredentialVault;
use iikiti\Extension\Importers\Service\ImportExecutionService;
use iikiti\Extension\Importers\Service\ImportPreviewService;
use iikiti\Extension\Importers\Service\ImportStagingService;
use iikiti\Extension\Importers\Service\ImportUrlValidator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:import:run',
	description: 'Stage, preview (--dry-run), or enqueue a CMS migration import run.',
)]
final class ImportRunCommand extends Command
{
	public function __construct(
		private readonly ImporterDriverRegistry $drivers,
		private readonly SiteRepository $sites,
		private readonly UserRepository $users,
		private readonly ImportStagingService $staging,
		private readonly ImportCredentialVault $credentials,
		private readonly ImportUrlValidator $urlValidator,
		private readonly ImportPreviewService $previewService,
		private readonly ImportExecutionService $executionService,
		private readonly EntityManagerInterface $entityManager,
		private readonly PluginActivationChecker $activationChecker,
		private readonly BatchAccessPolicy $accessPolicy,
		private readonly ?AuditRecorder $auditRecorder = null,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void
	{
		$this
			->addArgument('driver', InputArgument::REQUIRED, 'Importer driver key (e.g. wordpress_wxr, drupal, markdown, csv)')
			->addOption('site', null, InputOption::VALUE_REQUIRED, 'Target site ID')
			->addOption('actor', null, InputOption::VALUE_REQUIRED, 'Acting administrator user ID or username (required)')
			->addOption('source', null, InputOption::VALUE_REQUIRED, 'Source file path or HTTPS remote URL')
			->addOption('endpoint', null, InputOption::VALUE_REQUIRED, 'Drupal JSON:API endpoint path', '/jsonapi/node/article')
			->addOption('mapping', null, InputOption::VALUE_REQUIRED, 'Path to JSON mapping configuration file')
			->addOption('dry-run', null, InputOption::VALUE_NONE, 'Run preview without writing any CMS content')
			->addOption('body-mode', null, InputOption::VALUE_REQUIRED, 'blocks|single_text', ImportOptions::BODY_MODE_BLOCKS)
			->addOption('download-media', null, InputOption::VALUE_NONE, 'Allow SSRF-safe remote HTTPS media downloads')
			->addOption('create-redirects', null, InputOption::VALUE_NONE, 'Generate 301 redirects for legacy URLs')
			->addOption('conflict', null, InputOption::VALUE_REQUIRED, 'create|upsert', ImportOptions::CONFLICT_UPSERT)
			->addOption('auth-bearer-env', null, InputOption::VALUE_REQUIRED, 'Environment variable name holding Bearer token for remote pulls');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$driverKey = (string) $input->getArgument('driver');
		$siteId = (int) $input->getOption('site');
		$actorRef = trim((string) ($input->getOption('actor') ?? ''));
		$sourceRef = trim((string) ($input->getOption('source') ?? ''));

		if (!$this->drivers->has($driverKey)) {
			$io->error(sprintf('Unknown driver "%s". Run iikiti:import:drivers to list available drivers.', $driverKey));

			return Command::FAILURE;
		}
		if ($siteId <= 0) {
			$io->error('A positive --site=<id> is required.');

			return Command::FAILURE;
		}
		if ('' === $actorRef) {
			$io->error('--actor=<userId|username> is required so batch items run with an explicit administrator identity.');

			return Command::FAILURE;
		}
		if ('' === $sourceRef) {
			$io->error('--source=<path-or-url> is required.');

			return Command::FAILURE;
		}

		$site = $this->sites->find($siteId, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$site instanceof Site) {
			$io->error(sprintf('Site #%d not found.', $siteId));

			return Command::FAILURE;
		}
		if (!$this->activationChecker->isActiveForSite(ImportersBundle::PLUGIN_SLUG, $site)) {
			$io->error(sprintf('iikiti-importers plugin is not active for site #%d.', $siteId));

			return Command::FAILURE;
		}

		$actor = ctype_digit($actorRef) ?
			$this->users->find((int) $actorRef) :
			$this->users->loadUserByUsername($actorRef);
		if (!$actor instanceof User || null === $actor->getId()) {
			$io->error(sprintf('Acting user "%s" not found.', $actorRef));

			return Command::FAILURE;
		}
		if (User::ACCOUNT_STATUS_DEACTIVATED === $actor->getProperties()->get(User::ACCOUNT_STATUS_KEY)?->getValue()) {
			$io->error(sprintf('Acting user "%s" is deactivated.', $actorRef));

			return Command::FAILURE;
		}
		if (!$this->accessPolicy->canManageSite($actor, $siteId)) {
			$io->error(sprintf('Acting user "%s" is not authorized to manage site #%d.', $actorRef, $siteId));

			return Command::FAILURE;
		}

		$mappingArr = [];
		$mappingFile = $input->getOption('mapping');
		if (is_string($mappingFile) && '' !== $mappingFile) {
			if (!is_file($mappingFile)) {
				$io->error(sprintf('Mapping file "%s" not found.', $mappingFile));

				return Command::FAILURE;
			}
			$decoded = json_decode((string) file_get_contents($mappingFile), true, 512, JSON_THROW_ON_ERROR);
			if (is_array($decoded)) {
				$mappingArr = $decoded;
			}
		}

		$mapping = ImportMapping::fromArray($mappingArr);
		$options = ImportOptions::fromArray([
			'bodyMode' => (string) $input->getOption('body-mode'),
			'downloadRemoteMedia' => (bool) $input->getOption('download-media'),
			'createRedirects' => (bool) $input->getOption('create-redirects'),
			'conflictMode' => (string) $input->getOption('conflict'),
		]);

		$driver = $this->drivers->get($driverKey);
		$isRemote = str_starts_with($sourceRef, 'https://') || str_starts_with($sourceRef, 'http://');
		$inputMode = $isRemote ? 'remote_url' : 'upload';

		$authHeader = null;
		$envName = $input->getOption('auth-bearer-env');
		if (is_string($envName) && '' !== trim($envName)) {
			$token = getenv(trim($envName));
			if (false === $token || '' === trim($token)) {
				$io->error(sprintf('Environment variable "%s" is unset or empty.', $envName));

				return Command::FAILURE;
			}
			$authHeader = 'Bearer '.trim($token);
		}

		$runDir = $this->staging->createRunDir($siteId, bin2hex(random_bytes(8)));
		$runId = 0;
		try {
			if ($isRemote) {
				$validatedUrl = $this->urlValidator->assertValid($sourceRef);
				$endpoint = (string) $input->getOption('endpoint');
				$fingerprint = hash('sha256', $driverKey."\0".$validatedUrl."\0".$endpoint);
				$optionsConfig = array_merge($options->toArray(), [
					'remoteBaseUrl' => $validatedUrl,
					'remoteConfig' => ['endpoint' => $endpoint],
				]);
				$source = new ImportSource(
					inputMode: 'remote_url',
					stagingDir: $runDir,
					remoteBaseUrl: $validatedUrl,
					remoteConfig: ['endpoint' => $endpoint],
					authHeader: $authHeader,
				);
			} else {
				$staged = $this->staging->stageFile($runDir, $sourceRef, basename($sourceRef), $driver->getAcceptedExtensions());
				$fingerprint = $staged['fingerprint'];
				$optionsConfig = $options->toArray();
				$source = new ImportSource(
					inputMode: 'upload',
					stagingDir: $runDir,
					primaryFilePath: $staged['primaryFilePath'],
					extractedDir: $staged['extractedDir'],
				);
			}

			if ((bool) $input->getOption('dry-run')) {
				$preview = $this->previewService->preview($driverKey, $source, $mapping, $options, $site);
				$encoded = json_encode($preview, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
				$io->writeln(false !== $encoded ? $encoded : '{}');
				$this->staging->cleanupRunDir($runDir);

				return Command::SUCCESS;
			}

			$run = new ImportRun(
				siteId: $siteId,
				driver: $driverKey,
				inputMode: $inputMode,
				sourceLabel: $isRemote ? $sourceRef : basename($sourceRef),
				sourceFingerprint: $fingerprint,
				createdByUserId: (int) $actor->getId(),
			);
			$run->setStagingDir($runDir);
			$run->setMappingConfig($mapping->toArray());
			$run->setOptionsConfig($optionsConfig);

			$this->entityManager->persist($run);
			$this->entityManager->flush();

			$runId = $run->getId() ?? 0;
			if (null !== $authHeader && $runId > 0) {
				$this->credentials->store($siteId, $runId, $authHeader);
			}

			$this->auditRecorder?->record(
				sprintf('Staged CLI import run #%d (%s)', $runId, $driverKey),
				'import_run_staged',
				'import_run',
				$runId,
				actorType: 'system',
				siteId: $siteId,
			);

			$result = $this->executionService->execute($run, $actor, 'system');
			$io->success(sprintf(
				'Import run #%d queued (batchJobId=%s, total=%d, status=%s).',
				$result['runId'],
				(string) ($result['batchJobId'] ?? 'none'),
				$result['total'],
				$result['status'],
			));

			return Command::SUCCESS;
		} catch (\Throwable $e) {
			if ($runId > 0) {
				$this->credentials->delete($runId);
			}
			$this->staging->cleanupRunDir($runDir);
			$io->error($e->getMessage());

			return Command::FAILURE;
		}
	}
}
