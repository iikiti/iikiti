<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Command;

use iikiti\Extension\Events\Scheduler\SendEventRemindersTask;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'iikiti:events:send-reminders', description: 'Dispatches due 24h and 2h event/booking reminder emails.')]
final class SendRemindersCommand extends Command
{
	public function __construct(
		private readonly SendEventRemindersTask $remindersTask,
	) {
		parent::__construct();
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$count = $this->remindersTask->sendDueReminders();
		$output->writeln(sprintf('Queued %d reminder email(s).', $count));

		return Command::SUCCESS;
	}
}
