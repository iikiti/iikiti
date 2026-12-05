<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Security;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\DeliveryApiUser;
use iikiti\CMS\Security\Voter\DeliveryAccessVoter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

final class DeliveryAccessVoterTest extends TestCase
{
	protected function tearDown(): void
	{
		while (SiteRegistry::hasCurrent()) {
			SiteRegistry::popSite();
		}
	}

	public function testAllowsMatchingDeliveryUserAndDeniesCrossSiteIntranetAndCmsUsers(): void
	{
		$voter = new DeliveryAccessVoter();

		$site = $this->siteWith('7', anonymousAccess: false, intranet: false);
		SiteRegistry::pushSite($site);

		// Matching DeliveryApiUser -> GRANTED
		self::assertSame(
			VoterInterface::ACCESS_GRANTED,
			$voter->vote($this->tokenWith(new DeliveryApiUser(7, 'example.test', 1)), null, [DeliveryAccessVoter::ATTRIBUTE]),
		);

		// Cross-site DeliveryApiUser -> DENIED
		self::assertSame(
			VoterInterface::ACCESS_DENIED,
			$voter->vote($this->tokenWith(new DeliveryApiUser(8, 'other.test', 2)), null, [DeliveryAccessVoter::ATTRIBUTE]),
		);

		// Anonymous when anonymousAccess=false -> DENIED
		self::assertSame(
			VoterInterface::ACCESS_DENIED,
			$voter->vote($this->tokenWith(null), null, [DeliveryAccessVoter::ATTRIBUTE]),
		);

		// Regular CMS User -> DENIED
		self::assertSame(
			VoterInterface::ACCESS_DENIED,
			$voter->vote($this->tokenWith(new User()), null, [DeliveryAccessVoter::ATTRIBUTE]),
		);

		// Anonymous when anonymousAccess=true -> GRANTED
		SiteRegistry::popSite();
		SiteRegistry::pushSite($this->siteWith('7', anonymousAccess: true, intranet: false));
		self::assertSame(
			VoterInterface::ACCESS_GRANTED,
			$voter->vote($this->tokenWith(null), null, [DeliveryAccessVoter::ATTRIBUTE]),
		);

		// Intranet site -> DENIED even with valid DeliveryApiUser
		SiteRegistry::popSite();
		SiteRegistry::pushSite($this->siteWith('7', anonymousAccess: true, intranet: true));
		self::assertSame(
			VoterInterface::ACCESS_DENIED,
			$voter->vote($this->tokenWith(new DeliveryApiUser(7, 'example.test', 1)), null, [DeliveryAccessVoter::ATTRIBUTE]),
		);
	}

	private function siteWith(string $id, bool $anonymousAccess, bool $intranet): Site
	{
		$site = new Site();
		(new \ReflectionProperty(DbObject::class, 'id'))->setValue($site, $id);
		$site->getConfiguration()->set('delivery', ['anonymousAccess' => $anonymousAccess]);
		if ($intranet) {
			$site->getConfiguration()->set('intranet', ['defaultAccessMode' => 'authenticated']);
		}

		return $site;
	}

	private function tokenWith(?\Symfony\Component\Security\Core\User\UserInterface $user): TokenInterface
	{
		$token = self::createStub(TokenInterface::class);
		$token->method('getUser')->willReturn($user);

		return $token;
	}
}
