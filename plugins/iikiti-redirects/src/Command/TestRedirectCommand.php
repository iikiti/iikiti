<?php

declare(strict_types=1);

namespace iikiti\Extension\Redirects\Command;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\Extension\Redirects\Service\RedirectManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:redirects:test',
	description: 'Tests a URL path against a site\'s compiled redirect rules.',
)]
final class TestRedirectCommand extends Command
{
	public function __construct(
		private readonly SiteRepository $sites,
		private readonly RedirectManager $redirectManager,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void
	{
		$this->
			addArgument('site', InputArgument::REQUIRED, 'Site ID')->
			addArgument('path', InputArgument::REQUIRED, 'URL path to test (e.g. /old-page)')->
			addOption('query', null, InputOption::VALUE_OPTIONAL, 'Optional query string without leading ?');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$siteId = (int) $input->getArgument('site');
		$path = (string) $input->getArgument('path');
		$query = $input->getOption('query');

		$site = $this->sites->find($siteId, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$site instanceof Site) {
			$io->error(sprintf('Site #%d not found.', $siteId));

			return Command::FAILURE;
		}

		$result = $this->redirectManager->testUrl($site, $path, is_string($query) ? $query : null);
		if (!$result['matched']) {
			$io->note(sprintf('No redirect matched "%s" (normalized: %s, shadowsLivePage: %s).', $path, $result['normalizedPath'] ?? 'n/a', $result['shadowsLivePage'] ? 'yes' : 'no'));

			return Command::SUCCESS;
		}

		if ('controller' === $result['actionType']) {
			$io->success(sprintf(
				'Matched rule #%d (%s) -> Controller route "%s" (%s) (shadowsLivePage: %s)',
				(int) $result['ruleId'],
				(string) $result['matchType'],
				$result['targetRoute'] ?? '',
				$result['resolvedController'] ?? 'unresolved',
				$result['shadowsLivePage'] ? 'yes' : 'no',
			));

			return Command::SUCCESS;
		}

		$io->success(sprintf(
			'Matched rule #%d (%s) -> HTTP %d %s (shadowsLivePage: %s)',
			(int) $result['ruleId'],
			(string) $result['matchType'],
			(int) $result['statusCode'],
			$result['location'] ?? '[410 Gone]',
			$result['shadowsLivePage'] ? 'yes' : 'no',
		));

		return Command::SUCCESS;
	}
}
