<?php

declare(strict_types=1);

namespace iikiti\CMS\Command\Config;

use iikiti\CMS\Transfer\Config\ConfigCodecRegistry;
use iikiti\CMS\Transfer\Config\ConfigManifestRepository;
use iikiti\CMS\Transfer\Config\SecretSanitizer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Offline validation of GitOps YAML manifests (no DB access required).
 */
#[AsCommand(
	name: 'iikiti:config:validate',
	description: 'Validate GitOps YAML manifests offline (schema, secrets, cross-references).',
)]
final class ConfigValidateCommand extends Command
{
	public function __construct(
		private readonly ConfigManifestRepository $repository,
		private readonly ConfigCodecRegistry $codecs,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->addOption('dir', null, InputOption::VALUE_REQUIRED, 'Manifest directory.', ConfigManifestRepository::DEFAULT_DIR);
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$dir = (string) $input->getOption('dir');

		try {
			$loaded = $this->repository->load($dir);
		} catch (\Throwable $e) {
			$io->error('Manifest load failed: '.$e->getMessage());

			return Command::FAILURE;
		}

		$violations = [];
		$seen = [];

		foreach ($loaded['items'] as $item) {
			if (isset($seen[$item->compositeKey()])) {
				$violations[] = sprintf('Duplicate config item "%s".', $item->compositeKey());
			}
			$seen[$item->compositeKey()] = true;

			try {
				SecretSanitizer::assertNoRawSecrets($item->payload);
			} catch (\LogicException $e) {
				$violations[] = sprintf('%s: %s', $item->compositeKey(), $e->getMessage());
			}

			$codec = $this->codecs->get($item->type);
			if (null === $codec) {
				$violations[] = sprintf('%s: unknown config codec type "%s".', $item->compositeKey(), $item->type);
				continue;
			}
			if (!$codec->isGitOpsEligible()) {
				$violations[] = sprintf('%s: type "%s" is not eligible for GitOps manifests.', $item->compositeKey(), $item->type);
				continue;
			}
			foreach ($codec->validate($item) as $message) {
				$violations[] = sprintf('%s: %s', $item->compositeKey(), $message);
			}
		}

		if ([] !== $violations) {
			foreach ($violations as $violation) {
				$io->error($violation);
			}

			return Command::FAILURE;
		}

		$io->success(sprintf('Validated %d GitOps config manifest(s).', count($loaded['items'])));

		return Command::SUCCESS;
	}
}
