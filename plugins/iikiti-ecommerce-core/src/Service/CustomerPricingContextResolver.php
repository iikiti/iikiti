<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Service;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;
use iikiti\Extension\EcommerceCore\Contract\CustomerPricingContext;
use iikiti\Extension\EcommerceCore\Contract\CustomerPricingContextProviderInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Resolves the authoritative, site-scoped CustomerPricingContext (UserGroup IDs,
 * AccountType for B2C/B2B, optional B2B company inheritance) with per-request memoization.
 */
final class CustomerPricingContextResolver implements ResetInterface
{
	/** @var list<CustomerPricingContextProviderInterface> */
	private array $providers = [];

	/** @var array<string, CustomerPricingContext> */
	private array $cache = [];

	/**
	 * @param iterable<CustomerPricingContextProviderInterface> $providers
	 */
	public function __construct(
		private readonly Connection $connection,
		#[AutowireIterator('iikiti.ecommerce.customer_pricing_context_provider')]
		iterable $providers = [],
	) {
		foreach ($providers as $provider) {
			$this->providers[] = $provider;
		}
		usort(
			$this->providers,
			static fn (CustomerPricingContextProviderInterface $a, CustomerPricingContextProviderInterface $b): int => $b->getPriority() <=> $a->getPriority(),
		);
	}

	public function resolve(int $siteId, ?int $userId): CustomerPricingContext
	{
		if ($siteId <= 0 || null === $userId || $userId <= 0) {
			return CustomerPricingContext::anonymous($siteId);
		}

		$cacheKey = $siteId.':'.$userId;
		if (isset($this->cache[$cacheKey])) {
			return $this->cache[$cacheKey];
		}

		// Explicitly scope by g.site_id = :siteId and exclude `account_type:%` and `b2b:%`
		// provenance rows so expired/revoked/suspended assignments never resurrect via fallback.
		$qSchema = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));
		/** @var list<int|string> $groupRows */
		$groupRows = $this->connection->fetchFirstColumn(
			sprintf(
				"SELECT DISTINCT m.group_id FROM %1\$s.user_group_memberships m INNER JOIN %1\$s.objects g ON g.id = m.group_id WHERE m.user_id = :userId AND g.site_id = :siteId AND (m.source_key IS NULL OR (m.source_key NOT LIKE 'account_type:%%' AND m.source_key NOT LIKE 'b2b:%%')) ORDER BY m.group_id ASC",
				$qSchema,
			),
			['userId' => $userId, 'siteId' => $siteId],
		);
		$baseGroupIds = array_map(static fn (int|string $id): int => (int) $id, $groupRows);

		foreach ($this->providers as $provider) {
			$provided = $provider->resolveContext($siteId, $userId, $baseGroupIds);
			if (null !== $provided) {
				$merged = $provided->withUserGroupIds(array_merge($baseGroupIds, $provided->userGroupIds));
				$this->cache[$cacheKey] = $merged;

				return $merged;
			}
		}

		$context = new CustomerPricingContext(
			siteId: $siteId,
			userId: $userId,
			isAuthenticated: true,
			userGroupIds: $baseGroupIds,
		);
		$this->cache[$cacheKey] = $context;

		return $context;
	}

	#[\Override]
	public function reset(): void
	{
		$this->cache = [];
		foreach ($this->providers as $provider) {
			if ($provider instanceof ResetInterface) {
				$provider->reset();
			}
		}
	}
}
