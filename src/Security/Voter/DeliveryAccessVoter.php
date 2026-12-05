<?php

declare(strict_types=1);

namespace iikiti\CMS\Security\Voter;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\DeliveryApiUser;
use iikiti\CMS\Value\IntranetSiteConfig;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Authorizes read-only Headless Delivery API operations (`DELIVERY_READ`).
 *
 * Always denies intranet sites. Allows a site-matching DeliveryApiUser, or
 * anonymous requests when the site explicitly enables `delivery.anonymousAccess`.
 *
 * @extends Voter<string, mixed>
 */
final class DeliveryAccessVoter extends Voter
{
	public const string ATTRIBUTE = 'DELIVERY_READ';

	protected function supports(string $attribute, mixed $subject): bool
	{
		return self::ATTRIBUTE === $attribute;
	}

	protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
	{
		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			return false;
		}

		$site = SiteRegistry::getCurrent();
		if (null === $site->getId()) {
			return false;
		}

		if (IntranetSiteConfig::fromSite($site)->isIntranetMode()) {
			return false;
		}

		$user = $token->getUser();
		if ($user instanceof DeliveryApiUser) {
			return (string) $user->getSiteId() === (string) $site->getId();
		}

		if (null === $user) {
			$deliveryConfig = $site->getConfiguration()->get('delivery');

			return is_array($deliveryConfig) && true === ($deliveryConfig['anonymousAccess'] ?? false);
		}

		return false;
	}
}
