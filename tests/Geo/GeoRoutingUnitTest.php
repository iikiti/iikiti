<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Geo;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Geo\GeoLocation;
use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Model\PipelineNodeContext;
use iikiti\CMS\Security\Firewall\FirewallRequestContext;
use iikiti\CMS\Service\LocaleResolver;
use iikiti\Extension\ConsentManagement\Service\HeaderGeoLocationResolver;
use iikiti\Extension\Experiments\Service\PersonalizationRuleEvaluator;
use iikiti\Extension\Experiments\Service\VisitorContext;
use iikiti\Extension\GeoRouting\Firewall\FirewallGeoCondition;
use iikiti\Extension\GeoRouting\Pipeline\CheckCountryActionHandler;
use iikiti\Extension\GeoRouting\Pipeline\GeoRoutingPipelineProvider;
use iikiti\Extension\GeoRouting\Repository\GeoRoutingRuleRepository;
use iikiti\Extension\GeoRouting\Resolver\CompositeGeoResolver;
use iikiti\Extension\GeoRouting\Resolver\GeoAppSettings;
use iikiti\Extension\GeoRouting\Resolver\MaxMindMmdbGeoProvider;
use iikiti\Extension\GeoRouting\Resolver\TrustedHeaderGeoProvider;
use iikiti\Extension\GeoRouting\Service\GeoRuleCache;
use iikiti\Extension\GeoRouting\Service\GeoRuleMatcher;
use iikiti\Extension\GeoRouting\Service\GeoRuleValidator;
use iikiti\Extension\GeoRouting\Service\GeoSiteSettings;
use iikiti\Extension\GeoRouting\Service\GeoSuggestionService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;

final class GeoRoutingUnitTest extends TestCase
{
	protected function tearDown(): void
	{
		unset(
			$_ENV['GEO_ROUTING_TRUST_HEADERS'],
			$_ENV['GEO_ROUTING_DEFAULT_COUNTRY'],
			$_ENV['GEO_ROUTING_DEFAULT_REGION'],
			$_ENV['GEO_ROUTING_MMDB_PATH'],
			$_ENV['GEO_ROUTING_PROVIDER_ORDER'],
			$_ENV['GEO_ROUTING_HEADER_PRIORITY'],
		);
	}

	public function testHeaderPriorityDefaultsToEmptyForSpoofSafety(): void
	{
		$settings = new GeoAppSettings();
		self::assertSame([], $settings->getHeaderPriority());
		self::assertSame(GeoAppSettings::ORDER_MMDB_FIRST, $settings->getProviderOrder());

		$provider = new TrustedHeaderGeoProvider($settings);
		$request = Request::create('/');
		$request->headers->set('CF-IPCountry', 'DE');
		self::assertTrue($provider->resolveFromValues(
			static fn (string $name): ?string => $request->headers->get($name),
			fromTrustedProxy: true,
		)->isEmpty());
	}

	public function testTrustedHeaderProviderRejectsUntrustedAndStopsOnIgnoredCodes(): void
	{
		$_ENV['GEO_ROUTING_HEADER_PRIORITY'] = 'cloudflare,generic';
		$settings = new GeoAppSettings();
		$provider = new TrustedHeaderGeoProvider($settings);

		$request = Request::create('/');
		$request->headers->set('CF-IPCountry', 'DE');
		$request->headers->set('CF-Region-Code', 'BE');
		self::assertTrue($provider->resolve($request)->isEmpty());

		$geo = $provider->resolveFromValues(
			static fn (string $name): ?string => $request->headers->get($name),
			fromTrustedProxy: true,
		);
		self::assertSame('DE', $geo->country);
		self::assertSame('BE', $geo->region);
		self::assertSame('EU', $geo->continent);
		self::assertTrue($geo->isEu);
		self::assertSame('header', $geo->source);

		// Cloudflare T1 must NOT fall through to spoofable X-Geo-Country.
		$spoofed = $provider->resolveFromValues(
			static fn (string $name): ?string => match ($name) {
				'CF-IPCountry' => 'T1',
				'X-Geo-Country' => 'US',
				default => null,
			},
			fromTrustedProxy: true,
		);
		self::assertTrue($spoofed->isEmpty());
	}

