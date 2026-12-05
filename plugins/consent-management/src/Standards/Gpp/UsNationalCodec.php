<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Standards\Gpp;

/**
 * IAB GPP US National Privacy String v1 codec (Section 7: usnat).
 */
final class UsNationalCodec
{
	public const SECTION_ID = 7;
	public const VERSION = 1;

	/**
	 * @param array{
	 *   saleOptOut?:int,
	 *   sharingOptOut?:int,
	 *   targetedAdvertisingOptOut?:int,
	 *   gpc?:bool
	 * } $data
	 */
	public static function encode(array $data): string
	{
		$saleOptOut = $data['saleOptOut'] ?? 2;
		$sharingOptOut = $data['sharingOptOut'] ?? 2;
		$targetedAdOptOut = $data['targetedAdvertisingOptOut'] ?? 2;
		$gpc = $data['gpc'] ?? false;

		$core = new BitWriter();
		$core->writeInt(self::VERSION, 6);
		$core->writeInt(1, 2); // SharingNotice: Yes
		$core->writeInt(1, 2); // SaleOptOutNotice: Yes
		$core->writeInt(1, 2); // SharingOptOutNotice: Yes
		$core->writeInt(1, 2); // TargetedAdvertisingOptOutNotice: Yes
		$core->writeInt(0, 2); // SensitiveDataProcessingOptOutNotice: N/A
		$core->writeInt(0, 2); // SensitiveDataLimitUseNotice: N/A
		$core->writeInt($saleOptOut, 2);
		$core->writeInt($sharingOptOut, 2);
		$core->writeInt($targetedAdOptOut, 2);
		// SensitiveDataProcessing (12 x 2 bits = 24 bits)
		for ($i = 0; $i < 12; ++$i) {
			$core->writeInt(0, 2);
		}
		// KnownChildSensitiveDataConsents (2 x 2 bits = 4 bits)
		$core->writeInt(0, 2);
		$core->writeInt(0, 2);
		$core->writeInt(0, 2); // PersonalDataConsents
		$core->writeInt(2, 2); // MspaCoveredTransaction: No
		$core->writeInt(0, 2); // MspaOptOutOptionMode
		$core->writeInt(0, 2); // MspaServiceProviderMode

		// GPC subsection: SubsectionType=1 (2 bits) + Gpc (1 bit)
		$gpcWriter = new BitWriter();
		$gpcWriter->writeInt(1, 2);
		$gpcWriter->writeBool($gpc);

		return $core->toBase64Url().'.'.$gpcWriter->toBase64Url();
	}

	/**
	 * @return array{version:int,saleOptOut:int,sharingOptOut:int,targetedAdvertisingOptOut:int,gpc:bool}
	 */
	public static function decode(string $section): array
	{
		$parts = explode('.', $section);
		$reader = BitReader::fromBase64Url($parts[0]);
		$version = $reader->readInt(6);
		for ($i = 0; $i < 6; ++$i) {
			$reader->readInt(2); // notices
		}
		$saleOptOut = $reader->readInt(2);
		$sharingOptOut = $reader->readInt(2);
		$targetedAdOptOut = $reader->readInt(2);

		$gpc = false;
		if (isset($parts[1]) && '' !== $parts[1]) {
			$gpcReader = BitReader::fromBase64Url($parts[1]);
			$subType = $gpcReader->readInt(2);
			if (1 === $subType) {
				$gpc = $gpcReader->readBool();
			}
		}

		return [
			'version' => $version,
			'saleOptOut' => $saleOptOut,
			'sharingOptOut' => $sharingOptOut,
			'targetedAdvertisingOptOut' => $targetedAdOptOut,
			'gpc' => $gpc,
		];
	}
}
