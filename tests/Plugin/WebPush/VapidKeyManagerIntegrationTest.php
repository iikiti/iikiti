<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\WebPush;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\OutboundRegistry\OutboundChannelRegistrar;
use iikiti\CMS\Secrets\SecretsKeyring;
use iikiti\CMS\Secrets\SiteMasterKeyManager;
use iikiti\Extension\WebPush\Crypto\VapidKeyManager;
use iikiti\Extension\WebPush\Crypto\WebPushSecretCipher;
use iikiti\Extension\WebPush\Entity\WebPushVapidKey;
use iikiti\Extension\WebPush\OutboundRegistry\WebPushOutboundChannelProvider;
use iikiti\Extension\WebPush\Repository\WebPushVapidKeyRepository;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class VapidKeyManagerIntegrationTest extends KernelTestCase
{
	public function testGenerateAndRotateTransitionsOldKeyToRetiringWithoutUniqueViolation(): void
	{
		self::bootKernel();
		$container = self::getContainer();
		/** @var Connection $connection */
		$connection = $container->get(Connection::class);
		/** @var EntityManagerInterface $em */
		$em = $container->get(EntityManagerInterface::class);
		/** @var DatabaseTableNameResolver $tableNames */
		$tableNames = $container->get(DatabaseTableNameResolver::class);
		/** @var WebPushVapidKeyRepository $repo */
		$repo = $container->get(WebPushVapidKeyRepository::class);
		/** @var AuditRecorder $auditRecorder */
		$auditRecorder = $container->get(AuditRecorder::class);
		/** @var OutboundChannelRegistrar $outboundRegistrar */
		$outboundRegistrar = $container->get(OutboundChannelRegistrar::class);
		/** @var WebPushOutboundChannelProvider $outboundProvider */
		$outboundProvider = $container->get(WebPushOutboundChannelProvider::class);

		$testKey = base64_encode(str_repeat('k', SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES));
		$keyring = new SecretsKeyring(['test-v1' => $testKey], 'test-v1');
		$masterKeys = new SiteMasterKeyManager($em, $keyring);
		$cipher = new WebPushSecretCipher($masterKeys, $keyring, $connection, $tableNames, $em);
		$manager = new VapidKeyManager($em, $repo, $cipher, $auditRecorder, $outboundRegistrar, $outboundProvider);

		// Use an existing site row if available so secret_site_keys FK is satisfied.
		$siteId = $connection->fetchOne(sprintf('SELECT id FROM %s WHERE type = \'site\' LIMIT 1', $tableNames->resolve('object_lookup')));
		if (false === $siteId || null === $siteId) {
			self::markTestSkipped('No site row available in test DB.');
		}
		$siteId = (int) $siteId;

		$keysTable = $tableNames->resolve('web_push_vapid_keys');
		$secretKeysTable = $tableNames->resolve('secret_site_keys');
		$previousVapidRows = $connection->fetchAllAssociative(
			sprintf('SELECT * FROM %s WHERE site_id = :siteId', $keysTable),
			['siteId' => $siteId],
		);
		$connection->executeStatement(sprintf('DELETE FROM %s WHERE site_id = :siteId', $keysTable), ['siteId' => $siteId]);
		$existingSecretRow = $connection->fetchAssociative(
			sprintf('SELECT * FROM %s WHERE scope_key = :scope', $secretKeysTable),
			['scope' => 'site:'.$siteId],
		);
		$connection->executeStatement(sprintf('DELETE FROM %s WHERE scope_key = :scope', $secretKeysTable), ['scope' => 'site:'.$siteId]);

		try {
			$first = $manager->generate($siteId, 'mailto:ops@example.com', rotate: false, actorType: 'system');
			self::assertSame(WebPushVapidKey::STATUS_ACTIVE, $first->getStatus());

			// Without rotate, returns existing active key.
			$same = $manager->generate($siteId, 'mailto:ops@example.com', rotate: false, actorType: 'system');
			self::assertSame($first->getId(), $same->getId());

			// With rotate, must flush retiring update BEFORE inserting new active row.
			$second = $manager->generate($siteId, 'mailto:ops@example.com', rotate: true, actorType: 'system');
			self::assertNotSame($first->getId(), $second->getId());
			self::assertSame(WebPushVapidKey::STATUS_ACTIVE, $second->getStatus());

			$statuses = $connection->fetchAllKeyValue(
				sprintf('SELECT id, status FROM %s WHERE site_id = :siteId ORDER BY id ASC', $keysTable),
				['siteId' => $siteId],
			);
			self::assertSame(WebPushVapidKey::STATUS_RETIRING, $statuses[(int) $first->getId()]);
			self::assertSame(WebPushVapidKey::STATUS_ACTIVE, $statuses[(int) $second->getId()]);

			// Verify encrypted private key decrypts cleanly.
			$decrypted = $manager->decryptPrivateKey($second);
			self::assertStringContainsString('BEGIN PRIVATE KEY', $decrypted);
		} finally {
			$connection->executeStatement(sprintf('DELETE FROM %s WHERE site_id = :siteId', $keysTable), ['siteId' => $siteId]);
			foreach ($previousVapidRows as $row) {
				$connection->insert($keysTable, $row);
			}
			$connection->executeStatement(sprintf('DELETE FROM %s WHERE scope_key = :scope', $secretKeysTable), ['scope' => 'site:'.$siteId]);
			if (false !== $existingSecretRow) {
				$connection->insert($secretKeysTable, $existingSecretRow);
			}
		}
	}
}
