<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Standards\Gpp;

/**
 * MSB-first bit-stream writer for IAB GPP / TCF v2.2 binary encoding.
 */
final class BitWriter
{
	private string $bits = '';

	public function writeInt(int $value, int $bitLength): void
	{
		if ($bitLength <= 0) {
			return;
		}
		$clamped = max(0, $value);
		$bin = decbin($clamped);
		if (strlen($bin) > $bitLength) {
			$bin = substr($bin, -$bitLength);
		}
		$this->bits .= str_pad($bin, $bitLength, '0', STR_PAD_LEFT);
	}

	public function writeBool(bool $value): void
	{
		$this->bits .= $value ? '1' : '0';
	}

	public function writeBits(string $bitString): void
	{
		$this->bits .= $bitString;
	}

	public function writeTwoCharLang(string $lang): void
	{
		$clean = preg_replace('/[^A-Za-z]/', '', $lang);
		$normalized = strtoupper(substr(is_string($clean) && '' !== $clean ? $clean : 'EN', 0, 2));
		$normalized = str_pad($normalized, 2, 'A');
		$this->writeInt(ord($normalized[0]) - 65, 6);
		$this->writeInt(ord($normalized[1]) - 65, 6);
	}

	public function getBitString(): string
	{
		return $this->bits;
	}

	public function toBase64Url(): string
	{
		return Base64Url::encodeBits($this->bits);
	}
}
