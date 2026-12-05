<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Standards\Gpp;

/**
 * Legacy IAB US Privacy (CCPA) string encoder (`1YNN`, `1YYN`, `1---`).
 */
final class UspStringCodec
{
	public static function encode(bool $applicable, bool $optedOutOfSale): string
	{
		if (!$applicable) {
			return '1---';
		}

		return $optedOutOfSale ? '1YYN' : '1YNN';
	}
}
