<?php

declare(strict_types=1);

namespace iikiti\Extension\GeoRouting\Command;

use iikiti\Extension\GeoRouting\Resolver\GeoAppSettings;
use iikiti\Extension\GeoRouting\Resolver\MaxMindMmdbGeoProvider;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:geo:status',
	description: 'Show GeoIP resolver configuration and MaxMind GeoLite2 (.mmdb) database status.',
)]
final class GeoStatusCommand extends Command
{
	public function __construct(
		private readonly GeoAppSettings $appSettings,
		private readonly MaxMindMmdbGeoProvider $mmdbProvider,
	) {
		parent::__construct();
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$cfg = $this->appSettings->get();
		$status = $this->mmdbProvider->getDatabaseStatus();

		$io->title('GeoIP & Edge Geo-Routing Status');
		$io->definitionList(
			['Provider Order' => $cfg['providerOrder']],
			['Header Priority' => implode(', ', $cfg['headerPriority'])],
			['Trust Headers (env)' => $cfg['trustHeadersEnv'] ? 'yes' : 'no'],
			['MMDB Configured' => $status['configured'] ? 'yes' : 'no'],
			['MMDB Path' => $status['path'] ?? '(none)'],
			['MMDB Readable' => $status['readable'] ? 'yes' : 'no'],
			['MMDB Type' => $status['databaseType'] ?? '(n/a)'],
			['MMDB Build Epoch' => null !== $status['buildEpoch'] ? gmdate(\DateTimeInterface::ATOM, $status['buildEpoch']) : '(n/a)'],
			['MMDB IP Version' => null !== $status['ipVersion'] ? 'IPv'.$status['ipVersion'] : '(n/a)'],
			['MMDB Error' => $status['error'] ?? '(none)'],
		);

		return Command::SUCCESS;
	}
}
