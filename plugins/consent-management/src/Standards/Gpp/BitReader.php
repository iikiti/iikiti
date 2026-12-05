<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Standards\Gpp;

/**
 * MSB-first bit-stream reader for IAB GPP / TCF v2.2 binary decoding.
 */
final class BitReader
{
	private int $offset = 0;

	public function __construct(private readonly string $bits)
	{
	}

	public static function fromBase64Url(string $encoded): self
	{
		return new self(Base64Url::decodeToBits($encoded));
	}

	public function readInt(int $bitLength): int
	{
		if ($bitLength <= 0 || $this->offset + $bitLength > strlen($this->bits)) {
			return 0;
		}
		$slice = substr($this->bits, $this->offset, $bitLength);
		$this->offset += $bitLength;

		return (int) bindec($slice);
	}

	public function readBool(): bool
	{
		return 1 === $this->readInt(1);
	}

	public function readTwoCharLang(): string
	{
		$c1 = chr(max(0, min(255, 65 + $this->readInt(6))));
		$c2 = chr(max(0, min(255, 65 + $this->readInt(6))));

		return $c1.$c2;
	}

	public function remainingBits(): int
	{
		return max(0, strlen($this->bits) - $this->offset);
	}
}
