<?php

declare(strict_types=1);

namespace iikiti\CMS\Command\Content;

use iikiti\CMS\Entity\Object\StaticExportTarget;
use iikiti\CMS\Repository\Object\StaticExportTargetRepository;
use iikiti\CMS\Web\StaticExport\JamstackDeployHookDispatcher;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
	name: 'iikiti:export:deploy-hook',
	description: 'Triggers a configured JAMstack deploy hook target for a site.',
)]
final class StaticExportDeployHookCommand extends Command
{
	public function __construct(
		private readonly StaticExportTargetRepository $targets,
		private readonly JamstackDeployHookDispatcher $dispatcher,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->addArgument('siteId', InputArgument::REQUIRED, 'Numeric site ID')->
			addArgument('targetId', InputArgument::REQUIRED, 'Numeric StaticExportTarget ID')->
			addOption('paths', null, InputOption::VALUE_REQUIRED, 'Comma-separated affected paths');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$siteId = (int) $input->getArgument('siteId');
		$targetId = (int) $input->getArgument('targetId');
		$target = $this->targets->find($targetId, options: ['filterBySite' => false]);
		if (!$target instanceof StaticExportTarget || (string) $target->getSiteId() !== (string) $siteId) {
			$output->writeln(sprintf('<error>Static export target %d not found for site %d.</error>', $targetId, $siteId));

			return Command::FAILURE;
		}

		$rawPaths = $input->getOption('paths');
		$paths = is_string($rawPaths) && '' !== trim($rawPaths) ?
			array_values(array_filter(array_map('trim', explode(',', $rawPaths)), static fn (string $p): bool => '' !== $p)) :
			[];

		try {
			$result = $this->dispatcher->dispatch($target, $siteId, $paths, $target->getLocales());
		} catch (\Throwable $exception) {
			$output->writeln(sprintf('<error>%s</error>', $exception->getMessage()));

			return Command::FAILURE;
		}

		$output->writeln(sprintf('Deploy hook triggered (%s): HTTP %d', $result['provider'], $result['status']));

		return Command::SUCCESS;
	}
}
