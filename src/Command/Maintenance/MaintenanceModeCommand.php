<?php

declare(strict_types=1);

namespace iikiti\CMS\Command\Maintenance;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Maintenance\Mode\MaintenanceMode;
use iikiti\CMS\Maintenance\Mode\MaintenancePolicy;
use iikiti\CMS\Maintenance\Mode\MaintenanceStateStore;
use iikiti\CMS\Repository\Object\SiteRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(
	name: 'iikiti:maintenance:mode',
	description: 'Inspect or configure global or per-site Maintenance / Read-Only Mode.',
)]
final class MaintenanceModeCommand extends Command
{
	public function __construct(
		private readonly MaintenanceStateStore $store,
		private readonly SiteRepository $sites,
		private readonly ?AuditRecorder $auditRecorder = null,
		#[Autowire('%kernel.environment%')]
		private readonly string $environment = 'prod',
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void
	{
		$this
			->addOption('status', null, InputOption::VALUE_NONE, 'Display current maintenance/read-only mode status.')
			->addOption('site', null, InputOption::VALUE_REQUIRED, 'Target Site ID (omit for global Application scope).')
			->addOption('mode', null, InputOption::VALUE_REQUIRED, 'Target mode: normal, read_only, or maintenance.')
			->addOption('title', null, InputOption::VALUE_REQUIRED, 'Custom 503 page title.')
			->addOption('message', null, InputOption::VALUE_REQUIRED, 'Custom 503 page message.')
			->addOption('retry-after', null, InputOption::VALUE_REQUIRED, 'Retry-After seconds (0..604800).')
			->addOption('estimated-end', null, InputOption::VALUE_REQUIRED, 'Estimated end time (ISO-8601, e.g. 2026-12-12T18:00:00Z).')
			->addOption('allow-cidr', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Allowlisted IP or CIDR (repeatable).')
			->addOption('bypass-admins', null, InputOption::VALUE_REQUIRED, 'Whether admins bypass maintenance mode (true/false).');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$siteOpt = $input->getOption('site');
		$site = null;
		if (\is_string($siteOpt) && '' !== trim($siteOpt)) {
			if (!ctype_digit(trim($siteOpt))) {
				$io->error('Option --site must be a numeric Site ID.');

				return Command::INVALID;
			}
			$site = $this->sites->find((int) trim($siteOpt));
			if (null === $site) {
				$io->error(sprintf('Site #%s not found.', trim($siteOpt)));

				return Command::FAILURE;
			}
		}

		$modeOpt = $input->getOption('mode');
		$hasMutationFlags = null !== $input->getOption('title') ||
			null !== $input->getOption('message') ||
			null !== $input->getOption('retry-after') ||
			null !== $input->getOption('estimated-end') ||
			(\is_array($input->getOption('allow-cidr')) && [] !== $input->getOption('allow-cidr')) ||
			null !== $input->getOption('bypass-admins');

		if (null === $modeOpt && $hasMutationFlags) {
			$io->error('You must specify --mode when passing mutation options (--title, --message, --retry-after, --estimated-end, --allow-cidr, --bypass-admins).');

			return Command::INVALID;
		}

		if (true === $input->getOption('status') || null === $modeOpt) {
			$policy = null !== $site ? $this->store->getSitePolicy($site) : $this->store->getGlobalPolicy();
			$siteDomain = null !== $site ? (string) ($site->getProperties()->get('domain')?->getValue() ?? '#'.$site->getId()) : '';
			$scopeLabel = null !== $site ? sprintf('Site #%s (%s)', (string) $site->getId(), $siteDomain) : 'Global (Application)';
			$io->title('Maintenance Mode Status — '.$scopeLabel);
			$io->definitionList(
				['Mode' => $policy->mode->value],
				['Title' => $policy->effectiveTitle()],
				['Message' => $policy->effectiveMessage()],
				['Retry-After (s)' => (string) $policy->retryAfterSeconds],
				['Estimated End' => $policy->estimatedEndAt?->format(\DateTimeInterface::ATOM) ?? '(none)'],
				['Bypass Admins' => $policy->bypassAdmins ? 'yes' : 'no'],
				['Allowlisted CIDRs' => [] === $policy->allowlistedCidrs ? '(none)' : implode(', ', $policy->allowlistedCidrs)],
			);

			return Command::SUCCESS;
		}

		$current = null !== $site ? $this->store->getSitePolicy($site) : $this->store->getGlobalPolicy();
		$payload = $current->toArray();
		$payload['mode'] = (string) $modeOpt;

		if (null !== $input->getOption('title')) {
			$payload['title'] = (string) $input->getOption('title');
		}
		if (null !== $input->getOption('message')) {
			$payload['message'] = (string) $input->getOption('message');
		}
		if (null !== $input->getOption('retry-after')) {
			$payload['retryAfterSeconds'] = (string) $input->getOption('retry-after');
		}
		if (null !== $input->getOption('estimated-end')) {
			$payload['estimatedEndAt'] = (string) $input->getOption('estimated-end');
		}
		$allowCidrs = $input->getOption('allow-cidr');
		if (\is_array($allowCidrs) && [] !== $allowCidrs) {
			$payload['allowlistedCidrs'] = array_values(array_map('strval', $allowCidrs));
		}
		if (null !== $input->getOption('bypass-admins')) {
			$parsed = filter_var($input->getOption('bypass-admins'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
			if (null === $parsed) {
				$io->error('Option --bypass-admins must be true or false.');

				return Command::INVALID;
			}
			$payload['bypassAdmins'] = $parsed;
		}

		try {
			$policy = MaintenancePolicy::fromInput($payload, 'prod' === $this->environment);
		} catch (\InvalidArgumentException $exception) {
			$io->error($exception->getMessage());

			return Command::INVALID;
		}

		if (null !== $site) {
			$this->store->saveSitePolicy($site, $policy);
			$siteDomain = (string) ($site->getProperties()->get('domain')?->getValue() ?? '#'.$site->getId());
			$this->auditRecorder?->record(
				sprintf('Updated maintenance mode for site #%s to %s via CLI', (string) $site->getId(), $policy->mode->value),
				'maintenance_mode_updated',
				'site',
				$site->getId(),
				beforeState: $current->toArray(),
				afterState: $policy->toArray(),
				siteId: null !== $site->getId() ? (int) $site->getId() : null,
				actorType: 'system',
			);
			$io->success(sprintf('Site #%s (%s) maintenance mode set to "%s".', (string) $site->getId(), $siteDomain, $policy->mode->value));
		} else {
			$app = $this->store->saveGlobalPolicy($policy);
			$this->auditRecorder?->record(
				sprintf('Updated global maintenance mode to %s via CLI', $policy->mode->value),
				'maintenance_mode_updated',
				'application',
				$app->getId(),
				beforeState: $current->toArray(),
				afterState: $policy->toArray(),
				siteId: 0,
				actorType: 'system',
			);
			$io->success(sprintf('Global maintenance mode set to "%s".', $policy->mode->value));
		}

		return Command::SUCCESS;
	}
}
