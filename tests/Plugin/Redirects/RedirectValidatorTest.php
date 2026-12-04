<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\Redirects;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Web\Routing\ReservedRoutePrefixRegistry;
use iikiti\Extension\Redirects\Entity\RedirectRule;
use iikiti\Extension\Redirects\Repository\RedirectRuleRepository;
use iikiti\Extension\Redirects\Service\RedirectPathNormalizer;
use iikiti\Extension\Redirects\Service\RedirectValidator;
use PHPUnit\Framework\TestCase;

final class RedirectValidatorTest extends TestCase
{
	private RedirectValidator $validator;

	/** @var \PHPUnit\Framework\MockObject\Stub&RedirectRuleRepository */
	private RedirectRuleRepository $rules;

	#[\Override]
	protected function setUp(): void
	{
		$this->rules = self::createStub(RedirectRuleRepository::class);
		$connection = self::createStub(Connection::class);
		$tableNames = new DatabaseTableNameResolver($connection);
		$this->validator = new RedirectValidator(
			new RedirectPathNormalizer(new ReservedRoutePrefixRegistry()),
			$this->rules,
			$connection,
			$tableNames,
		);
	}

	public function testAllowsHomepageAndCasePreservingTargets(): void
	{
		self::assertSame('/', $this->validator->validateTargetUrl('/'));
		self::assertSame('/New-Page?Ref=ABC#Top', $this->validator->validateTargetUrl('/New-Page?Ref=ABC#Top'));
		self::assertSame('https://Example.com/Path?X=1', $this->validator->validateTargetUrl('https://Example.com/Path?X=1'));
	}

	public function testRejectsOpenRedirectAndUnsafeSchemes(): void
	{
		foreach (['//evil.com/path', '/\\evil.com', 'javascript:alert(1)', 'data:text/html,hi', "/ok\r\nX-Injected: 1"] as $bad) {
			try {
				$this->validator->validateTargetUrl($bad);
				self::fail(sprintf('Expected target "%s" to be rejected.', $bad));
			} catch (\InvalidArgumentException) {
				$this->addToAssertionCount(1);
			}
		}
	}

	public function testRejectsExternalTargetsWhenDisabled(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		$this->validator->validateTargetUrl('https://example.com', allowExternalTargets: false);
	}

	public function testRejectsUnsafeRegexPatterns(): void
	{
		foreach (['^/a/(.+)+$', '^/a/(.*)*$', '^/a/([a-z]+)/\\1$', '^/a/(?R)$', '[unclosed'] as $bad) {
			try {
				$this->validator->validateRegexPattern($bad);
				self::fail(sprintf('Expected regex "%s" to be rejected.', $bad));
			} catch (\InvalidArgumentException) {
				$this->addToAssertionCount(1);
			}
		}
		self::assertSame('^/posts/([0-9]+)$', $this->validator->validateRegexPattern('^/posts/([0-9]+)$'));
	}

	public function testDetectsExactRedirectCycle(): void
	{
		$this->rules->method('findEnabledExactTargetMapForSite')->willReturn([
			'/b' => '/c',
			'/c' => '/a',
		]);

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('redirect loop');
		$this->validator->validateRuleInput(1, [
			'matchType' => RedirectRule::MATCH_EXACT,
			'sourcePattern' => '/a',
			'targetUrl' => '/b',
			'statusCode' => 301,
		]);
	}

	public function testStatus410RequiresNullTarget(): void
	{
		$validated = $this->validator->validateRuleInput(1, [
			'matchType' => RedirectRule::MATCH_EXACT,
			'sourcePattern' => '/gone-page',
			'targetUrl' => null,
			'statusCode' => 410,
		]);
		self::assertNull($validated['targetUrl']);
		self::assertSame(410, $validated['statusCode']);

		$this->expectException(\InvalidArgumentException::class);
		$this->validator->validateRuleInput(1, [
			'matchType' => RedirectRule::MATCH_EXACT,
			'sourcePattern' => '/gone-page',
			'targetUrl' => '/somewhere',
			'statusCode' => 410,
		]);
	}
}
