<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Service;

/**
 * Resolves country + state/province into a regional LegalFrameworkRule.
 */
final class LegalFrameworkRegistry
{
	/** @var list<string> */
	private const EU_EEA_COUNTRIES = [
		'AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR', 'DE', 'GR', 'HU', 'IE',
		'IT', 'LV', 'LT', 'LU', 'MT', 'NL', 'PL', 'PT', 'RO', 'SK', 'SI', 'ES', 'SE',
		'IS', 'LI', 'NO',
	];

	public function resolve(GeoLocation $geo, ?string $override = null): LegalFrameworkRule
	{
		if (null !== $override && '' !== trim($override)) {
			return $this->byId(strtolower(trim($override)), $geo->country);
		}

		$country = null !== $geo->country ? strtoupper($geo->country) : null;
		$region = null !== $geo->region ? strtoupper($geo->region) : null;

		if (null === $country) {
			return $this->byId('default', null);
		}

		if (in_array($country, self::EU_EEA_COUNTRIES, true)) {
			return $this->byId('gdpr', $country);
		}

		if ('GB' === $country) {
			return $this->byId('uk_gdpr', $country);
		}

		if ('CH' === $country) {
			return $this->byId('fadp', $country);
		}

		if ('BR' === $country) {
			return $this->byId('lgpd', $country);
		}

		if ('CA' === $country) {
			return 'QC' === $region ? $this->byId('ca_qc', $country) : $this->byId('pipeda', $country);
		}

		if ('US' === $country) {
			return match ($region) {
				'CA' => $this->byId('us_ca', $country),
				'VA' => $this->byId('us_va', $country),
				'CO' => $this->byId('us_co', $country),
				'UT' => $this->byId('us_ut', $country),
				'CT' => $this->byId('us_ct', $country),
				default => $this->byId('us_nat', $country),
			};
		}

		return $this->byId('default', $country);
	}

	public function byId(string $id, ?string $country = null): LegalFrameworkRule
	{
		return match ($id) {
			'gdpr' => new LegalFrameworkRule(
				id: 'gdpr',
				label: 'EU/EEA GDPR & ePrivacy',
				consentModel: 'opt_in',
				gpcMandatory: false,
				requireEqualProminence: true,
				requireDoNotSellLink: false,
				defaultRetentionDays: 'FR' === $country ? 180 : 365,
				gppSectionId: 2,
				enableTcfApi: true,
				enableUspApi: false,
			),
			'uk_gdpr' => new LegalFrameworkRule(
				id: 'uk_gdpr',
				label: 'UK GDPR & PECR',
				consentModel: 'opt_in',
				gpcMandatory: false,
				requireEqualProminence: true,
				requireDoNotSellLink: false,
				defaultRetentionDays: 365,
				gppSectionId: 2,
				enableTcfApi: true,
				enableUspApi: false,
			),
			'fadp' => new LegalFrameworkRule(
				id: 'fadp',
				label: 'Swiss FADP',
				consentModel: 'opt_in',
				gpcMandatory: false,
				requireEqualProminence: true,
				requireDoNotSellLink: false,
				defaultRetentionDays: 365,
				gppSectionId: 2,
				enableTcfApi: true,
				enableUspApi: false,
			),
			'lgpd' => new LegalFrameworkRule(
				id: 'lgpd',
				label: 'Brazil LGPD',
				consentModel: 'opt_in',
				gpcMandatory: false,
				requireEqualProminence: true,
				requireDoNotSellLink: false,
				defaultRetentionDays: 365,
			),
			'ca_qc' => new LegalFrameworkRule(
				id: 'ca_qc',
				label: 'Quebec Law 25',
				consentModel: 'opt_in',
				gpcMandatory: false,
				requireEqualProminence: true,
				requireDoNotSellLink: false,
				defaultRetentionDays: 365,
			),
			'pipeda' => new LegalFrameworkRule(
				id: 'pipeda',
				label: 'Canada PIPEDA',
				consentModel: 'opt_in',
				gpcMandatory: false,
				requireEqualProminence: false,
				requireDoNotSellLink: false,
				defaultRetentionDays: 365,
			),
			'us_ca', 'ccpa' => new LegalFrameworkRule(
				id: 'us_ca',
				label: 'California CCPA / CPRA',
				consentModel: 'opt_out',
				gpcMandatory: true,
				requireEqualProminence: true,
				requireDoNotSellLink: true,
				defaultRetentionDays: 365,
				gppSectionId: 8,
				enableTcfApi: false,
				enableUspApi: true,
			),
			'us_va' => new LegalFrameworkRule(
				id: 'us_va',
				label: 'Virginia VCDPA',
				consentModel: 'opt_out',
				gpcMandatory: false,
				requireEqualProminence: false,
				requireDoNotSellLink: true,
				defaultRetentionDays: 365,
				gppSectionId: 9,
				enableTcfApi: false,
				enableUspApi: true,
			),
			'us_co' => new LegalFrameworkRule(
				id: 'us_co',
				label: 'Colorado CPA',
				consentModel: 'opt_out',
				gpcMandatory: true,
				requireEqualProminence: false,
				requireDoNotSellLink: true,
				defaultRetentionDays: 365,
				gppSectionId: 10,
				enableTcfApi: false,
				enableUspApi: true,
			),
			'us_ut' => new LegalFrameworkRule(
				id: 'us_ut',
				label: 'Utah UCPA',
				consentModel: 'opt_out',
				gpcMandatory: false,
				requireEqualProminence: false,
				requireDoNotSellLink: true,
				defaultRetentionDays: 365,
				gppSectionId: 11,
				enableTcfApi: false,
				enableUspApi: true,
			),
			'us_ct' => new LegalFrameworkRule(
				id: 'us_ct',
				label: 'Connecticut CTDPA',
				consentModel: 'opt_out',
				gpcMandatory: true,
				requireEqualProminence: false,
				requireDoNotSellLink: true,
				defaultRetentionDays: 365,
				gppSectionId: 12,
				enableTcfApi: false,
				enableUspApi: true,
			),
			'us_nat' => new LegalFrameworkRule(
				id: 'us_nat',
				label: 'US National Privacy',
				consentModel: 'opt_out',
				gpcMandatory: true,
				requireEqualProminence: false,
				requireDoNotSellLink: true,
				defaultRetentionDays: 365,
				gppSectionId: 7,
				enableTcfApi: false,
				enableUspApi: true,
			),
			default => new LegalFrameworkRule(
				id: 'default',
				label: 'Global Default (Opt-In)',
				consentModel: 'opt_in',
				gpcMandatory: false,
				requireEqualProminence: true,
				requireDoNotSellLink: false,
				defaultRetentionDays: 365,
			),
		};
	}
}
