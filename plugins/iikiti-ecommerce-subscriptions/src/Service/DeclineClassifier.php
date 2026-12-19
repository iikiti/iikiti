<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\Service;

/**
 * Classifies gateway decline codes into soft (retryable) vs hard (terminal card issue).
 * Unknown codes default to soft to avoid premature entitlement revocation.
 */
final class DeclineClassifier
{
	public const string SOFT = 'soft';
	public const string HARD = 'hard';

	private const array HARD_CODES = [
		'lost_card',
		'stolen_card',
		'fraudulent',
		'pickup_card',
		'restricted_card',
		'security_violation',
		'service_not_allowed',
		'card_not_supported',
		'currency_not_supported',
		'invalid_account',
		'invalid_card_number',
		'expired_card',
		'card_expired',
		'do_not_honor_permanent',
		'revocation_of_all_authorizations',
		'revocation_of_authorization',
		'stop_payment_order',
		'transaction_not_allowed',
		'account_closed',
		'no_account',
	];

	public function classify(?string $declineCode, ?string $explicitType = null): string
	{
		if (self::HARD === $explicitType || self::SOFT === $explicitType) {
			return $explicitType;
		}
		if (null === $declineCode) {
			return self::SOFT;
		}

		$normalized = strtolower(trim($declineCode));
		if ('' === $normalized) {
			return self::SOFT;
		}

		return in_array($normalized, self::HARD_CODES, true) ? self::HARD : self::SOFT;
	}
}