	public function testMmdbProviderSkipsPrivateIpsAndEnforcesBaseDirOnSymlinks(): void
	{
		$baseDir = sys_get_temp_dir().'/iikiti-geo-test-'.bin2hex(random_bytes(4));
		mkdir($baseDir, 0o700, true);
		$outsideFile = sys_get_temp_dir().'/iikiti-outside-'.bin2hex(random_bytes(4)).'.mmdb';
		file_put_contents($outsideFile, 'dummy');
		$symlink = $baseDir.'/evil.mmdb';
		symlink($outsideFile, $symlink);

		try {
			$provider = new MaxMindMmdbGeoProvider(new GeoAppSettings(), mmdbBaseDir: $baseDir);
			self::assertTrue($provider->resolveIp('127.0.0.1')->isEmpty());
			self::assertTrue($provider->resolveIp('10.0.0.1')->isEmpty());
			self::assertTrue($provider->resolveIp('192.168.1.5')->isEmpty());
			self::assertNull($provider->validateMmdbPath('https://evil.example/geo.mmdb'));
			self::assertNull($provider->validateMmdbPath('/etc/passwd'));
			self::assertNull($provider->validateMmdbPath($symlink, enforceBaseDir: true));
		} finally {
			@unlink($symlink);
			@unlink($outsideFile);
			@rmdir($baseDir);
		}
	}

	public function testRuleValidatorRejectsPermanentRedirectOpenRedirectsAndBackslashPaths(): void
	{
		$validator = new GeoRuleValidator();

		$valid = $validator->validateAndNormalize([
			'name' => 'Canada redirect',
			'matchCountries' => ['ca'],
			'actionType' => 'redirect',
			'targetUrl' => '/ca',
			'statusCode' => 302,
		]);
		self::assertSame(['CA'], $valid['matchCountries']);
		self::assertSame(302, $valid['statusCode']);

		foreach (['//evil.example/phish', '/\\evil.com', 'javascript:alert(1)'] as $badUrl) {
			try {
				$validator->validateAndNormalize([
					'name' => 'Bad target',
					'matchCountries' => ['CA'],
					'actionType' => 'redirect',
					'targetUrl' => $badUrl,
					'statusCode' => 302,
				]);
				self::fail('Expected InvalidArgumentException for target '.$badUrl);
			} catch (\InvalidArgumentException) {
				self::assertTrue(true);
			}
		}

		$this->expectException(\InvalidArgumentException::class);
		$validator->validateAndNormalize([
			'name' => 'Bad 301',
			'matchCountries' => ['CA'],
			'actionType' => 'redirect',
			'targetUrl' => '/ca',
			'statusCode' => 301,
		]);
	}

	public function testRuleMatcherSupportsCountriesRegionsContinentsEuAndFailsClosed(): void
	{
		$matcher = new GeoRuleMatcher();
		$rules = [
			[
				'id' => 1,
				'name' => 'Ontario',
				'priority' => 10,
				'matchCountries' => [],
				'matchRegions' => ['CA-ON'],
				'matchContinents' => [],
				'matchEu' => null,
				'negateGeo' => false,
				'pathPattern' => '/shop',
				'pathMatchType' => 'prefix',
				'actionType' => 'suggest',
				'targetUrl' => null,
				'statusCode' => 200,
				'suggestedLocale' => 'en-CA',
				'suggestedCurrency' => 'CAD',
				'bannerMessage' => null,
				'preserveQueryString' => true,
			],
		];

		$on = new GeoLocation('CA', 'ON', 'NA', false, 'header');
		$bc = new GeoLocation('CA', 'BC', 'NA', false, 'header');

		self::assertSame(1, $matcher->match($rules, '/shop/items', $on)['id'] ?? null);
		self::assertNull($matcher->match($rules, '/shop/items', $bc));
		self::assertNull($matcher->match($rules, '/blog', $on));
		self::assertNull($matcher->match($rules, '/shop/items', GeoLocation::empty()));
	}

	public function testFirewallGeoConditionHonorsTrustedProxyAndMatchUnknown(): void
	{
		$_ENV['GEO_ROUTING_HEADER_PRIORITY'] = 'cloudflare';
		$_ENV['GEO_ROUTING_PROVIDER_ORDER'] = 'headers_first';
		$settings = new GeoAppSettings();
		$composite = new CompositeGeoResolver(
			$settings,
			new TrustedHeaderGeoProvider($settings),
			new MaxMindMmdbGeoProvider($settings),
		);
		$condition = new FirewallGeoCondition($composite);

		$condition->validateOptions(['countries' => ['US', 'CA'], 'negate' => true, 'matchUnknown' => false]);

		$untrusted = new FirewallRequestContext(
			values: ['header' => [['name' => 'CF-IPCountry', 'value' => 'RU']]],
			siteId: 1,
			method: 'GET',
			path: '/',
			clientIp: '127.0.0.1',
			fromTrustedProxy: false,
		);
		self::assertFalse($condition->matches(['countries' => ['RU']], $untrusted));
		self::assertFalse($condition->matches(['countries' => ['US'], 'negate' => true], $untrusted));

		$trusted = new FirewallRequestContext(
			values: ['header' => [['name' => 'CF-IPCountry', 'value' => 'RU']]],
			siteId: 1,
			method: 'GET',
			path: '/',
			clientIp: '127.0.0.1',
			fromTrustedProxy: true,
		);
		self::assertTrue($condition->matches(['countries' => ['RU']], $trusted));
		self::assertFalse($condition->matches(['countries' => ['US']], $trusted));
	}

