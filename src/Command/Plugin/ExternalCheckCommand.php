<?php

declare(strict_types=1);

namespace iikiti\CMS\Command\Plugin;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:plugin:external:check',
	description: 'Check tracked external plugins for available updates.',
)]
class ExternalCheckCommand extends AbstractPluginCommand
{
	protected function configure(): void
	{
		$this->addArgument('slug', InputArgument::OPTIONAL, 'Check a single external plugin slug (defaults to all).');
		$this->configureSiteHostOption();
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$slug = $input->getArgument('slug');

		try {
			if (is_string($slug) && '' !== trim($slug)) {
				$response = $this->requestApi('POST', '/api/admin/plugins/external/'.rawurlencode(trim($slug)).'/check-update', [], siteHost: $this->siteHost($input));
				$io->success($this->operationMessage($response));
				$result = is_array($response['result'] ?? null) ? $response['result'] : [];
				if (is_string($result['blockedMajorVersion'] ?? null) && '' !== $result['blockedMajorVersion']) {
					$io->note(sprintf('Major version %s is available but excluded by your version policy.', $result['blockedMajorVersion']));
				}

				return self::SUCCESS;
			}

			$response = $this->requestApi('POST', '/api/admin/plugins/external/check-updates', [], siteHost: $this->siteHost($input));
			$io->success($this->operationMessage($response));
			$results = is_array($response['results'] ?? null) ? $response['results'] : [];
			foreach ($results as $row) {
				if (!is_array($row)) {
					continue;
				}
				$rowSlug = (string) ($row['pluginSlug'] ?? '');
				if (true === ($row['hasUpdateAvailable'] ?? false)) {
					$io->text(sprintf('  - %s: update available -> %s (%s)', $rowSlug, (string) ($row['latestAvailableVersion'] ?? $row['latestAvailableCommitSha'] ?? ''), (string) ($row['latestAvailableRef'] ?? '')));
				} elseif (is_string($row['lastCheckError'] ?? null) && '' !== $row['lastCheckError']) {
					$io->warning(sprintf('  - %s: error: %s', $rowSlug, $row['lastCheckError']));
				} else {
					$io->text(sprintf('  - %s: up to date', $rowSlug));
				}
			}
		} catch (\Throwable $exception) {
			$io->error($exception->getMessage());

			return self::FAILURE;
		}

		return self::SUCCESS;
	}
}
