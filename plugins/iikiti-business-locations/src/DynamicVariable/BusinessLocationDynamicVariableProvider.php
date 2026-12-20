<?php

declare(strict_types=1);

namespace iikiti\Extension\BusinessLocations\DynamicVariable;

use iikiti\CMS\Cache\Tag\CacheTag;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Web\DynamicVariable\DynamicVariableDefinition;
use iikiti\CMS\Web\DynamicVariable\DynamicVariableProviderInterface;
use iikiti\CMS\Web\DynamicVariable\DynamicVariableResolutionResult;
use iikiti\Extension\BusinessLocations\Admin\BusinessLocationsAdminExtension;
use iikiti\Extension\BusinessLocations\Entity\Business;
use iikiti\Extension\BusinessLocations\Repository\BusinessRepository;

/**
 * Provides `{{business.*}}` dynamic variables for the block editor and
 * batched render-time resolution with cache tags.
 */
final readonly class BusinessLocationDynamicVariableProvider implements DynamicVariableProviderInterface
{
	public function __construct(
		private BusinessRepository $businesses,
		private ?PluginActivationChecker $activationChecker = null,
		private ?CacheTag $cacheTag = null,
	) {
	}

	public function getNamespace(): string
	{
		return 'business';
	}

	public function definitionsForSite(?Site $site): array
	{
		if (null !== $site && null !== $this->activationChecker && !$this->activationChecker->isActiveForSite(BusinessLocationsAdminExtension::PLUGIN_SLUG, $site)) {
			return [];
		}
		$siteId = null !== $site ? (int) ($site->getId() ?? 0) : 0;
		$all = $siteId > 0 ? $this->businesses->findForSite($siteId) : [];

		$primary = $all[0] ?? null;
		foreach ($all as $candidate) {
			if ($candidate->isPrimary()) {
				$primary = $candidate;
				break;
			}
		}

		$defs = $this->definitionsForPrefix('primary', 'Primary Business', $primary);
		foreach ($all as $biz) {
			$slug = $biz->getSlug();
			if ('' === $slug) {
				continue;
			}
			foreach ($this->definitionsForPrefix($slug, 'Business: '.$biz->getCompanyName(), $biz) as $def) {
				$defs[] = $def;
			}
		}

		return $defs;
	}

	public function resolveBatch(array $requests, ?Site $site): DynamicVariableResolutionResult
	{
		if (null !== $site && null !== $this->activationChecker && !$this->activationChecker->isActiveForSite(BusinessLocationsAdminExtension::PLUGIN_SLUG, $site)) {
			return new DynamicVariableResolutionResult();
		}
		$siteId = null !== $site ? (int) ($site->getId() ?? 0) : 0;
		if ($siteId < 1 || [] === $requests) {
			return new DynamicVariableResolutionResult();
		}

		$all = $this->businesses->findForSite($siteId);
		if ([] === $all) {
			return new DynamicVariableResolutionResult();
		}

		$primary = $all[0];
		$bySlug = [];
		foreach ($all as $biz) {
			if ($biz->isPrimary()) {
				$primary = $biz;
			}
			$bySlug[strtolower($biz->getSlug())] = $biz;
		}

		$values = [];
		$htmlTokens = [];
		foreach ($requests as $req) {
			$parts = explode('.', $req['key'], 2);
			if (2 !== count($parts)) {
				continue;
			}
			[$target, $field] = $parts;
			$biz = 'primary' === $target ? $primary : ($bySlug[strtolower($target)] ?? null);
			if (null === $biz) {
				continue;
			}
			[$val, $isHtml] = $this->extractFieldValue($biz, $field, $req['format']);
			if (null !== $val) {
				$values[$req['token']] = $val;
				if ($isHtml) {
					$htmlTokens[$req['token']] = true;
				}
			}
		}

		$tag = null !== $this->cacheTag ?
			$this->cacheTag->listing($siteId, 'businesses') :
			'list_'.$siteId.'_businesses';

		return new DynamicVariableResolutionResult($values, $htmlTokens, [$tag]);
	}

	/**
	 * @return list<DynamicVariableDefinition>
	 */
	private function definitionsForPrefix(string $prefix, string $group, ?Business $biz): array
	{
		$defs = [
			new DynamicVariableDefinition('business', $prefix.'.name', 'Company Name', $group, 'Display company name', ['plain', 'microdata'], $biz?->getCompanyName() ?? ''),
			new DynamicVariableDefinition('business', $prefix.'.legal_name', 'Legal Name', $group, 'Registered legal name', ['plain', 'microdata'], $biz?->getLegalName() ?? ''),
			new DynamicVariableDefinition('business', $prefix.'.abbreviation', 'Company Abbreviation', $group, 'Short company abbreviation', ['plain'], $biz?->getAbbreviation() ?? ''),
			new DynamicVariableDefinition('business', $prefix.'.dba_name', 'DBA / Brand Name', $group, 'Doing-business-as name', ['plain'], $biz?->getDbaName() ?? ''),
			new DynamicVariableDefinition('business', $prefix.'.phone', 'Primary Phone', $group, 'Primary phone number', ['plain', 'tel', 'microdata'], $biz?->getPrimaryPhone() ?? ''),
			new DynamicVariableDefinition('business', $prefix.'.email', 'Primary Email', $group, 'Primary email address', ['plain', 'mailto', 'microdata'], $biz?->getPrimaryEmail() ?? ''),
			new DynamicVariableDefinition('business', $prefix.'.address', 'Address', $group, 'Formatted postal address', ['plain', 'address_inline', 'address_multiline', 'microdata']),
			new DynamicVariableDefinition('business', $prefix.'.website', 'Website URL', $group, 'Primary website URL', ['plain'], $biz?->getWebsiteUrl() ?? ''),
		];

		if (null !== $biz) {
			foreach ($biz->getCustomFields() as $cf) {
				$defs[] = new DynamicVariableDefinition(
					'business',
					$prefix.'.custom.'.$cf['key'],
					$cf['label'],
					$group,
					'Custom business field',
					['plain'],
					$cf['value'],
				);
			}
		}

		return $defs;
	}

	/**
	 * @return array{0: ?string, 1: bool}
	 */
	private function extractFieldValue(Business $biz, string $field, ?string $format): array
	{
		$fmt = null !== $format ? strtolower(trim($format)) : 'plain';

		if (str_starts_with($field, 'custom.')) {
			$customKey = substr($field, 7);
			foreach ($biz->getCustomFields() as $cf) {
				if ($cf['key'] === $customKey) {
					return [$cf['value'], false];
				}
			}

			return [null, false];
		}

		return match ($field) {
			'name' => 'microdata' === $fmt ?
				['<span itemprop="name">'.htmlspecialchars($biz->getCompanyName(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'</span>', true] :
				[$biz->getCompanyName(), false],
			'legal_name' => 'microdata' === $fmt ?
				['<span itemprop="legalName">'.htmlspecialchars($biz->getLegalName(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'</span>', true] :
				[$biz->getLegalName(), false],
			'abbreviation' => [$biz->getAbbreviation(), false],
			'dba_name' => [$biz->getDbaName(), false],
			'description' => [$biz->getDescription(), false],
			'website' => [$biz->getWebsiteUrl(), false],
			'phone' => self::formatPhone($biz->getPrimaryPhone(), $fmt),
			'email' => self::formatEmail($biz->getPrimaryEmail(), $fmt),
			'address' => self::formatAddress($biz->getAddress(), $fmt),
			default => [null, false],
		};
	}

	/** @return array{0: string, 1: bool} */
	public static function formatPhone(string $phone, string $fmt): array
	{
		if ('' === $phone) {
			return ['', false];
		}
		$esc = htmlspecialchars($phone, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		$tel = preg_replace('/[^+0-9]/', '', $phone) ?? $phone;
		if ('tel' === $fmt) {
			return ['<a href="tel:'.htmlspecialchars($tel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'">'.$esc.'</a>', true];
		}
		if ('microdata' === $fmt) {
			return ['<a href="tel:'.htmlspecialchars($tel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'" itemprop="telephone">'.$esc.'</a>', true];
		}

		return [$phone, false];
	}

	/** @return array{0: string, 1: bool} */
	public static function formatEmail(string $email, string $fmt): array
	{
		if ('' === $email) {
			return ['', false];
		}
		$esc = htmlspecialchars($email, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		if ('mailto' === $fmt) {
			return ['<a href="mailto:'.$esc.'">'.$esc.'</a>', true];
		}
		if ('microdata' === $fmt) {
			return ['<a href="mailto:'.$esc.'" itemprop="email">'.$esc.'</a>', true];
		}

		return [$email, false];
	}

	/**
	 * @param array<string, string> $address
	 *
	 * @return array{0: string, 1: bool}
	 */
	public static function formatAddress(array $address, string $fmt): array
	{
		if ([] === $address) {
			return ['', false];
		}
		$lines = array_values(array_filter([
			$address['streetAddress'] ?? '',
			$address['streetAddress2'] ?? '',
			trim(implode(', ', array_filter([
				$address['addressLocality'] ?? '',
				trim(($address['addressRegion'] ?? '').' '.($address['postalCode'] ?? '')),
			], static fn (string $v): bool => '' !== $v))),
			$address['addressCountry'] ?? '',
		], static fn (string $v): bool => '' !== $v));

		if ('address_multiline' === $fmt) {
			$escaped = array_map(static fn (string $l): string => htmlspecialchars($l, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), $lines);

			return ['<address>'.implode('<br>', $escaped).'</address>', true];
		}
		if ('microdata' === $fmt) {
			$parts = [];
			foreach (['streetAddress', 'addressLocality', 'addressRegion', 'postalCode', 'addressCountry'] as $k) {
				if ('' !== ($address[$k] ?? '')) {
					$parts[] = '<span itemprop="'.$k.'">'.htmlspecialchars($address[$k], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'</span>';
				}
			}

			return ['<address itemprop="address" itemscope itemtype="https://schema.org/PostalAddress">'.implode(', ', $parts).'</address>', true];
		}

		$formatted = $address['formattedAddress'] ?? '';

		return ['' !== $formatted ? $formatted : implode(', ', $lines), false];
	}
}
