<?php

declare(strict_types=1);

namespace iikiti\Extension\DesignTokens\Command;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\Extension\DesignTokens\Service\DesignTokenManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Post-deploy CLI command to pre-compile content-hashed design token CSS
 * assets under `public/build/design-tokens/` for all active sites.
 */
#[AsCommand(
	name: 'iikiti:design-tokens:compile',
	description: 'Compile content-hashed design token CSS assets for active sites',
)]
final class CompileDesignTokensCommand extends Command
{
	public function __construct(
		private readonly DesignTokenManager $manager,
		private readonly SiteRepository $sites,
		private readonly AuditRecorder $audit,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->addOption('site', null, InputOption::VALUE_OPTIONAL, 'Restrict compilation to a single site domain');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$siteOption = $input->getOption('site');
		$targetSite = null;

		if (is_string($siteOption) && '' !== trim($siteOption)) {
			$domain = strtolower(trim($siteOption));
			$found = $this->sites->findOneByProperty(Site::DOMAIN_PROPERTY_KEY, $domain);
			if (!$found instanceof Site) {
				$io->error(sprintf('Site with domain "%s" not found.', $domain));

				return Command::FAILURE;
			}
			$targetSite = $found;
		}

		$compiledIds = $this->manager->recompileAll($targetSite);

		$this->audit->record(
			action: 'design_tokens_recompiled',
			summary: sprintf('CLI recompiled design tokens for %d site(s).', count($compiledIds)),
			objectType: 'design_token_set',
			objectId: 0,
			siteId: null !== $targetSite ? (int) ($targetSite->getId() ?? 0) : 0,
			actorType: 'system',
		);

		$io->success(sprintf('Compiled design token stylesheets for %d site(s).', count($compiledIds)));

		return Command::SUCCESS;
	}
}
