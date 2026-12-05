<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Standards\Gpp;

/**
 * IAB TCF v2.2 Core String encoder/decoder (GPP Section 2: tcfeuv2).
 *
 * Emission is gated on a valid registered CMP ID (`cmpId > 0`).
 */
final class TcfEuV2Codec
{
	public const SECTION_ID = 2;
	public const TCF_VERSION = 2;
	public const TCF_POLICY_VERSION = 4;

	/**
	 * @param array{
	 *   cmpId:int,
	 *   cmpVersion?:int,
	 *   consentScreen?:int,
	 *   consentLanguage?:string,
	 *   vendorListVersion?:int,
	 *   createdDeciseconds?:int,
	 *   lastUpdatedDeciseconds?:int,
	 *   purposeConsents?:list<int>,
	 *   purposeLegitimateInterests?:list<int>,
	 *   specialFeatureOptins?:list<int>,
	 *   vendorConsents?:list<int>,
	 *   vendorLegitimateInterests?:list<int>,
	 *   isServiceSpecific?:bool,
	 *   useNonStandardTexts?:bool,
	 *   purposeOneTreatment?:bool,
	 *   publisherCc?:string
	 * } $data
	 */
	public static function encode(array $data): ?string
	{
		$cmpId = $data['cmpId'];
		if ($cmpId <= 0) {
			return null;
		}

		$nowDeci = (int) floor(microtime(true) * 10);
		$created = $data['createdDeciseconds'] ?? $nowDeci;
		$updated = $data['lastUpdatedDeciseconds'] ?? $created;

		$writer = new BitWriter();
		$writer->writeInt(self::TCF_VERSION, 6);
		$writer->writeInt($created, 36);
		$writer->writeInt($updated, 36);
		$writer->writeInt($cmpId, 12);
		$writer->writeInt($data['cmpVersion'] ?? 1, 12);
		$writer->writeInt($data['consentScreen'] ?? 1, 6);
		$writer->writeTwoCharLang($data['consentLanguage'] ?? 'EN');
		$writer->writeInt($data['vendorListVersion'] ?? 1, 12);
		$writer->writeInt(self::TCF_POLICY_VERSION, 6);
		$writer->writeBool($data['isServiceSpecific'] ?? true);
		$writer->writeBool($data['useNonStandardTexts'] ?? false);

		$specialFeatures = array_flip($data['specialFeatureOptins'] ?? []);
		for ($i = 1; $i <= 12; ++$i) {
			$writer->writeBool(isset($specialFeatures[$i]));
		}

		$purposeConsents = array_flip($data['purposeConsents'] ?? []);
		for ($i = 1; $i <= 24; ++$i) {
			$writer->writeBool(isset($purposeConsents[$i]));
		}

		$purposeLi = array_flip($data['purposeLegitimateInterests'] ?? []);
		for ($i = 1; $i <= 24; ++$i) {
			$writer->writeBool(isset($purposeLi[$i]));
		}

		$writer->writeBool($data['purposeOneTreatment'] ?? false);
		$writer->writeTwoCharLang($data['publisherCc'] ?? 'AA');

		// Vendor Consents (BitField)
		$vendorConsents = array_values(array_unique(array_filter($data['vendorConsents'] ?? [], static fn (int $id): bool => $id > 0)));
		$maxVendorConsent = [] !== $vendorConsents ? max($vendorConsents) : 0;
		$writer->writeInt($maxVendorConsent, 16);
		$writer->writeBool(false); // 0 = BitField
		$vcMap = array_flip($vendorConsents);
		for ($id = 1; $id <= $maxVendorConsent; ++$id) {
			$writer->writeBool(isset($vcMap[$id]));
		}

		// Vendor Legitimate Interests (BitField)
		$vendorLi = array_values(array_unique(array_filter($data['vendorLegitimateInterests'] ?? [], static fn (int $id): bool => $id > 0)));
		$maxVendorLi = [] !== $vendorLi ? max($vendorLi) : 0;
		$writer->writeInt($maxVendorLi, 16);
		$writer->writeBool(false); // 0 = BitField
		$vliMap = array_flip($vendorLi);
		for ($id = 1; $id <= $maxVendorLi; ++$id) {
			$writer->writeBool(isset($vliMap[$id]));
		}

		// NumPubRestrictions = 0
		$writer->writeInt(0, 12);

		return $writer->toBase64Url();
	}

	/**
	 * @return array{
	 *   version:int,
	 *   cmpId:int,
	 *   cmpVersion:int,
	 *   consentLanguage:string,
	 *   vendorListVersion:int,
	 *   tcfPolicyVersion:int,
	 *   purposeConsents:list<int>,
	 *   vendorConsents:list<int>
	 * }
	 */
	public static function decode(string $tcString): array
	{
		$core = explode('.', $tcString)[0];
		$reader = BitReader::fromBase64Url($core);

		$version = $reader->readInt(6);
		$reader->readInt(36); // created
		$reader->readInt(36); // lastUpdated
		$cmpId = $reader->readInt(12);
		$cmpVersion = $reader->readInt(12);
		$reader->readInt(6); // consentScreen
		$lang = $reader->readTwoCharLang();
		$vendorListVersion = $reader->readInt(12);
		$tcfPolicyVersion = $reader->readInt(6);
		$reader->readBool(); // isServiceSpecific
		$reader->readBool(); // useNonStandardTexts

		for ($i = 1; $i <= 12; ++$i) {
			$reader->readBool(); // specialFeatures
		}

		$purposeConsents = [];
		for ($i = 1; $i <= 24; ++$i) {
			if ($reader->readBool()) {
				$purposeConsents[] = $i;
			}
		}

		for ($i = 1; $i <= 24; ++$i) {
			$reader->readBool(); // purposeLI
		}

		$reader->readBool(); // purposeOneTreatment
		$reader->readTwoCharLang(); // publisherCc

		$maxVendorId = $reader->readInt(16);
		$isRange = $reader->readBool();
		$vendorConsents = [];
		if (!$isRange) {
			for ($id = 1; $id <= $maxVendorId; ++$id) {
				if ($reader->readBool()) {
					$vendorConsents[] = $id;
				}
			}
		}

		return [
			'version' => $version,
			'cmpId' => $cmpId,
			'cmpVersion' => $cmpVersion,
			'consentLanguage' => $lang,
			'vendorListVersion' => $vendorListVersion,
			'tcfPolicyVersion' => $tcfPolicyVersion,
			'purposeConsents' => $purposeConsents,
			'vendorConsents' => $vendorConsents,
		];
	}
}
