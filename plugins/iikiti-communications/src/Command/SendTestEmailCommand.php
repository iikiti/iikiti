<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Command;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Mail\DeliveryMode;
use iikiti\CMS\Mail\EmailSenderInterface;
use iikiti\CMS\Mail\OutboundEmail;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Mime\Address;

#[AsCommand(name: 'iikiti:communications:send-test', description: 'Send a test email through the Communications hub.')]
final class SendTestEmailCommand extends Command
{
	public function __construct(
		private readonly EmailSenderInterface $emailSender,
		private readonly AuditRecorder $auditRecorder,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->
			addArgument('to', InputArgument::REQUIRED, 'Recipient email address')->
			addOption('site-id', null, InputOption::VALUE_REQUIRED, 'Site ID (0 for global)', '0')->
			addOption('sender', null, InputOption::VALUE_REQUIRED, 'Registered sender key', 'core.asset_expiry_alert');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$to = (string) $input->getArgument('to');
		$siteId = (int) $input->getOption('site-id');
		$senderKey = (string) $input->getOption('sender');

		$result = $this->emailSender->send(new OutboundEmail(
			senderKey: $senderKey,
			siteId: $siteId,
			recipients: [new Address($to)],
			context: ['subject' => 'iikiti Communications Test', 'content' => 'This is a test email from iikiti-communications.'],
			deliveryMode: DeliveryMode::Sync,
		));

		$this->auditRecorder->record(
			summary: sprintf('Sent CLI test email via "%s" (status: %s).', $senderKey, $result->status),
			action: 'comm_test_sent',
			objectType: 'CommMessage',
			siteId: $siteId,
			actorType: 'system',
		);

		$output->writeln(sprintf('Status: %s%s', $result->status, null !== $result->error ? ' ('.$result->error.')' : ''));

		return $result->isOk() ? Command::SUCCESS : Command::FAILURE;
	}
}
