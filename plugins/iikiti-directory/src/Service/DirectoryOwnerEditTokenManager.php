<?php

declare(strict_types=1);

namespace iikiti\Extension\Directory\Service;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\Extension\Directory\Crypto\DirectoryOwnerEditTokenSigner;
use iikiti\Extension\Directory\Entity\DirectoryOwnerEditToken;
use iikiti\Extension\Directory\Repository\DirectoryOwnerEditTokenRepository;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class DirectoryOwnerEditTokenManager
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private DirectoryOwnerEditTokenRepository $tokens,
		private DirectoryOwnerEditTokenSigner $signer,
		private AuditRecorder $audit,
	) {
	}

	/**
	 * @return array{entity:DirectoryOwnerEditToken,token:string}
	 */
	public function mint(
		int $siteId,
		int $entryId,
		int $profileId,
		int $ttlSeconds = 2_592_000,
		?int $maxUses = null,
		string $actorType = 'system',
	): array {
		$boundedTtl = max(300, min(7_776_000, $ttlSeconds));
		$tokenId = bin2hex(random_bytes(16));
		$stateSalt = bin2hex(random_bytes(16));
		$expiresAt = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify(sprintf('+%d seconds', $boundedTtl));

		$entity = new DirectoryOwnerEditToken($tokenId, $siteId, $entryId, $profileId, $stateSalt, $expiresAt, $maxUses);
		$this->entityManager->persist($entity);
		$this->entityManager->flush();

		$signed = $this->signer->sign($tokenId, $siteId, $entryId, $profileId, $stateSalt, $expiresAt->getTimestamp());

		$this->audit->record(
			sprintf('Issued directory owner-edit token for entry #%d', $entryId),
			'directory_token_issued',
			'directory_owner_edit_tokens',
			(int) $entity->getId(),
			details: ['entryId' => $entryId, 'profileId' => $profileId, 'expiresAt' => $expiresAt->format(\DateTimeInterface::ATOM)],
			siteId: $siteId,
			actorType: $actorType,
		);

		return ['entity' => $entity, 'token' => $signed];
	}

	/**
	 * Verifies token format, signature, site match, expiry, revocation, and optionally
	 * atomically increments `use_count` under `max_uses`. Fails closed with 404.
	 */
	public function resolveAndVerify(string $encodedToken, int $siteId, bool $consumeUse = false): DirectoryOwnerEditToken
	{
		$parsed = $this->signer->parse($encodedToken);
		if (null === $parsed) {
			throw new NotFoundHttpException('Invalid or expired edit token.');
		}

		$entity = $this->tokens->findByTokenId($parsed['tokenId']);
		if (!$entity instanceof DirectoryOwnerEditToken) {
			throw new NotFoundHttpException('Invalid or expired edit token.');
		}
		if ($entity->getSiteId() !== $siteId || $entity->isRevoked()) {
			throw new NotFoundHttpException('Invalid or expired edit token.');
		}

		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		if ($entity->getExpiresAt() <= $now || $parsed['expiresAt'] !== $entity->getExpiresAt()->getTimestamp()) {
			throw new NotFoundHttpException('Invalid or expired edit token.');
		}

		$valid = $this->signer->verify(
			$entity->getTokenId(),
			$entity->getSiteId(),
			$entity->getEntryId(),
			$entity->getProfileId(),
			$entity->getStateSalt(),
			$entity->getExpiresAt()->getTimestamp(),
			$parsed['sig'],
		);
		if (!$valid) {
			throw new NotFoundHttpException('Invalid or expired edit token.');
		}

		if ($consumeUse) {
			$affected = $this->connection->executeStatement(
				sprintf(
					'UPDATE %s
					 SET use_count = use_count + 1, last_used_at = date_trunc(\'second\', NOW())
					 WHERE id = :id
					   AND revoked_at IS NULL
					   AND expires_at > NOW()
					   AND (max_uses IS NULL OR use_count < max_uses)',
					$this->tableNames->resolve('directory_owner_edit_tokens'),
				),
				['id' => $entity->getId()],
			);
			if (1 !== $affected) {
				throw new NotFoundHttpException('Invalid or expired edit token.');
			}
		} elseif (null !== $entity->getMaxUses() && $entity->getUseCount() >= $entity->getMaxUses()) {
			throw new NotFoundHttpException('Invalid or expired edit token.');
		}

		return $entity;
	}

	public function revoke(DirectoryOwnerEditToken $entity, string $actorType = 'user'): void
	{
		if ($entity->isRevoked()) {
			return;
		}
		$entity->revoke();
		$this->entityManager->flush();

		$this->audit->record(
			sprintf('Revoked directory owner-edit token #%d for entry #%d', (int) $entity->getId(), $entity->getEntryId()),
			'directory_token_revoked',
			'directory_owner_edit_tokens',
			(int) $entity->getId(),
			details: ['entryId' => $entity->getEntryId()],
			siteId: $entity->getSiteId(),
			actorType: $actorType,
		);
	}

	public function revokeAllForEntry(int $siteId, int $entryId, string $actorType = 'system'): int
	{
		$active = $this->tokens->findBy(['siteId' => $siteId, 'entryId' => $entryId, 'revokedAt' => null]);
		$count = 0;
		foreach ($active as $tok) {
			$this->revoke($tok, $actorType);
			++$count;
		}

		return $count;
	}
}
