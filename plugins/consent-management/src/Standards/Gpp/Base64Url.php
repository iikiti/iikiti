<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Standards\Gpp;

/**
 * RFC 4648 Base64URL bit-string encoder/decoder (unpadded, MSB-first).
 */
final class Base64Url
{
	private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';

	public static function encodeBits(string $bits): string
	{
		if ('' === $bits) {
			return '';
		}
		$remainder = strlen($bits) % 6;
		if (0 !== $remainder) {
			$bits .= str_repeat('0', 6 - $remainder);
		}
		$out = '';
		$len = strlen($bits);
		for ($i = 0; $i < $len; $i += 6) {
			$idx = (int) bindec(substr($bits, $i, 6));
			$out .= self::ALPHABET[$idx];
		}

		return $out;
	}

	public static function decodeToBits(string $encoded): string
	{
		$out = '';
		$len = strlen($encoded);
		for ($i = 0; $i < $len; ++$i) {
			$pos = strpos(self::ALPHABET, $encoded[$i]);
			if (false === $pos) {
				continue;
			}
			$out .= str_pad(decbin($pos), 6, '0', STR_PAD_LEFT);
		}

		return $out;
	}
}
