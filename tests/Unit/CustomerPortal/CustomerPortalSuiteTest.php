<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\CustomerPortal;

use iikiti\CMS\Cache\Tag\RequestCacheTagCollector;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Plugin\PluginManifest;
use iikiti\CMS\Plugin\PluginRegistry;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\MfaAuthenticationGate;
use iikiti\CMS\Security\UserGroupMembershipService;
use iikiti\CMS\Web\BlockEditor\Render\BlockRenderContext;
use iikiti\Extension\CustomerPortal\BlockEditor\PaywallBlockChildGate;
use iikiti\Extension\CustomerPortal\BlockType\CustomerPortalBlockTypeProvider;
use iikiti\Extension\CustomerPortal\CustomerPortalBundle;
use iikiti\Extension\CustomerPortal\Service\PaywallAccessEvaluator;
use iikiti\Extension\CustomerPortal\Service\PortalCapabilityResolver;
use iikiti\Extension\EcommerceSubscriptions\Contract\SubscriptionEntitlementCheckerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

final class CustomerPortalSuiteTest extends TestCase
{
	public function testRegistersAllEightComposablePortalBlocksWithKeyFields(): void
	{
		$provider = new CustomerPortalBlockTypeProvider();
		$types = array_map(static fn ($bt): string => $bt->type, $provider->getBlockTypes());

		self::assertSame(CustomerPortalBlockTypeProvider::ALL_TYPES, $types);
		foreach ($provider->getBlockTypes() as $bt) {
			self::assertSame(CustomerPortalBundle::PLUGIN_SLUG, $bt->source);
			self::assertSame('portal', $bt->category);
			foreach ($bt->contentFields as $field) {
				self::assertArrayHasKey('key', $field);
			}
		}
	}

	public function testPaywallAccessEvaluatorEnforcesAllModesAndFailsClosedOnMalformedPlanIds(): void
	{
		$registry = new PluginRegistry();
		$registry->add(new PluginManifest('Subs', 'iikiti-ecommerce-subscriptions', 'iikiti\\Extension\\EcommerceSubscriptions', 'iikiti\\Extension\\EcommerceSubscriptions\\EcommerceSubscriptionsBundle', '1.0.0', '^1.0', activationMode: PluginManifest::ACTIVATION_DEFAULT_ON));
		$checker = new PluginActivationChecker($registry, self::createStub(SiteRegistry::class));
		$caps = new PortalCapabilityResolver($checker);

		$subChecker = new class implements SubscriptionEntitlementCheckerInterface {
			public function hasActiveSubscription(int $siteId, int $userId, array $requiredPlanIds = []): bool
			{
				return 1 === $siteId && 42 === $userId && ([] === $requiredPlanIds || in_array(7, $requiredPlanIds, true));
			}
		};

		$groupService = self::createStub(UserGroupMembershipService::class);
		$groupService->method('getEffectiveGroupIdsForUser')->willReturn([100]);

		$security = self::createStub(Security::class);
		$security->method('isGranted')->willReturnCallback(static fn (string $role): bool => 'ROLE_MEMBER' === $role);

		$evaluator = new PaywallAccessEvaluator($caps, $subChecker, $groupService, $security);

		$site = new Site();
		$siteRef = new \ReflectionProperty($site, 'id');
		$siteRef->setValue($site, 1);

		$user = new User();
		$userRef = new \ReflectionProperty($user, 'id');
		$userRef->setValue($user, 42);

		// Anonymous always denied
		self::assertFalse($evaluator->isAllowed($site, null, ['gateMode' => 'authenticated']));

		// Authenticated mode
		self::assertTrue($evaluator->isAllowed($site, $user, ['gateMode' => 'authenticated']));

		// Subscription mode (valid, unmatched, and malformed non-numeric fails closed!)
		self::assertTrue($evaluator->isAllowed($site, $user, ['gateMode' => 'subscription', 'requiredPlanIds' => '7,8']));
		self::assertFalse($evaluator->isAllowed($site, $user, ['gateMode' => 'subscription', 'requiredPlanIds' => '99']));
		self::assertFalse($evaluator->isAllowed($site, $user, ['gateMode' => 'subscription', 'requiredPlanIds' => 'pro-monthly']));

		// Role mode via Security::isGranted
		self::assertTrue($evaluator->isAllowed($site, $user, ['gateMode' => 'role', 'requiredRoles' => 'ROLE_MEMBER']));
		self::assertFalse($evaluator->isAllowed($site, $user, ['gateMode' => 'role', 'requiredRoles' => 'ROLE_ADMIN']));

		// User group mode via UserGroupMembershipService
		self::assertTrue($evaluator->isAllowed($site, $user, ['gateMode' => 'user_group', 'requiredGroupIds' => '100']));
		self::assertFalse($evaluator->isAllowed($site, $user, ['gateMode' => 'user_group', 'requiredGroupIds' => '200']));
	}

	public function testPaywallBlockChildGateBlocksPendingMfaAndMarksResponseUncacheable(): void
	{
		$caps = new PortalCapabilityResolver(new PluginActivationChecker(new PluginRegistry(), self::createStub(SiteRegistry::class)));
		$evaluator = new PaywallAccessEvaluator($caps);
		$user = new User();
		$userRef = new \ReflectionProperty($user, 'id');
		$userRef->setValue($user, 42);

		$security = self::createStub(Security::class);
		$security->method('getUser')->willReturn($user);
		$security->method('isGranted')->willReturn(false); // Simulates pending MFA / not IS_AUTHENTICATED_FULLY
		$mfaGate = new MfaAuthenticationGate($security, self::createStub(TokenStorageInterface::class));
		$cacheTags = new RequestCacheTagCollector();

		$gate = new PaywallBlockChildGate($evaluator, $security, $mfaGate, $cacheTags);

		self::assertTrue($gate->supports(CustomerPortalBlockTypeProvider::BLOCK_PAYWALL));
		self::assertFalse($gate->supports(CustomerPortalBlockTypeProvider::BLOCK_ORDERS));
		self::assertFalse($gate->allowsChildren([], ['gateMode' => 'authenticated'], new BlockRenderContext(editorMode: false)));
		self::assertFalse($cacheTags->snapshot()->cacheable);
	}
}
