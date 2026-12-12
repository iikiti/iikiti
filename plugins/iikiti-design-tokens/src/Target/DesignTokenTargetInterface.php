<?php

declare(strict_types=1);

namespace iikiti\Extension\DesignTokens\Target;

use iikiti\CMS\Entity\Object\Site;
use iikiti\Extension\DesignTokens\Model\ResolvedDesignTokens;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Extension point allowing core and theme plugins to map canonical design
 * tokens onto theme-specific CSS custom properties and selectors.
 */
#[AutoconfigureTag('iikiti.design_tokens.target')]
interface DesignTokenTargetInterface
{
	public function getName(): string;

	public function supportsSite(Site $site): bool;

	/**
	 * @param list<array<string, mixed>> $verifiedFontFaces Font-face declarations already verified as public & granted to $site
	 */
	public function compile(ResolvedDesignTokens $tokens, Site $site, array $verifiedFontFaces): string;
}
