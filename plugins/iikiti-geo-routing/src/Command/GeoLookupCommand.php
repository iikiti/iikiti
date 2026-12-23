<?php

declare(strict_types=1);

namespace iikiti\Extension\GeoRouting\Command;

use iikiti\Extension\GeoRouting\Resolver\CompositeGeoResolver;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:geo:lookup',
	description: 'Resolve coarse country/region/continent information for an IP address.',
)]
final class GeoLookupCommand extends Command
{
	public function __construct(
		private readonly CompositeGeoResolver $resolver,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->addArgument('ip', InputArgument::REQUIRED, 'IPv4 or IPv6 address to look up');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$ip = $input->getArgument('ip');
		if (!is_string($ip) || false === filter_var($ip, FILTER_VALIDATE_IP)) {
			$io->error('Please provide a valid IPv4 or IPv6 address.');

			return Command::INVALID;
		}

		$geo = $this->resolver->resolveWithHeaders($ip, static fn (string $name): ?string => null, false, bypassActivationCheck: true);
		$io->definitionList(
			['IP' => $ip],
			['Country' => $geo->country ?? '(unknown)'],
			['Region' => $geo->region ?? '(unknown)'],
			['Region Key' => $geo->getRegionKey() ?? '(unknown)'],
			['Continent' => $geo->continent ?? '(unknown)'],
			['EU Member' => $geo->isEu ? 'yes' : 'no'],
			['Source' => $geo->source],
		);

		return Command::SUCCESS;
	}
}
