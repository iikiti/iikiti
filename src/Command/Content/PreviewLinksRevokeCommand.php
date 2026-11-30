<?php

declare(strict_types=1);

namespace iikiti\CMS\Command\Content;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Preview\PreviewLinkManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:content:preview-links:revoke',
	description: 'Revoke one preview link by tokenId, or all preview links for a target (--all <type> <id>).',
)]
final class PreviewLinksRevokeCommand extends Command
{
	public function __construct(
		private readonly PreviewLinkManager $manager,
		private readonly EntityManagerInterface $entityManager,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this
			->addArgument('target', InputArgument::REQUIRED, 'Token ID (or object type when --all is set)')
			->addArgument('id', InputArgument::OPTIONAL, 'Object ID (required when --all is set)')
			->addOption('all', null, InputOption::VALUE_NONE, 'Revoke all active preview links for <type> <id>')
			->addOption('as-user', null, InputOption::VALUE_REQUIRED, 'User ID for permission checks');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$user = ContentRevisionCommandSupport::requireUser($this->entityManager, $input->getOption('as-user'));
		$io = new SymfonyStyle($input, $output);
		$target = (string) $input->getArgument('target');

		if (true === $input->getOption('all')) {
			$id = $input->getArgument('id');
			if (!is_scalar($id) || !ctype_digit((string) $id) || (int) $id <= 0) {
				throw new \InvalidArgumentException('A positive integer <id> argument is required with --all.');
			}
			$count = $this->manager->revokeAll($target, (int) $id, $user);
			$io->success(sprintf('Revoked %d preview link(s) for %s#%d.', $count, $target, (int) $id));

			return Command::SUCCESS;
		}

		$this->manager->revoke($target, $user);
		$io->success(sprintf('Revoked preview link "%s".', $target));

		return Command::SUCCESS;
	}
}
