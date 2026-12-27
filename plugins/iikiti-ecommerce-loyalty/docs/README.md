# `iikiti-ecommerce-loyalty` — Customer Loyalty, Points & VIP Tiers

First-party, site-scoped opt-in plugin providing an advisory-locked FIFO points ledger, configurable earn rules, expiring-point schedules, VIP membership tiers synced to `UserGroup`s, points-as-tender checkout redemption, and a Customer Portal panel.

## Installation & Activation

```bash
php bin/console doctrine:migrations:migrate
php bin/console iikiti:plugin:enable iikiti-ecommerce-loyalty --site=<site-id>
```

Hard dependencies: `iikiti-ecommerce-core` and `iikiti-ecommerce-checkout`.
Soft integrations (zero hard dependency): `iikiti-customer-portal` (via `CustomerLoyaltyPortalProviderInterface`), `iikiti-ecommerce-reviews`, and `iikiti-ecommerce-promotions` (via `UserGroupMembershipService`).

## Configuration & Program Settings

Configure per site via **Admin → Loyalty, Points & VIP Tiers** or `PUT /api/admin/ecommerce/loyalty/program`:

- `enabled`, `pointsName`, `baseCurrencyCode`
- `earnPointsPerUnit`, `redeemPointsPerUnit`, `minRedeemPoints`, `maxRedeemPercent`
- `earnOnShipping`, `earnOnTax`
- `defaultExpiryDays` (`null` = never expire), `expiryWarningDays`
- `tierBasis` (`points` or `spend_minor`), `tierEvaluationWindowDays` (`null` = lifetime), `tierGraceDays`
- `milestoneSignupPoints`, `milestoneFirstOrderPoints`, `verifiedReviewPoints`, `birthdayPoints`, `birthdayMinAccountAgeDays`

## Accounting & Lifecycle Guarantees

- **Advisory-locked FIFO ledger:** Every mutation acquires `pg_advisory_xact_lock(hashtextextended('ecom_loyalty:<siteId>:<userId>', 0))`, locks `LoyaltyAccount` with `PESSIMISTIC_WRITE`, and enforces idempotency on `(site_id, idempotency_key)`.
- **Invariant:** `SUM(remaining_points) == max(0, balance_points)`.
- **Inline expiry guard:** Redemptions filter `expires_at IS NULL OR expires_at > NOW()` and consume lots FIFO (`expires_at ASC NULLS LAST, id ASC`). Expired-lot shortfall throws `\DomainException` during checkout.
- **Negative-balance refund clawbacks:** Refund clawbacks allow `balance_points` to go negative; future positive earnings automatically settle negative debt before forming new redeemable lots. Partial refunds key idempotency on cumulative `SUM(refunded_minor)`.
- **Cancellation & refund tender restoration:** Redeemed points are restored on `PaymentStateChangedEvent` (`refunded`, `partially_refunded`, `voided`) and `OrderModifiedEvent` (`self_cancel`, `admin_cancel`).

## VIP Tiers & Promotion Sync

VIP tiers sync to `UserGroup` memberships using `UserGroupMembershipService::loyaltySourceKey($siteId)` (`loyalty:<siteId>` provenance), preserving `manual`, `sso:*`, and other sources. Existing `CouponEligibilityEvaluator` and `PricingEngine` rules automatically honor VIP tier groups.

## Customer Portal Integration

Add the **Portal: Loyalty Points & VIP Tier** (`portal_loyalty`) block to any Customer Portal page. It renders gracefully only when `iikiti-ecommerce-loyalty` is active and enabled for the site.

## Visual Pipelines & Audit Actions

- **Triggers (`ASYNC`, `INTERNAL_ONLY`):** `ecommerce.loyalty.points_earned`, `ecommerce.loyalty.points_redeemed`, `ecommerce.loyalty.points_expired`, `ecommerce.loyalty.points_expiring_soon`, `ecommerce.loyalty.tier_changed`.
- **Actions:** `ecommerce.loyalty.award_points`, `ecommerce.loyalty.adjust_points`.
- **Audit actions:** `ecom_loyalty_program_updated`, `ecom_loyalty_tier_saved`, `ecom_loyalty_tier_deleted`, `ecom_loyalty_points_earned`, `ecom_loyalty_points_redeemed`, `ecom_loyalty_points_adjusted`, `ecom_loyalty_points_clawback`, `ecom_loyalty_points_expired`, `ecom_loyalty_tier_changed`.

## Scheduled Tasks

- `ExpireLoyaltyPointsTask` (`0 2 * * *`): Expires due FIFO lots (up to 200 accounts/run) and dispatches deduplicated expiring-soon alerts.
- `EvaluateLoyaltyTiersTask` (`0 3 * * *`): Re-evaluates expired grace periods and rolling windows.
- `AwardBirthdayPointsTask` (`0 7 * * *`): Awards birthday bonus points (Feb 29 awarded on Feb 28 in non-leap years; birthday edits locked for 365 days).

## API Endpoints

- **Storefront (`/api/ecommerce/v1/loyalty/*`, `private, no-store`, authenticated):** `GET /summary`, `GET /ledger`, `POST /preview-redemption`, `PUT /birthday`.
- **Admin (`/api/admin/ecommerce/loyalty/*`, `EcommerceSiteVoter::MANAGE`):** `GET/PUT /program`, `GET/POST/PUT/DELETE /tiers`, `GET /accounts`, `GET /accounts/{userId}`, `POST /accounts/{userId}/adjust`, `POST /accounts/{userId}/recalculate-tier`.
