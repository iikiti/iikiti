<?php

declare(strict_types=1);

namespace iikiti\Extension\Experiments\Service;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use Symfony\Component\HttpFoundation\Request;

/**
 * Soft-coupled e-commerce customer segment resolver.
 * Gracefully returns fail-closed defaults when ecommerce plugins are inactive on the site.
 */
final readonly class EcommerceSegmentResolver
{
	private const string CHECKOUT_PLUGIN = 'iikiti-ecommerce-checkout';
	private const string SUBSCRIPTIONS_PLUGIN = 'iikiti-ecommerce-subscriptions';

	public function __construct(
		private Connection $connection,
		private ?PluginActivationChecker $activationChecker = null,
	) {
	}

	public function isCheckoutActive(Site $site): bool
	{
		return null !== $this->activationChecker ?
			$this->activationChecker->isActiveForSite(self::CHECKOUT_PLUGIN, $site) :
			in_array(self::CHECKOUT_PLUGIN, $site->getEnabledPlugins(), true);
	}

	public function isSubscriptionsActive(Site $site): bool
	{
		return null !== $this->activationChecker ?
			$this->activationChecker->isActiveForSite(self::SUBSCRIPTIONS_PLUGIN, $site) :
			in_array(self::SUBSCRIPTIONS_PLUGIN, $site->getEnabledPlugins(), true);
	}

	/**
	 * @return array{has_placed_order: bool, order_count: int, lifetime_spend_minor: int, has_active_cart: bool, has_active_subscription: bool}
	 */
	public function resolve(Site $site, ?int $userId, ?Request $request = null): array
	{
		$defaults = [
			'has_placed_order' => false,
			'order_count' => 0,
			'lifetime_spend_minor' => 0,
			'has_active_cart' => false,
			'has_active_subscription' => false,
		];

		$siteId = (int) ($site->getId() ?? 0);
		if ($siteId <= 0) {
			return $defaults;
		}

		$schema = new ObjectLookupViewBuilder()->resolveSchemaName($this->connection);
		$q = static fn (string $t): string => '' !== $schema ? $schema.'.'.$t : $t;

		if ($this->isCheckoutActive($site)) {
			try {
				if (null !== $userId && $userId > 0) {
					/** @var array{cnt?: int|string, spend?: int|string}|false $row */
					$row = $this->connection->fetchAssociative(
						sprintf(
							"SELECT COUNT(*) AS cnt, COALESCE(SUM(total_minor), 0) AS spend FROM %s WHERE site_id = :siteId AND user_id = :userId AND state NOT IN ('cancelled', 'draft')",
							$q('ecommerce_orders'),
						),
						['siteId' => $siteId, 'userId' => $userId],
					);
					if (false !== $row) {
						$defaults['order_count'] = (int) ($row['cnt'] ?? 0);
						$defaults['has_placed_order'] = $defaults['order_count'] > 0;
						$defaults['lifetime_spend_minor'] = (int) ($row['spend'] ?? 0);
					}

					$cartCount = (int) $this->connection->fetchOne(
						sprintf('SELECT COUNT(*) FROM %s c INNER JOIN %s ci ON ci.cart_id = c.id WHERE c.site_id = :siteId AND c.user_id = :userId', $q('ecommerce_carts'), $q('ecommerce_cart_items')),
						['siteId' => $siteId, 'userId' => $userId],
					);
					$defaults['has_active_cart'] = $cartCount > 0;
				} elseif (null !== $request) {
					$cartToken = $request->headers->get('X-Cart-Token') ?? $request->cookies->get('iikiti_cart');
					if (is_string($cartToken) && '' !== trim($cartToken)) {
						$tokenHash = hash('sha256', trim($cartToken));
						$cartCount = (int) $this->connection->fetchOne(
							sprintf('SELECT COUNT(*) FROM %s c INNER JOIN %s ci ON ci.cart_id = c.id WHERE c.site_id = :siteId AND c.guest_token_hash = :tokenHash', $q('ecommerce_carts'), $q('ecommerce_cart_items')),
							['siteId' => $siteId, 'tokenHash' => $tokenHash],
						);
						$defaults['has_active_cart'] = $cartCount > 0;
					}
				}
			} catch (\Throwable) {
				// Fail closed if ecommerce tables are unavailable.
			}
		}

		if ($this->isSubscriptionsActive($site) && null !== $userId && $userId > 0) {
			try {
				$subCount = (int) $this->connection->fetchOne(
					sprintf("SELECT COUNT(*) FROM %s WHERE site_id = :siteId AND user_id = :userId AND state IN ('active', 'trialing')", $q('ecommerce_subscriptions')),
					['siteId' => $siteId, 'userId' => $userId],
				);
				$defaults['has_active_subscription'] = $subCount > 0;
			} catch (\Throwable) {
				// Fail closed if subscriptions table is unavailable.
			}
		}

		return $defaults;
	}
}
