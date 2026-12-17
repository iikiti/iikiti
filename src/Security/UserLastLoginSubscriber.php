<?php

declare(strict_types=1);

namespace iikiti\CMS\Security;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Service\DatabaseCacheManager;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * Records the most recent interactive login timestamp on the User entity.
 *
 * Uses a targeted DBAL UPDATE-then-INSERT on `object_properties` (avoiding flushing
 * unrelated dirty ORM entities during login) and invalidates the object cache.
 */
final readonly class UserLastLoginSubscriber implements EventSubscriberInterface
{
	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private LoggerInterface $logger,
		private ?DatabaseCacheManager $cacheManager = null,
	) {
	}

	public static function getSubscribedEvents(): array
	{
		return [
			LoginSuccessEvent::class => ['onLoginSuccess', 0],
		];
	}

	public function onLoginSuccess(LoginSuccessEvent $event): void
	{
		// Only interactive logins on the main firewall; stateless API token auth is ignored.
		if ('main' !== $event->getFirewallName()) {
			return;
		}

		if ($event->getAuthenticator() instanceof ApiTokenAuthenticator) {
			return;
		}

		$user = $event->getUser();
		if (!$user instanceof User || null === $user->getId()) {
			return;
		}

		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$utcIso = $now->format('Y-m-d\TH:i:s\Z');
		$userId = (int) $user->getId();

		try {
			$table = $this->tableNames->resolve('object_properties');
			$jsonVal = json_encode($utcIso, JSON_THROW_ON_ERROR);

			$updated = (int) $this->connection->executeStatement(
				sprintf('UPDATE %s SET value = :val WHERE object_id = :uid AND name = :name', $table),
				['val' => $jsonVal, 'uid' => $userId, 'name' => User::LAST_LOGIN_AT_KEY],
			);

			if (0 === $updated) {
				$this->connection->executeStatement(
					sprintf('INSERT INTO %s (object_id, name, value, secret, created) VALUES (:uid, :name, :val, FALSE, :created)', $table),
					[
						'uid' => $userId,
						'name' => User::LAST_LOGIN_AT_KEY,
						'val' => $jsonVal,
						'created' => $now->format('Y-m-d H:i:s'),
					],
				);
			}

			$this->cacheManager?->bumpGeneration(User::class);
		} catch (\Throwable $exception) {
			// Never block or fail a user login because of last-login persistence.
			$this->logger->warning('Could not record user last login timestamp.', [
				'user_id' => $userId,
				'exception' => $exception,
			]);
		}
	}
}
