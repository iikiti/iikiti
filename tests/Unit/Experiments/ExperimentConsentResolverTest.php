<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Experiments;

use iikiti\CMS\Consent\ConsentDecision;
use iikiti\CMS\Consent\ConsentGateInterface;
use iikiti\CMS\Entity\Object\Site;
use iikiti\Extension\Experiments\Service\ExperimentConsentResolver;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class ExperimentConsentResolverTest extends TestCase
{
	public function testFailsClosedToCookielessWhenConsentDeniedOrGpcSet(): void
	{
		$site = new Site();
		$gate = new class implements ConsentGateInterface {
			public bool $allowed = true;

			public function resolveDecision(Request $request, Site $site): ConsentDecision
			{
				return new ConsentDecision(hasConsented: true, stale: false);
			}

			public function isCategoryAllowed(Request $request, Site $site, string $category): bool
			{
				return $this->allowed;
			}

			public function isServiceAllowed(Request $request, Site $site, string $serviceKey, ?string $fallbackCategory = null): bool
			{
				return $this->allowed;
			}

			public function isEnforcedForSite(Site $site): bool
			{
				return true;
			}
		};

		$resolver = new ExperimentConsentResolver($gate, 'test-secret');

		// GPC overrides even if gate allows AND even for authenticated users
		$gpcReq = Request::create('/', 'GET', [], ['iikiti_exp_id' => 'abcdef0123456789abcdef0123456789'], [], ['HTTP_SEC_GPC' => '1']);
		$gpcState = $resolver->resolve($gpcReq, $site);
		self::assertFalse($gpcState->consented);
		self::assertNull($gpcState->visitorId);
		self::assertStringStartsWith('e:', $gpcState->getSubjectKey());
		self::assertStringStartsWith('e:', $gpcState->getSubjectKey(42));

		// Consented without GPC uses visitor cookie (or u:<id> for authenticated users)
		$okReq = Request::create('/', 'GET', [], ['iikiti_exp_id' => 'abcdef0123456789abcdef0123456789']);
		$okState = $resolver->resolve($okReq, $site);
		self::assertTrue($okState->consented);
		self::assertSame('abcdef0123456789abcdef0123456789', $okState->visitorId);
		self::assertSame('v:abcdef0123456789abcdef0123456789', $okState->getSubjectKey());
		self::assertSame('u:42', $okState->getSubjectKey(42));

		// Denied consent ignores visitor cookie and userId
		$gate->allowed = false;
		$deniedState = $resolver->resolve($okReq, $site);
		self::assertFalse($deniedState->consented);
		self::assertNull($deniedState->visitorId);
		self::assertStringStartsWith('e:', $deniedState->getSubjectKey(42));

		// Non-rotating order dedup secret is deterministic per site
		self::assertSame($resolver->orderDedupSecret(1), $resolver->orderDedupSecret(1));
		self::assertNotSame($resolver->orderDedupSecret(1), $resolver->orderDedupSecret(2));
	}
}
