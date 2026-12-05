<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Standards\Gpp;

/**
 * IAB GPP Header v1 codec (Type=3, Version=1, Fibonacci SectionIds).
 */
final class GppHeaderCodec
{
	public const TYPE = 3;
	public const VERSION = 1;

	/**
	 * @param list<int> $sectionIds
	 */
	public static function encode(array $sectionIds): string
	{
		$writer = new BitWriter();
		$writer->writeInt(self::TYPE, 6);
		$writer->writeInt(self::VERSION, 6);
		$writer->writeBits(FibonacciCodec::encodeRange($sectionIds));

		return $writer->toBase64Url();
	}

	/**
	 * @return array{type:int,version:int,sectionIds:list<int>}
	 */
	public static function decode(string $header): array
	{
		$reader = BitReader::fromBase64Url($header);
		$type = $reader->readInt(6);
		$version = $reader->readInt(6);
		$sectionIds = FibonacciCodec::decodeRange($reader);

		return [
			'type' => $type,
			'version' => $version,
			'sectionIds' => $sectionIds,
		];
	}
}
