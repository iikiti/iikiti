<?php

declare(strict_types=1);

namespace iikiti\Extension\GeoRouting\Service;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Geo\GeoLocation;
use iikiti\CMS\Service\LocaleResolver;
use iikiti\Extension\EcommerceCore\Entity\Currency;
use iikiti\Extension\EcommerceCore\Repository\CurrencyRepository;
use iikiti\Extension\GeoRouting\Entity\GeoRoutingRule;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;

/**
 * Computes privacy-safe locale and currency suggestions for a visitor request.
 *
 * Safe for Consumer nodes: skips local DB reads (`CurrencyRepository`, `GeoRuleCache`)
 * when `application_role === 'consumer'`.
 */
final readonly class GeoSuggestionService
{
	/** @var array<string, string> */
	private const array DEFAULT_COUNTRY_LOCALES = [
		'US' => 'en-US',
		'CA' => 'en-CA',
		'GB' => 'en-GB',
		'AU' => 'en-AU',
		'NZ' => 'en-NZ',
		'FR' => 'fr-FR',
		'DE' => 'de-DE',
		'ES' => 'es-ES',
		'IT' => 'it-IT',
		'NL' => 'nl-NL',
		'PT' => 'pt-PT',
		'BR' => 'pt-BR',
		'MX' => 'es-MX',
		'JP' => 'ja-JP',
		'KR' => 'ko-KR',
	];

	/** @var array<string, string> */
	private const array DEFAULT_COUNTRY_CURRENCIES = [
		'US' => 'USD',
		'CA' => 'CAD',
		'GB' => 'GBP',
		'AU' => 'AUD',
		'NZ' => 'NZD',
		'JP' => 'JPY',
		'CH' => 'CHF',
		'SE' => 'SEK',
		'NO' => 'NOK',
		'DK' => 'DKK',
		'PL' => 'PLN',
		'MX' => 'MXN',
		'BR' => 'BRL',
		'KR' => 'KRW',
	];

	public function __construct(
		private GeoSiteSettings $siteSettings,
		private GeoRuleCache $ruleCache,
		private GeoRuleMatcher $matcher,
		private LocaleResolver $localeResolver,
		#[Autowire('%application_role%')]
		private string $applicationRole = 'api',
		private ?Security $security = null,
		private ?CurrencyRepository $currencyRepository = null,
	) {
	}

	/**
	 * @return array{
	 *     suggestedLocale: ?string,
	 *     suggestedCurrency: ?string,
	 *     currentLocale: string,
	 *     currentCurrency: ?string,
	 *     shouldSuggest: bool,
	 *     bannerMessage: ?string,
	 *     matchedRuleId: ?int,
	 *     targetUrl: ?string,
	 * }
	 */
	public function suggest(?Site $site, Request $request, GeoLocation $geo): array
	{
		$currentLocale = str_replace('_', '-', $request->getLocale());
		$currentCurrency = $this->resolveCurrentCurrency($request);

		if ($geo->isEmpty() || null === $site || null === $site->getId() || 'consumer' === $this->applicationRole) {
			return [
				'suggestedLocale' => null,
				'suggestedCurrency' => null,
				'currentLocale' => $currentLocale,
				'currentCurrency' => $currentCurrency,
				'shouldSuggest' => false,
				'bannerMessage' => null,
				'matchedRuleId' => null,
				'targetUrl' => null,
			];
		}

		$siteId = (int) $site->getId();
		$settings = $this->siteSettings->forSite($site);
		$compiled = $this->ruleCache->getCompiledForSite($siteId);
		$matchedRule = $this->matcher->match($compiled, $request->getPathInfo(), $geo, [GeoRoutingRule::ACTION_SUGGEST]);

		$country = strtoupper((string) $geo->country);
		$user = $this->security?->getUser();
		$userPreferredLocale = $user instanceof User ? $user->getPreferredLocale()?->getTag() : null;

		$explicitLocale = is_string($matchedRule['suggestedLocale'] ?? null) ?
			$matchedRule['suggestedLocale'] :
			($settings['countryLocaleMap'][$country] ?? null);
		$candidateLocale = $explicitLocale ?? (self::DEFAULT_COUNTRY_LOCALES[$country] ?? null);

		$suggestedLocale = $this->validateLocaleCandidate($candidateLocale, $site, $currentLocale, $userPreferredLocale, null !== $explicitLocale);

		$candidateCurrency = is_string($matchedRule['suggestedCurrency'] ?? null) ?
			$matchedRule['suggestedCurrency'] :
			($settings['countryCurrencyMap'][$country] ?? (self::DEFAULT_COUNTRY_CURRENCIES[$country] ?? ($geo->isEu ? 'EUR' : null)));

		$suggestedCurrency = $this->validateCurrencyCandidate($candidateCurrency, $siteId, $currentCurrency);

		$shouldSuggest = null !== $suggestedLocale || null !== $suggestedCurrency;
		$bannerMessage = $shouldSuggest ?
			(is_string($matchedRule['bannerMessage'] ?? null) ? $matchedRule['bannerMessage'] : $settings['bannerMessage']) :
			null;

		return [
			'suggestedLocale' => $suggestedLocale,
			'suggestedCurrency' => $suggestedCurrency,
			'currentLocale' => $currentLocale,
			'currentCurrency' => $currentCurrency,
			'shouldSuggest' => $shouldSuggest,
			'bannerMessage' => $bannerMessage,
			'matchedRuleId' => is_int($matchedRule['id'] ?? null) ? $matchedRule['id'] : null,
			'targetUrl' => is_string($matchedRule['targetUrl'] ?? null) ? $matchedRule['targetUrl'] : null,
		];
	}

	private function validateLocaleCandidate(?string $candidate, Site $site, string $currentLocale, ?string $userPreferred, bool $isExplicit = false): ?string
	{
		if (null === $candidate || '' === trim($candidate)) {
			return null;
		}
		$candidate = str_replace('_', '-', trim($candidate));

		if (0 === strcasecmp($candidate, $currentLocale)) {
			return null;
		}
		if (null !== $userPreferred && 0 === strcasecmp($candidate, $userPreferred)) {
			return null;
		}

		$available = $site->getSupportedContentLocales() ?? [];
		if ([] === $available) {
			// On single-locale sites (no configured supportedContentLocales), never
			// suggest unconfigured default locales.
			return $isExplicit ? $candidate : null;
		}

		try {
			if (!$this->localeResolver->isLocaleAllowed($candidate, $available)) {
				return null;
			}
		} catch (\Throwable) {
			return null;
		}

		return $candidate;
	}

	private function validateCurrencyCandidate(?string $candidate, int $siteId, ?string $currentCurrency): ?string
	{
		if (null === $candidate || 1 !== preg_match('/^[A-Z]{3}$/D', strtoupper($candidate))) {
			return null;
		}
		$candidate = strtoupper($candidate);

		if (null !== $currentCurrency && $candidate === $currentCurrency) {
			return null;
		}

		if (null !== $this->currencyRepository) {
			$enabled = $this->currencyRepository->findOneBy([
				'siteId' => $siteId,
				'code' => $candidate,
				'enabled' => true,
			]);
			if (!$enabled instanceof Currency) {
				return null;
			}
		}

		return $candidate;
	}

	private function resolveCurrentCurrency(Request $request): ?string
	{
		$header = $request->headers->get('X-Currency');
		if (is_string($header) && 1 === preg_match('/^[A-Z]{3}$/D', strtoupper(trim($header)))) {
			return strtoupper(trim($header));
		}
		$cookie = $request->cookies->get('currency');
		if (is_string($cookie) && 1 === preg_match('/^[A-Z]{3}$/D', strtoupper(trim($cookie)))) {
			return strtoupper(trim($cookie));
		}

		return null;
	}
}
