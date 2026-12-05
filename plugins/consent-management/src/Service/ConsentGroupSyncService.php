<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\Site;
use iikiti\Extension\ConsentManagement\Entity\ConsentSyncToken;
use iikiti\Extension\ConsentManagement\Repository\ConsentGroupRepository;
use iikiti\Extension\ConsentManagement\Repository\ConsentRecordRepository;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Cookieless cross-domain consent group sync via 60-second single-use tokens
 * bound to (consent_group_id, target_site_id).
 */
final readonly class ConsentGroupSyncService
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private ConsentService $consentService,
		private ConsentGroupRepository $groupRepository,
		private ConsentRecordRepository $recordRepository,
	) {
	}

	/**
	 * Mint a single-use 60s token to transfer anonymous consent to a sibling site
	 * in the same ConsentGroup.
	 */
	public function mintToken(Request $request, Site $sourceSite, int $targetSiteId): string
	{
		$ctx = $this->consentService->resolveGroupContext($sourceSite);
		$group = $ctx['group'];
		if (null === $group || null === $group->getId()) {
			throw new AccessDeniedHttpException('Site does not belong to a multi-site consent group.');
		}

		$memberSiteIds = $this->groupRepository->findSiteIdsForGroup($group->getId());
		if (!in_array($targetSiteId, $memberSiteIds, true)) {
			throw new AccessDeniedHttpException('Target site is not a member of this consent group.');
		}

		$subjectId = $this->consentService->resolveSignedSubjectId($request, $ctx['groupId']);
		if (null === $subjectId) {
			throw new AccessDeniedHttpException('No signed consent session to sync.');
		}

		$rawToken = bin2hex(random_bytes(24));
		$token = new ConsentSyncToken(
			tokenHash: hash('sha256', $rawToken),
			consentGroupId: $ctx['groupId'],
			subjectId: $subjectId,
			sourceSiteId: (int) ($sourceSite->getId() ?? 0),
			targetSiteId: $targetSiteId,
			ttlSeconds: 60,
		);
		$this->entityManager->persist($token);
		$this->entityManager->flush();

		return $rawToken;
	}

	/**
	 * Redeem a single-use sync token on the target site.
	 * Never overrides an active Sec-GPC: 1 signal or a newer explicit refusal.
	 *
	 * @return array{subjectId:string,consentGroupId:int,cookieDomain:?string}|null
	 */
	public function redeemToken(string $rawToken, Request $request, Site $targetSite): ?array
	{
		$signals = $this->consentService->detectSignals($request);
		if (true === ($signals['gpc'] ?? false)) {
			return null;
		}

		$ctx = $this->consentService->resolveGroupContext($targetSite);
		$targetSiteId = (int) ($targetSite->getId() ?? 0);

		$now = new \DateTimeImmutable();
		$tokenHash = hash('sha256', $rawToken);
		$affected = $this->entityManager->getConnection()->executeStatement(
			'UPDATE consent_sync_tokens SET consumed_at = :now WHERE token_hash = :hash AND consent_group_id = :gid AND target_site_id = :tid AND consumed_at IS NULL AND expires_at > :now',
			[
				'now' => $now->format('Y-m-d H:i:s'),
				'hash' => $tokenHash,
				'gid' => $ctx['groupId'],
				'tid' => $targetSiteId,
			],
		);
		if (1 !== $affected) {
			return null;
		}

		$token = $this->entityManager->getRepository(ConsentSyncToken::class)->findOneBy(['tokenHash' => $tokenHash]);
		if (!$token instanceof ConsentSyncToken) {
			return null;
		}

		// Never override a newer existing local refusal on this target site.
		$existingSubjectId = $this->consentService->resolveSignedSubjectId($request, $ctx['groupId'], $targetSiteId);
		if (null !== $existingSubjectId) {
			$existingRecord = $this->recordRepository->findForSubject($ctx['groupId'], $existingSubjectId, $targetSiteId);
			$incomingRecord = $this->recordRepository->findForSubject($ctx['groupId'], $token->getSubjectId(), $targetSiteId);
			if (null !== $existingRecord && null !== $incomingRecord && $existingRecord->getUpdatedAt() > $incomingRecord->getUpdatedAt()) {
				return null;
			}
		}

		return [
			'subjectId' => $token->getSubjectId(),
			'consentGroupId' => $ctx['groupId'],
			'cookieDomain' => $ctx['cookieDomain'],
		];
	}
}
