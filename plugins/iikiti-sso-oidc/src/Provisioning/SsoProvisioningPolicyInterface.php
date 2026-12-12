<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoOidc\Provisioning;

use iikiti\CMS\Entity\Object\User;
use iikiti\Extension\SsoOidc\Dto\SsoAssertion;
use iikiti\Extension\SsoOidc\Entity\SsoProvider;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Optional extension hook consulted by SsoUserProvisioner after (provider, subject)
 * lookup and before email auto-link or JIT provisioning (e.g. SCIM 2.0 linkage).
 */
#[AutoconfigureTag('iikiti.sso.provisioning_policy')]
interface SsoProvisioningPolicyInterface
{
	public function resolveUser(SsoProvider $provider, SsoAssertion $assertion): ?User;

	public function allowJitProvisioning(SsoProvider $provider, SsoAssertion $assertion): bool;
}
