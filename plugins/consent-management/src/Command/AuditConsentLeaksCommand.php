<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Command;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\Site;
use iikiti\Extension\ConsentManagement\Auditor\ConsentLeakAuditorService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;

#[AsCommand(
	name: 'iikiti:consent:audit-leaks',
	description: 'Run the multi-layer Consent Leak Auditor (PHP static/HTTP + optional headless Playwright).',
)]
final class AuditConsentLeaksCommand extends Command
{
	public function __construct(
		private readonly ConsentLeakAuditorService $auditor,
		private readonly EntityManagerInterface $entityManager,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->
			addOption('site', null, InputOption::VALUE_REQUIRED, 'Site ID to scan', '1')->
			addOption('url', null, InputOption::VALUE_IS_ARRAY | InputOption::VALUE_REQUIRED, 'Relative or absolute URL(s) to scan', ['/'])->
			addOption('headless', null, InputOption::VALUE_NONE, 'Also run headless Playwright/Chromium live verification if installed')->
			addOption('fail-on', null, InputOption::VALUE_REQUIRED, 'Exit non-zero if findings meet severity (critical|high|medium|none)', 'high')->
			addOption('format', null, InputOption::VALUE_REQUIRED, 'Output format (table|json)', 'table');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$siteId = (int) $input->getOption('site');
		$site = $this->entityManager->getRepository(Site::class)->find($siteId);
		if (!$site instanceof Site) {
			$output->writeln(sprintf('<error>Site #%d not found.</error>', $siteId));

			return Command::FAILURE;
		}

		/** @var list<string> $urls */
		$urls = (array) $input->getOption('url');
		$result = $this->auditor->scanSite($site, $urls, ['eu_anon', 'us_ca_gpc'], 'system');

		if ('json' === $input->getOption('format')) {
			$output->writeln((string) json_encode($result, JSON_PRETTY_PRINT));
		} else {
			$counts = $result['scan']['summaryCounts'];
			$output->writeln(sprintf(
				'<info>Leak Audit Scan #%d:</info> critical=%d, high=%d, medium=%d, info=%d',
				(int) ($result['scan']['id'] ?? 0),
				(int) $counts['critical'],
				(int) $counts['high'],
				(int) $counts['medium'],
				(int) $counts['info'],
			));
			foreach ($result['findings'] as $f) {
				$output->writeln(sprintf('  [%s][%s] %s (%s)', strtoupper((string) $f['severity']), (string) $f['layer'], (string) $f['message'], (string) $f['identifier']));
			}
		}

		$headlessFailed = false;
		if (true === $input->getOption('headless')) {
			$script = dirname(__DIR__, 2).'/tools/headless-leak-audit.mjs';
			$rawDomain = $site->getProperties()->get('domain')?->getValue();
			$domain = is_string($rawDomain) && '' !== trim($rawDomain) ? trim($rawDomain) : 'localhost';
			$targetUrl = str_starts_with($urls[0] ?? '/', 'http') ? $urls[0] : 'https://'.$domain.($urls[0] ?? '/');
			$proc = new Process(['node', $script, $targetUrl]);
			$proc->setTimeout(60);
			$proc->run();
			if ('' !== trim($proc->getOutput())) {
				$output->writeln($proc->getOutput());
			}
			if ('' !== trim($proc->getErrorOutput())) {
				$output->writeln('<comment>'.trim($proc->getErrorOutput()).'</comment>');
			}
			if (!$proc->isSuccessful()) {
				$headlessFailed = true;
			}
		}

		$failOn = strtolower((string) $input->getOption('fail-on'));
		$counts = $result['scan']['summaryCounts'];
		$shouldFail = $headlessFailed || match ($failOn) {
			'critical' => $counts['critical'] > 0,
			'high' => ($counts['critical'] + $counts['high']) > 0,
			'medium' => ($counts['critical'] + $counts['high'] + $counts['medium']) > 0,
			default => false,
		};

		return $shouldFail ? Command::FAILURE : Command::SUCCESS;
	}
}
