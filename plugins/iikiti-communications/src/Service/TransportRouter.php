<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Service;

use iikiti\CMS\Mail\EmailCategory;
use iikiti\Extension\Communications\Entity\EmailTransport;
use iikiti\Extension\Communications\Repository\EmailTransportRepository;
use iikiti\Extension\Communications\Transport\EmailTransportProviderRegistry;
use iikiti\Extension\Communications\Transport\ProviderRelayTransport;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\FailoverTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Contracts\Service\ResetInterface;

final class TransportRouter implements ResetInterface
{
	/** @var array<string, ResolvedTransport> */
	private array $cache = [];

	public function __construct(
		private readonly EmailTransportRepository $transportRepository,
		private readonly EmailTransportProviderRegistry $providerRegistry,
		#[Autowire('%env(default::MAILER_DSN)%')]
		#[\SensitiveParameter]
		private readonly ?string $fallbackDsn = null,
	) {
	}

	public function resolve(int $siteId, EmailCategory $category): ResolvedTransport
	{
		$cacheKey = $siteId.':'.$category->value;
		if (isset($this->cache[$cacheKey])) {
			return $this->cache[$cacheKey];
		}

		$candidates = $this->findCandidates($siteId, $category->value);
		if ([] === $candidates && $siteId > 0) {
			$candidates = $this->findCandidates(0, $category->value);
		}

		if ([] === $candidates) {
			$dsn = (null !== $this->fallbackDsn && '' !== trim($this->fallbackDsn)) ? $this->fallbackDsn : 'null://null';

			return $this->cache[$cacheKey] = new ResolvedTransport(Transport::fromDsn($dsn), null);
		}

		$resolved = null;
		$onDelivered = static function (EmailTransport $delivered) use (&$resolved): void {
			if ($resolved instanceof ResolvedTransport) {
				$resolved->markDelivered($delivered);
			}
		};

		$built = [];
		foreach ($candidates as $entity) {
			$built[] = $this->buildTransport($entity, $onDelivered);
		}

		$transport = count($built) > 1 ? new FailoverTransport($built) : $built[0];
		$resolved = new ResolvedTransport($transport, $candidates[0]);

		return $this->cache[$cacheKey] = $resolved;
	}

	/**
	 * Builds a failover chain from an explicit primary + ordered backup transport
	 * ID list (e.g., returned by a `comm.email_route` pipeline), filtering out
	 * disabled or inactive-provider relays and optionally appending remaining
	 * priority-ordered candidates.
	 *
	 * @param list<int> $backupTransportIds
	 */
	public function resolveExplicitChain(
		int $siteId,
		EmailCategory $category,
		int $primaryTransportId,
		array $backupTransportIds = [],
		bool $fallbackToPriority = true,
	): ResolvedTransport {
		$allCandidates = $this->findCandidates($siteId, $category->value);
		if ($siteId > 0) {
			$allCandidates = [...$allCandidates, ...$this->findCandidates(0, $category->value)];
		}

		$byId = [];
		foreach ($allCandidates as $candidate) {
			$byId[(int) $candidate->getId()] = $candidate;
		}

		$ordered = [];
		$seen = [];
		foreach ([$primaryTransportId, ...$backupTransportIds] as $wantedId) {
			if (isset($byId[$wantedId]) && !isset($seen[$wantedId])) {
				$ordered[] = $byId[$wantedId];
				$seen[$wantedId] = true;
			}
		}

		if ($fallbackToPriority) {
			foreach ($allCandidates as $candidate) {
				$cid = (int) $candidate->getId();
				if (!isset($seen[$cid])) {
					$ordered[] = $candidate;
					$seen[$cid] = true;
				}
			}
		}

		if ([] === $ordered) {
			return $this->resolve($siteId, $category);
		}

		$resolved = null;
		$onDelivered = static function (EmailTransport $delivered) use (&$resolved): void {
			if ($resolved instanceof ResolvedTransport) {
				$resolved->markDelivered($delivered);
			}
		};

		$built = [];
		foreach ($ordered as $entity) {
			$built[] = $this->buildTransport($entity, $onDelivered);
		}

		$transport = count($built) > 1 ? new FailoverTransport($built) : $built[0];

		return $resolved = new ResolvedTransport($transport, $ordered[0]);
	}

	/**
	 * Resolves the next-priority backup transport candidate for a site & category,
	 * skipping one or more previously failed transport IDs.
	 *
	 * @param int|list<int>|null $excludeTransportIds
	 */
	public function resolveNextCandidate(int $siteId, EmailCategory $category, int|array|null $excludeTransportIds): ?EmailTransport
	{
		$excluded = [];
		if (is_int($excludeTransportIds)) {
			$excluded[$excludeTransportIds] = true;
		} elseif (is_array($excludeTransportIds)) {
			foreach ($excludeTransportIds as $id) {
				$excluded[(int) $id] = true;
			}
		}

		$candidates = $this->findCandidates($siteId, $category->value);
		if ($siteId > 0) {
			$candidates = [...$candidates, ...$this->findCandidates(0, $category->value)];
		}

		foreach ($candidates as $candidate) {
			if (isset($excluded[(int) $candidate->getId()])) {
				continue;
			}

			return $candidate;
		}

		return null;
	}

	/**
	 * @param (callable(EmailTransport): void)|null $onDelivered
	 */
	public function buildTransport(EmailTransport $entity, ?callable $onDelivered = null): TransportInterface
	{
		$providerKey = $entity->getProvider();
		$siteId = (int) $entity->getSiteId();
		if (!$this->providerRegistry->isActiveForSite($providerKey, $siteId)) {
			throw new \RuntimeException(sprintf('Email transport provider "%s" is not active for site #%d.', $providerKey, $siteId));
		}

		$provider = $this->providerRegistry->get($providerKey);

		return new ProviderRelayTransport($provider, $entity, $onDelivered);
	}

	public function reset(): void
	{
		$this->cache = [];
	}

	/**
	 * @return list<EmailTransport>
	 */
	private function findCandidates(int $siteId, string $category): array
	{
		$all = $this->transportRepository->findBy(
			['site' => $siteId, 'enabled' => true],
			['priority' => 'ASC'],
			null,
			null,
			['filterBySite' => false, 'filterByPublished' => false],
		);

		$matched = [];
		foreach ($all as $transport) {
			if (!$this->providerRegistry->isActiveForSite($transport->getProvider(), $siteId)) {
				continue;
			}
			$cats = $transport->getCategories();
			if ([] === $cats || in_array($category, $cats, true)) {
				$matched[] = $transport;
			}
		}

		return $matched;
	}
}
