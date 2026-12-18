<?php

declare(strict_types=1);

namespace iikiti\CMS\Command\Blueprint;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Repository\Object\UserRepository;
use iikiti\CMS\Transfer\Blueprint\SiteBlueprintProvisioner;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:site:create-from-blueprint',
	description: 'Create a new site provisioned from a curated starter site blueprint.',
)]
final class CreateSiteFromBlueprintCommand extends Command
{
	public function __construct(
		private readonly SiteBlueprintProvisioner $provisioner,
		private readonly EntityManagerInterface $entityManager,
		private readonly UserRepository $users,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->
			addArgument('blueprint', InputArgument::REQUIRED, 'Blueprint slug (e.g. blog, corporate, intranet, storefront, docs-portal).')->
			addArgument('name', InputArgument::REQUIRED, 'Display name for the new site.')->
			addArgument('domain', InputArgument::REQUIRED, 'Hostname/domain for the new site.')->
			addOption('creator', null, InputOption::VALUE_OPTIONAL, 'Creator user ID or username.')->
			addOption('no-plugins', null, InputOption::VALUE_NONE, 'Do not activate recommended plugins.')->
			addOption('plugin', null, InputOption::VALUE_OPTIONAL | InputOption::VALUE_IS_ARRAY, 'Specific plugin slug(s) to activate.');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$blueprint = (string) $input->getArgument('blueprint');
		$name = (string) $input->getArgument('name');
		$domain = (string) $input->getArgument('domain');
		$creatorOption = $input->getOption('creator');
		$noPlugins = (bool) $input->getOption('no-plugins');
		/** @var list<string> $explicitPlugins */
		$explicitPlugins = array_values(array_map('strval', (array) $input->getOption('plugin')));

		$actor = $this->resolveCreator(is_string($creatorOption) ? $creatorOption : null);
		if (!$actor instanceof User) {
			$io->error('Could not resolve a valid creator user. Pass --creator=<userId|username>.');

			return Command::FAILURE;
		}

		if ($noPlugins && [] !== $explicitPlugins) {
			$io->error('Cannot combine --no-plugins with --plugin.');

			return Command::FAILURE;
		}

		try {
			$result = $this->provisioner->provision(
				blueprintSlug: $blueprint,
				siteName: $name,
				domain: $domain,
				actor: $actor,
				pluginsToActivate: $noPlugins ? [] : ([] !== $explicitPlugins ? $explicitPlugins : null),
				activateRecommendedDefaults: !$noPlugins,
				actorType: 'system',
			);
		} catch (\Throwable $exception) {
			$io->error($exception->getMessage());

			return Command::FAILURE;
		}

		$io->success(sprintf('Created site #%d "%s" (%s) from blueprint "%s".', $result->siteId, $result->siteName, $result->domain, $result->blueprintSlug));

		$countRows = [];
		foreach ($result->importedCounts as $type => $count) {
			$countRows[] = [$type, (string) $count];
		}
		if ([] !== $countRows) {
			$io->section('Imported Content');
			$io->table(['Type', 'Count'], $countRows);
		}

		if ([] !== $result->activatedPlugins) {
			$io->section('Activated Plugins');
			$io->listing($result->activatedPlugins);
		}
		if ([] !== $result->skippedPlugins) {
			$io->section('Skipped Plugins');
			$io->table(
				['Slug', 'Reason'],
				array_map(static fn (array $item): array => [$item['slug'], $item['reason']], $result->skippedPlugins),
			);
		}

		$io->note(sprintf('Front-End Editor Onboarding Tour URL: %s', $result->editorUrl));

		return Command::SUCCESS;
	}

	private function resolveCreator(?string $creatorOption): ?User
	{
		if (null !== $creatorOption && '' !== trim($creatorOption)) {
			$trimmed = trim($creatorOption);
			if (ctype_digit($trimmed)) {
				$byId = $this->entityManager->find(User::class, (int) $trimmed);

				return $byId instanceof User ? $byId : null;
			}

			return $this->users->loadUserByUsername($trimmed);
		}

		$all = $this->users->findBy([], ['id' => 'ASC'], 1);

		return $all[0] ?? null;
	}
}
