<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\Twig;

use iikiti\CMS\Service\CspNonceProvider;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class CspNonceTwigExtension extends AbstractExtension
{
	public function __construct(
		private readonly CspNonceProvider $nonceProvider,
	) {
	}

	/**
	 * @return list<TwigFunction>
	 */
	#[\Override]
	public function getFunctions(): array
	{
		return [
			new TwigFunction('csp_nonce', [$this->nonceProvider, 'getNonce']),
		];
	}
}
