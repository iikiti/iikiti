<?php

declare(strict_types=1);

namespace iikiti\CMS\Command\Plugin;

use iikiti\CMS\Plugin\External\ExternalPluginWarning;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:plugin:update',
	description: 'Check for and apply plugin updates.',
)]
class UpdateCommand extends AbstractPluginCommand
{
	protected function configure(): void
	{
		$this->
			addArgument('slug', InputArgument::OPTIONAL, 'Update a single plugin (defaults to all installed plugins).')->
			addOption('plugin-version', null, InputOption::VALUE_REQUIRED, 'Force a specific target version.')->
			addOption('store', null, InputOption::VALUE_REQUIRED, 'Override the store URL (non-production only).')->
			addOption('force-conflicts', null, InputOption::VALUE_NONE, 'Update despite declared plugin action conflicts; records an audit event.')->
			addOption('dry-run', null, InputOption::VALUE_NONE, 'Only report available updates.')->
			addOption('accept-unverified-risk', null, InputOption::VALUE_NONE, 'Acknowledge the unmonitored external plugin security warning when updating external plugins.');
		$this->configureSiteHostOption();
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$slug = $input->getArgument('slug');
		$forcedVersion = $input->getOption('plugin-version');
		$storeUrl = $input->getOption('store');
		$dryRun = (bool) $input->getOption('dry-run');
		$forceConflicts = (bool) $input->getOption('force-conflicts');

		if (null === $slug && null !== $forcedVersion) {
			$io->error('The --plugin-version option requires a single plugin slug to be specified.');

			return self::FAILURE;
		}
		try {
			$plugins = $this->collectionMembers($this->requestApi('GET', '/api/admin/plugins', siteHost: $this->siteHost($input)));
		} catch (\Throwable $exception) {
			$io->error($exception->getMessage());

			return self::FAILURE;
		}
		if (null !== $slug) {
			$plugins = array_values(array_filter($plugins, static fn (array $plugin): bool => ($plugin['slug'] ?? null) === $slug));
			if ([] === $plugins) {
				$io->error(sprintf('Plugin "%s" is not installed.', $slug));

				return self::FAILURE;
			}
		}

		if ([] === $plugins) {
			$io->warning('No plugins are installed.');

			return self::SUCCESS;
		}

		$updated = 0;
		foreach ($plugins as $plugin) {
			$candidateSlug = (string) ($plugin['slug'] ?? '');
			$currentVersion = (string) ($plugin['version'] ?? '');
			$isExternal = true === ($plugin['unmonitoredExternal'] ?? false);
			$externalProvider = is_array($plugin['externalSource'] ?? null) ? ($plugin['externalSource']['provider'] ?? null) : null;
			$acknowledgeWarning = false;

			if ('archive_upload' === $externalProvider) {
				$io->text(sprintf('%s: managed via manual ZIP archive upload (skipped).', $candidateSlug));
				continue;
			}

			if ($isExternal && !$dryRun) {
				if (null === $forcedVersion) {
					try {
						$checkRes = $this->requestApi('POST', '/api/admin/plugins/update', [
							'slug' => $candidateSlug,
							'version' => null,
							'storeUrl' => $storeUrl,
							'dryRun' => true,
							'forceConflicts' => $forceConflicts,
						], siteHost: $this->siteHost($input));
						$checkResult = is_array($checkRes['result'] ?? null) ? $checkRes['result'] : [];
						if (true !== ($checkResult['updateAvailable'] ?? false)) {
							$io->text(sprintf('%s: %s', $candidateSlug, $this->operationMessage($checkRes)));
							continue;
						}
					} catch (\Throwable $exception) {
						$io->error(sprintf('%s: %s', $candidateSlug, $exception->getMessage()));

						return self::FAILURE;
					}
				}

				$io->warning([ExternalPluginWarning::TITLE, ExternalPluginWarning::MESSAGE]);
				$acknowledgeWarning = (bool) $input->getOption('accept-unverified-risk');
				if (!$acknowledgeWarning) {
					if (!$input->isInteractive() || !$io->confirm(sprintf('Accept risks and update unmonitored external plugin "%s"?', $candidateSlug), false)) {
						$io->error(sprintf('Skipping "%s": --accept-unverified-risk or interactive confirmation is required.', $candidateSlug));

						return self::FAILURE;
					}
					$acknowledgeWarning = true;
				}
			}

			try {
				$payload = [
					'slug' => $candidateSlug,
					'version' => $forcedVersion,
					'storeUrl' => $storeUrl,
					'dryRun' => $dryRun,
					'forceConflicts' => $forceConflicts,
				];
				if ($isExternal && !$dryRun) {
					$previewRes = $this->requestApi('POST', '/api/admin/plugins/preview', [
						'slug' => $candidateSlug,
						'version' => $forcedVersion,
						'mode' => 'update',
					], siteHost: $this->siteHost($input));
					$previewResult = is_array($previewRes['result'] ?? null) ? $previewRes['result'] : [];
					$payload['expectedChecksum'] = $previewResult['expectedChecksum'] ?? null;
					$payload['acknowledgeSecurityWarning'] = $acknowledgeWarning;
				}
				$response = $this->requestApi('POST', '/api/admin/plugins/update', $payload, siteHost: $this->siteHost($input));
				$message = $this->operationMessage($response);
				$io->text($dryRun ? sprintf('%s: %s', $candidateSlug, $message) : $message);
				if (!$dryRun) {
					$this->renderCategoryWarnings($io, $response);
				}
				if (!$dryRun && is_array($response['result'] ?? null) && isset($response['result']['version'])) {
					++$updated;
				}
			} catch (\Throwable $exception) {
				$io->error(sprintf('%s: %s', $candidateSlug, $exception->getMessage()));

				return self::FAILURE;
			}
		}

		if (!$dryRun) {
			$io->success(sprintf('Updated %d plugin(s).', $updated));
		}

		return self::SUCCESS;
	}
}
