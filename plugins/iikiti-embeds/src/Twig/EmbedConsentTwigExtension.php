<?php

declare(strict_types=1);

namespace iikiti\Extension\Embeds\Twig;

use iikiti\CMS\Consent\EmbedConsentGateInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class EmbedConsentTwigExtension extends AbstractExtension
{
	public function __construct(
		private readonly ?EmbedConsentGateInterface $embedConsentGate = null,
	) {
	}

	public function getFunctions(): array
	{
		return [
			new TwigFunction('iikiti_consent_embed', $this->wrapEmbed(...), ['is_safe' => ['html']]),
		];
	}

	public function wrapEmbed(string $html, string $providerKey, string $sourceUrl): string
	{
		if (null === $this->embedConsentGate) {
			return $html;
		}

		return $this->embedConsentGate->wrapEmbedHtml($html, $providerKey, $sourceUrl);
	}
}
