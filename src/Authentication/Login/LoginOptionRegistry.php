<?php

declare(strict_types=1);

namespace iikiti\CMS\Authentication\Login;

use iikiti\CMS\Entity\Object\Site;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpFoundation\Request;

/**
 * Aggregates and orders plugin-contributed login options for `/login`.
 */
final class LoginOptionRegistry
{
	/**
	 * @param iterable<LoginOptionProviderInterface> $providers
	 */
	public function __construct(
		#[AutowireIterator('iikiti.login_option_provider')]
		private readonly iterable $providers = [],
	) {
	}

	/**
	 * @return list<LoginOption>
	 */
	public function getOptions(Request $request, ?Site $site): array
	{
		$options = [];
		foreach ($this->providers as $provider) {
			foreach ($provider->getLoginOptions($request, $site) as $option) {
				$options[] = $option;
			}
		}

		usort(
			$options,
			static function (LoginOption $left, LoginOption $right): int {
				$cmp = $left->priority <=> $right->priority;

				return 0 !== $cmp ? $cmp : strcmp($left->label, $right->label);
			},
		);

		return $options;
	}
}
