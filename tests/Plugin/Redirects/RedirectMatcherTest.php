<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\Redirects;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Web\Routing\ReservedRoutePrefixRegistry;
use iikiti\Extension\Redirects\Dto\CompiledSiteRules;
use iikiti\Extension\Redirects\Entity\RedirectRule;
use iikiti\Extension\Redirects\Repository\RedirectRuleRepository;
use iikiti\Extension\Redirects\Service\RedirectMatcher;
use iikiti\Extension\Redirects\Service\RedirectPathNormalizer;
use iikiti\Extension\Redirects\Service\RedirectValidator;
use PHPUnit\Framework\TestCase;

final class RedirectMatcherTest extends TestCase
{
	private RedirectMatcher $matcher;

	#[\Override]
	protected function setUp(): void
	{
		$connection = self::createStub(Connection::class);
		$validator = new RedirectValidator(
			new RedirectPathNormalizer(new ReservedRoutePrefixRegistry()),
			self::createStub(RedirectRuleRepository::class),
			$connection,
			new DatabaseTableNameResolver($connection),
		);
		$this->matcher = new RedirectMatcher($validator);
	}

	public function testExactPrecedenceAndQueryPreservation(): void
	{
		$rules = new CompiledSiteRules(
			exact: [
				'/old' => ['id' => 1, 'target' => '/new?a=1#sec', 'status' => 301, 'preserveQuery' => true],
			],
			prefix: [
				['id' => 2, 'source' => '/old', 'target' => '/prefix-new', 'status' => 302, 'preserveQuery' => true],
			],
		);

		$match = $this->matcher->match('/old', 'b=2', $rules);
		self::assertNotNull($match);
		self::assertSame(1, $match->ruleId);
		self::assertSame(RedirectRule::MATCH_EXACT, $match->matchType);
		self::assertSame(301, $match->statusCode);
		self::assertSame('/new?a=1&b=2#sec', $match->location);
	}

	public function testPrefixSegmentBoundaryAndSuffixAppend(): void
	{
		$rules = new CompiledSiteRules(
			prefix: [
				['id' => 10, 'source' => '/blog', 'target' => '/articles', 'status' => 301, 'preserveQuery' => true],
			],
		);

		self::assertNull($this->matcher->match('/blogger', null, $rules));

		$match = $this->matcher->match('/blog/2026/hello', 'ref=1', $rules);
		self::assertNotNull($match);
		self::assertSame('/articles/2026/hello?ref=1', $match->location);
	}

	public function testRegexCaptureAndPostSubstitutionSafety(): void
	{
		$rules = new CompiledSiteRules(
			regex: [
				['id' => 20, 'pattern' => '^/r/(.*)$', 'target' => '/$1', 'status' => 302, 'preserveQuery' => false],
			],
		);

		// Safe expansion
		$safe = $this->matcher->match('/r/docs/intro', 'x=1', $rules);
		self::assertNotNull($safe);
		self::assertSame('/docs/intro', $safe->location);

		// Capture producing protocol-relative //evil.com must be rejected by post-substitution check
		$unsafe = $this->matcher->match('/r//evil.com', null, $rules);
		self::assertNull($unsafe);
	}

	public function testStatus410MatchReturnsNullLocation(): void
	{
		$rules = new CompiledSiteRules(
			exact: [
				'/removed' => ['id' => 30, 'target' => null, 'status' => 410, 'preserveQuery' => true],
			],
		);

		$match = $this->matcher->match('/removed', 'a=1', $rules);
		self::assertNotNull($match);
		self::assertSame(410, $match->statusCode);
		self::assertNull($match->location);
	}

	public function testPrefixTargetingRootBlocksBackslashOpenRedirectAndEnforcesExternalFlag(): void
	{
		$rules = new CompiledSiteRules(
			exact: [
				'/ext' => ['id' => 40, 'target' => 'https://example.com/out', 'status' => 302, 'preserveQuery' => false],
			],
			prefix: [
				['id' => 41, 'source' => '/legacy', 'target' => '/', 'status' => 301, 'preserveQuery' => false],
			],
		);

		// Prefix targeting `/` with backslash suffix would produce `/\evil.com` -> must be blocked
		self::assertNull($this->matcher->match('/legacy/\evil.com', null, $rules));

		// External exact redirect must be blocked when allowExternalTargets is false
		self::assertNotNull($this->matcher->match('/ext', null, $rules, allowExternalTargets: true));
		self::assertNull($this->matcher->match('/ext', null, $rules, allowExternalTargets: false));
	}

	public function testControllerTargetMatchAndRegexCaptureParamInterpolation(): void
	{
		$rules = new CompiledSiteRules(
			regex: [
				[
					'id' => 50,
					'actionType' => RedirectRule::ACTION_CONTROLLER,
					'pattern' => '^/archive/([0-9]{4})$',
					'target' => null,
					'targetRoute' => 'custom_archive',
					'controllerParams' => ['year' => '$1', 'page' => 1],
					'status' => 200,
					'preserveQuery' => false,
				],
			],
		);

		$match = $this->matcher->match('/archive/2026', null, $rules);
		self::assertNotNull($match);
		self::assertSame(RedirectRule::ACTION_CONTROLLER, $match->actionType);
		self::assertSame('custom_archive', $match->targetRoute);
		self::assertSame(['year' => '2026', 'page' => 1], $match->controllerParams);
	}
}
