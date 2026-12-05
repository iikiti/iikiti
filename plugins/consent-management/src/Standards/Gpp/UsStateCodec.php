<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Standards\Gpp;

/**
 * IAB GPP US State Privacy String v1 codec for Sections 8-12
 * (`usca`=8, `usva`=9, `usco`=10, `usut`=11, `usct`=12) with exact per-state
 * bit layouts per IAB GPP specification.
 */
final class UsStateCodec
{
	public const SECTION_USCA = 8;
	public const SECTION_USVA = 9;
	public const SECTION_USCO = 10;
	public const SECTION_USUT = 11;
	public const SECTION_USCT = 12;

	public const VERSION = 1;

	/**
	 * @param array{
	 *   saleOptOut?:int,
	 *   sharingOptOut?:int,
	 *   targetedAdvertisingOptOut?:int,
	 *   gpc?:bool
	 * } $data
	 */
	public static function encode(int $sectionId, array $data): string
	{
		$saleOptOut = $data['saleOptOut'] ?? 2;
		$sharingOptOut = $data['sharingOptOut'] ?? 2;
		$targetedAdOptOut = $data['targetedAdvertisingOptOut'] ?? 2;
		$gpc = $data['gpc'] ?? false;

		$core = new BitWriter();
		$core->writeInt(self::VERSION, 6);

		if (self::SECTION_USCA === $sectionId) {
			// USCA (8): 3 notices, SaleOptOut, SharingOptOut, SensitiveDataProcessing[9], KnownChild[2], PersonalData, MSPA[3]
			$core->writeInt(1, 2);
			$core->writeInt(1, 2);
			$core->writeInt(0, 2);
			$core->writeInt($saleOptOut, 2);
			$core->writeInt($sharingOptOut, 2);
			for ($i = 0; $i < 9; ++$i) {
				$core->writeInt(0, 2);
			}
			$core->writeInt(0, 2);
			$core->writeInt(0, 2);
			$core->writeInt(0, 2);
			$core->writeInt(2, 2);
			$core->writeInt(0, 2);
			$core->writeInt(0, 2);
		} elseif (self::SECTION_USCO === $sectionId) {
			// USCO (10): 3 notices, SaleOptOut, TargetedAdOptOut, SensitiveDataProcessing[7], KnownChild[1], MSPA[3]
			$core->writeInt(1, 2);
			$core->writeInt(1, 2);
			$core->writeInt(1, 2);
			$core->writeInt($saleOptOut, 2);
			$core->writeInt($targetedAdOptOut, 2);
			for ($i = 0; $i < 7; ++$i) {
				$core->writeInt(0, 2);
			}
			$core->writeInt(0, 2);
			$core->writeInt(2, 2);
			$core->writeInt(0, 2);
			$core->writeInt(0, 2);
		} elseif (self::SECTION_USUT === $sectionId) {
			// USUT (11): 4 notices (Sharing, Sale, TargetedAd, SensitiveData), SaleOptOut, TargetedAdOptOut, SensitiveDataProcessing[8], KnownChild[1], MSPA[3]
			$core->writeInt(1, 2);
			$core->writeInt(1, 2);
			$core->writeInt(1, 2);
			$core->writeInt(0, 2);
			$core->writeInt($saleOptOut, 2);
			$core->writeInt($targetedAdOptOut, 2);
			for ($i = 0; $i < 8; ++$i) {
				$core->writeInt(0, 2);
			}
			$core->writeInt(0, 2);
			$core->writeInt(2, 2);
			$core->writeInt(0, 2);
			$core->writeInt(0, 2);
		} elseif (self::SECTION_USCT === $sectionId) {
			// USCT (12): 3 notices, SaleOptOut, TargetedAdOptOut, SensitiveDataProcessing[8], KnownChild[3], MSPA[3]
			$core->writeInt(1, 2);
			$core->writeInt(1, 2);
			$core->writeInt(1, 2);
			$core->writeInt($saleOptOut, 2);
			$core->writeInt($targetedAdOptOut, 2);
			for ($i = 0; $i < 8; ++$i) {
				$core->writeInt(0, 2);
			}
			for ($i = 0; $i < 3; ++$i) {
				$core->writeInt(0, 2);
			}
			$core->writeInt(2, 2);
			$core->writeInt(0, 2);
			$core->writeInt(0, 2);
		} else {
			// USVA (9): 3 notices, SaleOptOut, TargetedAdOptOut, SensitiveDataProcessing[8], KnownChild[1], MSPA[3]
			$core->writeInt(1, 2);
			$core->writeInt(1, 2);
			$core->writeInt(1, 2);
			$core->writeInt($saleOptOut, 2);
			$core->writeInt($targetedAdOptOut, 2);
			for ($i = 0; $i < 8; ++$i) {
				$core->writeInt(0, 2);
			}
			$core->writeInt(0, 2);
			$core->writeInt(2, 2);
			$core->writeInt(0, 2);
			$core->writeInt(0, 2);
		}

		if (in_array($sectionId, [self::SECTION_USCA, self::SECTION_USCO, self::SECTION_USCT], true)) {
			$gpcWriter = new BitWriter();
			$gpcWriter->writeInt(1, 2);
			$gpcWriter->writeBool($gpc);

			return $core->toBase64Url().'.'.$gpcWriter->toBase64Url();
		}

		return $core->toBase64Url();
	}

	/**
	 * @return array{version:int,saleOptOut:int,secondaryOptOut:int,gpc:bool}
	 */
	public static function decode(int $sectionId, string $section): array
	{
		$parts = explode('.', $section);
		$reader = BitReader::fromBase64Url($parts[0]);
		$version = $reader->readInt(6);
		$noticeCount = self::SECTION_USUT === $sectionId ? 4 : 3;
		for ($i = 0; $i < $noticeCount; ++$i) {
			$reader->readInt(2);
		}
		$saleOptOut = $reader->readInt(2);
		$secondaryOptOut = $reader->readInt(2);

		$gpc = false;
		if (isset($parts[1]) && '' !== $parts[1]) {
			$gpcReader = BitReader::fromBase64Url($parts[1]);
			if (1 === $gpcReader->readInt(2)) {
				$gpc = $gpcReader->readBool();
			}
		}

		return [
			'version' => $version,
			'saleOptOut' => $saleOptOut,
			'secondaryOptOut' => $secondaryOptOut,
			'gpc' => $gpc,
		];
	}
}