	public function testExperimentsEvaluatorSupportsGeoFieldsAndMarksServerEvaluated(): void
	{
		$evaluator = new PersonalizationRuleEvaluator();
		$context = new VisitorContext(
			locale: 'en-US',
			geo: new GeoLocation(country: 'DE', region: 'BE', continent: 'EU', isEu: true, source: 'header'),
		);

		self::assertTrue($evaluator->rulesReferenceServerFields(['field' => 'geo.country', 'op' => 'eq', 'value' => 'DE']));
		self::assertTrue($evaluator->matches(['field' => 'geo.country', 'op' => 'eq', 'value' => 'de'], $context));
		self::assertTrue($evaluator->matches(['field' => 'geo.region', 'op' => 'eq', 'value' => 'DE-BE'], $context));
		self::assertTrue($evaluator->matches(['field' => 'geo.continent', 'op' => 'eq', 'value' => 'EU'], $context));
		self::assertTrue($evaluator->matches(['field' => 'geo.is_eu', 'op' => 'eq', 'value' => true], $context));
		self::assertFalse($evaluator->matches(['field' => 'geo.country', 'op' => 'eq', 'value' => 'US'], $context));

		// Unresolved geo matches neq/not_in (consistent with utm.* semantics).
		$emptyContext = new VisitorContext(locale: 'en-US', geo: GeoLocation::empty());
		self::assertTrue($evaluator->matches(['field' => 'geo.country', 'op' => 'neq', 'value' => 'US'], $emptyContext));
	}

	public function testConsentHeaderGeoResolverRespectsMmdbOnlyPolicy(): void
	{
		$_ENV['GEO_ROUTING_PROVIDER_ORDER'] = 'mmdb_only';
		$_ENV['GEO_ROUTING_TRUST_HEADERS'] = '1';
		$settings = new GeoAppSettings();
		$composite = new CompositeGeoResolver(
			$settings,
			new TrustedHeaderGeoProvider($settings),
			new MaxMindMmdbGeoProvider($settings),
		);
		$consentResolver = new HeaderGeoLocationResolver($composite);

		$request = Request::create('/');
		$request->headers->set('CF-IPCountry', 'FR');
		$resolved = $consentResolver->resolve($request);
		self::assertTrue($resolved->isEmpty());
	}

	public function testPipelineCheckCountryActionHandler(): void
	{
		$provider = new GeoRoutingPipelineProvider();
		$handler = $provider->getHandler('geo.check_country');
		self::assertInstanceOf(CheckCountryActionHandler::class, $handler);
		self::assertNull($provider->getHandler('geo.unknown'));

		$ctxMatch = new PipelineNodeContext(
			siteId: 1,
			nodeId: 'n1',
			nodeKey: 'geo.check_country',
			executionMode: PipelineExecutionMode::ASYNC,
			inputs: ['country' => 'DE', 'countries' => 'DE, FR', 'isEuOnly' => true],
		);
		self::assertSame(['matched' => true], $handler->execute($ctxMatch)->outputs);

		$ctxNonEu = new PipelineNodeContext(
			siteId: 1,
			nodeId: 'n1',
			nodeKey: 'geo.check_country',
			executionMode: PipelineExecutionMode::ASYNC,
			inputs: ['country' => 'GB', 'isEuOnly' => true],
		);
		self::assertSame(['matched' => false], $handler->execute($ctxNonEu)->outputs);
	}

	public function testGeoSuggestionServiceSuppressesDefaultLocaleOnSingleLocaleSite(): void
	{
		$repo = $this->createStub(GeoRoutingRuleRepository::class);
		$repo->method('findEnabledForSite')->willReturn([]);
		$cache = new GeoRuleCache(new ArrayAdapter(), $repo);
		$service = new GeoSuggestionService(
			new GeoSiteSettings(),
			$cache,
			new GeoRuleMatcher(),
			new LocaleResolver(),
		);

		$site = new Site();
		$ref = new \ReflectionProperty($site, 'id');
		$ref->setValue($site, 1);

		$request = Request::create('/');
		$request->setLocale('en_US');
		$result = $service->suggest($site, $request, new GeoLocation('FR', null, 'EU', true, 'header'));
		self::assertNull($result['suggestedLocale']);
	}
}
