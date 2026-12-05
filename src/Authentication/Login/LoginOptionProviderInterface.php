<?php

declare(strict_types=1);

namespace iikiti\CMS\Authentication\Login;

use iikiti\CMS\Entity\Object\Site;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\HttpFoundation\Request;

/**
 * Implemented by plugins to contribute alternative sign-in options to `/login`.
 */
#[AutoconfigureTag('iikiti.login_option_provider')]
interface LoginOptionProviderInterface
{
	/**
	 * @return list<LoginOption>
	 */
	public function getLoginOptions(Request $request, ?Site $site): array;
}
