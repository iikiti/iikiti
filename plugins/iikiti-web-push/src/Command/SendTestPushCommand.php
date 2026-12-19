<?php

declare(strict_types=1);

namespace iikiti\Extension\WebPush\Command;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\Extension\WebPush\Crypto\VapidJwtSigner;
use iikiti\Extension\WebPush\Crypto\VapidKeyManager;
use iikiti\Extension\WebPush\Crypto\WebPushPayloadEncryptor;
use iikiti\Extension\WebPush\Crypto\WebPushSecretCipher;
use iikiti\Extension\WebPush\Entity\WebPushSubscription;
use iikiti\Extension\WebPush\Entity\WebPushVapidKey;
use iikiti\Extension\WebPush\Repository\WebPushSubscriptionRepository;
use iikiti\Extension\WebPush\Repository\WebPushVapidKeyRepository;
use iikiti\Extension\WebPush\Service\WebPushHttpDeliverer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:web-push:send-test',
	description: 'Send a single test Web Push notification to a subscription ID.',
)]
final class SendTestPushCommand extends Command
{
	public function __construct(
		private readonly WebPushSubscriptionRepository $subscriptionRepository,
		private readonly WebPushVapidKeyRepository $vapidKeyRepository,
		private readonly VapidKeyManager $vapidKeyManager,
		private readonly VapidJwtSigner $jwtSigner,
		private readonly WebPushPayloadEncryptor $encryptor,
		private readonly WebPushSecretCipher $cipher,
		private readonly WebPushHttpDeliverer $deliverer,
		private readonly AuditRecorder $auditRecorder,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->
			addOption('site', null, InputOption::VALUE_REQUIRED, 'Site ID')->
			addOption('subscription', null, InputOption::VALUE_REQUIRED, 'Subscription ID')->
			addOption('title', null, InputOption::VALUE_OPTIONAL, 'Notification title', 'Test notification')->
			addOption('body', null, InputOption::VALUE_OPTIONAL, 'Notification body', 'Web Push is configured correctly.');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$siteId = (int) $input->getOption('site');
		$subId = (int) $input->getOption('subscription');

		$sub = $this->subscriptionRepository->findOneBy(['id' => $subId, 'siteId' => $siteId]);
		if (null === $sub) {
			$io->error('Subscription not found for that site.');

			return Command::FAILURE;
		}
		if (WebPushSubscription::STATUS_ACTIVE !== $sub->getStatus()) {
			$io->error(sprintf('Subscription #%d is not active (status=%s).', $subId, $sub->getStatus()));

			return Command::FAILURE;
		}

		$key = null !== $sub->getVapidKeyId() ?
			$this->vapidKeyRepository->find($sub->getVapidKeyId()) :
			$this->vapidKeyRepository->findActiveForSite($siteId);

		if (!$key instanceof WebPushVapidKey) {
			$io->error('No usable VAPID key found for this site.');

			return Command::FAILURE;
		}

		$privatePem = '';
		$authSecret = '';
		try {
			$privatePem = $this->vapidKeyManager->decryptPrivateKey($key);
			$authSecret = $this->cipher->decrypt($siteId, 'sub_auth', $sub->getAuthTokenEncrypted());
			$payload = json_encode([
				'title' => (string) $input->getOption('title'),
				'body' => (string) $input->getOption('body'),
				'data' => ['url' => '/'],
			], JSON_THROW_ON_ERROR);

			$encrypted = $this->encryptor->encrypt($payload, $sub->getP256dh(), $authSecret);
			$authHeader = $this->jwtSigner->signAuthorizationHeader(
				$sub->getEndpoint(),
				$key->getSubject(),
				$key->getPublicKey(),
				$privatePem,
			);
		} finally {
			if ('' !== $privatePem) {
				sodium_memzero($privatePem);
			}
			if ('' !== $authSecret) {
				sodium_memzero($authSecret);
			}
		}

		$results = $this->deliverer->sendBatch([
			$subId => [
				'endpoint' => $sub->getEndpoint(),
				'authorization' => $authHeader,
				'body' => $encrypted,
				'ttl' => 300,
				'urgency' => 'normal',
			],
		]);
		$result = $results[$subId];

		$this->auditRecorder->record(
			summary: sprintf('Sent test Web Push to subscription #%d (%s)', $subId, $result->outcome),
			action: 'web_push_test_sent',
			objectType: 'web_push_subscription',
			objectId: $subId,
			details: ['outcome' => $result->outcome, 'http_status' => $result->httpStatus],
			siteId: $siteId,
			actorType: 'system',
		);

		if ('sent' === $result->outcome) {
			$io->success(sprintf('Delivered (HTTP %d).', $result->httpStatus ?? 0));

			return Command::SUCCESS;
		}

		$io->error(sprintf('Delivery failed (%s, HTTP %s): %s', $result->outcome, $result->httpStatus ?? 'n/a', $result->errorExcerpt ?? ''));

		return Command::FAILURE;
	}
}
