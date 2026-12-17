<?php

declare(strict_types=1);

namespace iikiti\Extension\CustomerPortal\BlockEditor;

use iikiti\CMS\Cache\Tag\RequestCacheTagCollector;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\MfaAuthenticationGate;
use iikiti\CMS\Web\BlockEditor\Render\BlockChildGateInterface;
use iikiti\CMS\Web\BlockEditor\Render\BlockRenderContext;
use iikiti\Extension\CustomerPortal\BlockType\CustomerPortalBlockTypeProvider;
use iikiti\Extension\CustomerPortal\Service\PaywallAccessEvaluator;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Server-side child gate for `portal_paywall` blocks.
 *
 * Evaluated before BlockRenderer descends into child blocks so unauthorized
 * or MFA-pending visitors never trigger child queries, emit child cache tags,
 * or receive gated HTML.
 */
final readonly class PaywallBlockChildGate implements BlockChildGateInterface
{
	public function __construct(
		private PaywallAccessEvaluator $evaluator,
		private Security $security,
		private ?MfaAuthenticationGate $mfaGate = null,
		private ?RequestCacheTagCollector $requestCacheTags = null,
	) {
	}

	#[\Override]
	public function supports(string $blockType): bool
	{
		return CustomerPortalBlockTypeProvider::BLOCK_PAYWALL === $blockType;
	}

	#[\Override]
	public function allowsChildren(array $node, array $content, BlockRenderContext $context): bool
	{
		$this->requestCacheTags?->markUncacheable('customer_portal_paywall');

		if (null !== $this->mfaGate && !$this->mfaGate->allowsFullyAuthenticatedUser()) {
			return false;
		}

		$site = $context->site ?? (SiteRegistry::isInitialized() && SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null);
		$user = $this->security->getUser();

		return $this->evaluator->isAllowed($site, $user instanceof User ? $user : null, $content);
	}
}
