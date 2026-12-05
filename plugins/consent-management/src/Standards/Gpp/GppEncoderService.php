<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Standards\Gpp;

use iikiti\CMS\Consent\ConsentCategory;
use iikiti\Extension\ConsentManagement\Service\LegalFrameworkRule;

/**
 * Canonical server-side IAB GPP, TCF v2.2, and USP string encoder.
 */
final class GppEncoderService
{
	/**
	 * @param array<string,bool>         $categories
	 * @param array<int,bool>            $vendors
	 * @param array{gpc?:bool,dnt?:bool} $signals
	 * @param array<string,mixed>        $config
	 *
	 * @return array{gppString:?string,tcString:?string,uspString:?string}
	 */
	public function encode(
		LegalFrameworkRule $rule,
		array $categories,
		array $vendors,
		array $signals,
		array $config = [],
	): array {
		$marketingAllowed = true === ($categories[ConsentCategory::MARKETING] ?? false);
		$analyticsAllowed = true === ($categories[ConsentCategory::ANALYTICS] ?? false);
		$gpc = true === ($signals['gpc'] ?? false);

		// Mandatory GPC auto-opt-out in US jurisdictions
		$optedOutOfSale = !$marketingAllowed || ($rule->gpcMandatory && $gpc);

		$uspString = $rule->enableUspApi ?
			UspStringCodec::encode(true, $optedOutOfSale) :
			null;

		$tcString = null;
		$sectionIds = [];
		$sectionPayloads = [];

		if (2 === $rule->gppSectionId) {
			$cmpId = (int) ($config['tcf_cmp_id'] ?? 0);
			if ($cmpId > 0) {
				$purposes = [];
				if ($analyticsAllowed || $marketingAllowed) {
					$purposes[] = 1;
				}
				if ($analyticsAllowed) {
					$purposes = [...$purposes, 7, 8, 9, 10];
				}
				if ($marketingAllowed) {
					$purposes = [...$purposes, 2, 3, 4];
				}
				$consentedVendors = array_keys(array_filter($vendors));
				$encodedTc = TcfEuV2Codec::encode([
					'cmpId' => $cmpId,
					'cmpVersion' => (int) ($config['tcf_cmp_version'] ?? 1),
					'vendorListVersion' => (int) ($config['tcf_gvl_version'] ?? 1),
					'purposeConsents' => array_values(array_unique($purposes)),
					'vendorConsents' => $consentedVendors,
				]);
				if (null !== $encodedTc) {
					$tcString = $encodedTc;
					$sectionIds[] = TcfEuV2Codec::SECTION_ID;
					$sectionPayloads[] = $encodedTc;
				}
			}
		} elseif (UsNationalCodec::SECTION_ID === $rule->gppSectionId) {
			$optOutCode = $optedOutOfSale ? 1 : 2;
			$sectionIds[] = UsNationalCodec::SECTION_ID;
			$sectionPayloads[] = UsNationalCodec::encode([
				'saleOptOut' => $optOutCode,
				'sharingOptOut' => $optOutCode,
				'targetedAdvertisingOptOut' => $optOutCode,
				'gpc' => $gpc,
			]);
		} elseif (null !== $rule->gppSectionId && $rule->gppSectionId >= 8 && $rule->gppSectionId <= 12) {
			$optOutCode = $optedOutOfSale ? 1 : 2;
			$sectionIds[] = $rule->gppSectionId;
			$sectionPayloads[] = UsStateCodec::encode($rule->gppSectionId, [
				'saleOptOut' => $optOutCode,
				'sharingOptOut' => $optOutCode,
				'targetedAdvertisingOptOut' => $optOutCode,
				'gpc' => $gpc,
			]);
		}

		$gppString = null;
		if ([] !== $sectionIds) {
			$header = GppHeaderCodec::encode($sectionIds);
			$gppString = $header.'~'.implode('~', $sectionPayloads);
		}

		return [
			'gppString' => $gppString,
			'tcString' => $tcString,
			'uspString' => $uspString,
		];
	}
}
