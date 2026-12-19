<?php

declare(strict_types=1);

namespace iikiti\Extension\WebPush\EventSubscriber;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\User;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Security\Http\Event\LogoutEvent;

/**
 * Unlinks a logged-out user from any push endpoint explicitly submitted during
 * logout so shared browsers do not receive the previous user's targeted pushes.
 */
final readonly class WebPushLogoutSubscriber implements EventSubscriberInterface
{
	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
	) {
	}

	public static function getSubscribedEvents(): array
	{
		return [
			LogoutEvent::class => 'onLogout',
		];
	}

	public function onLogout(LogoutEvent $event): void
	{
		$user = $event->getToken()?->getUser();
		if (!$user instanceof User || null === $user->getId()) {
			return;
		}

		$request = $event->getRequest();
		$endpoint = $request->request->getString('push_endpoint');
		if ('' === $endpoint) {
			return;
		}

		$endpointHash = hash('sha256', trim($endpoint));
		$this->connection->executeStatement(
			sprintf('UPDATE %s SET user_id = NULL, updated_at = NOW() WHERE user_id = :userId AND endpoint_hash = :hash', $this->tableNames->resolve('web_push_subscriptions')),
			['userId' => (int) $user->getId(), 'hash' => $endpointHash],
		);
	}
}
