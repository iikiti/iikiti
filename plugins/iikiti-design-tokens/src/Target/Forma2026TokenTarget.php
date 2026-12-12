<?php

declare(strict_types=1);

namespace iikiti\Extension\DesignTokens\Target;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\DesignTokens\Model\ResolvedDesignTokens;

/**
 * Maps canonical `--iikiti-dt-*` variables onto Forma-2026's `body.forma-theme`
 * and `html.dark body.forma-theme` custom properties without mutating admin
 * or editor chrome.
 */
final readonly class Forma2026TokenTarget implements DesignTokenTargetInterface
{
	public function __construct(
		private ?PluginActivationChecker $activationChecker = null,
	) {
	}

	#[\Override]
	public function getName(): string
	{
		return 'forma-2026';
	}

	#[\Override]
	public function supportsSite(Site $site): bool
	{
		if (null === $this->activationChecker) {
			return true;
		}

		return $this->activationChecker->isActiveForSite('forma-2026', $site);
	}

	#[\Override]
	public function compile(ResolvedDesignTokens $tokens, Site $site, array $verifiedFontFaces): string
	{
		$vars = [
			'--forma-bg:var(--iikiti-dt-bg)',
			'--forma-surface:var(--iikiti-dt-surface)',
			'--forma-text:var(--iikiti-dt-text)',
			'--forma-muted:var(--iikiti-dt-muted)',
			'--forma-border:var(--iikiti-dt-border)',
			'--forma-accent:var(--iikiti-dt-accent)',
			'--forma-accent-hover:var(--iikiti-dt-accent-hover)',
			'--forma-on-accent:var(--iikiti-dt-on-accent)',
			'--forma-focus:var(--iikiti-dt-focus)',
			'--forma-danger:var(--iikiti-dt-danger)',
			'--forma-success:var(--iikiti-dt-success)',
			'--forma-warning:var(--iikiti-dt-warning)',
			'--forma-content-width:var(--iikiti-dt-content-width)',
			'--forma-reading-width:var(--iikiti-dt-reading-width)',
			'--forma-radius:var(--iikiti-dt-radius-md)',
			'--forma-space-1:var(--iikiti-dt-space-1)',
			'--forma-space-2:var(--iikiti-dt-space-2)',
			'--forma-space-3:var(--iikiti-dt-space-3)',
			'--forma-space-4:var(--iikiti-dt-space-4)',
			'--iikiti-info:var(--iikiti-dt-info)',
			'--iikiti-success:var(--iikiti-dt-success)',
			'--iikiti-warning:var(--iikiti-dt-warning)',
			'--iikiti-danger:var(--iikiti-dt-danger)',
			'font-family:var(--iikiti-dt-font-sans)',
			'font-size:var(--iikiti-dt-font-size-base)',
			'line-height:var(--iikiti-dt-line-height-body)',
		];

		$darkVars = [
			'--forma-bg:var(--iikiti-dt-bg)',
			'--forma-surface:var(--iikiti-dt-surface)',
			'--forma-text:var(--iikiti-dt-text)',
			'--forma-muted:var(--iikiti-dt-muted)',
			'--forma-border:var(--iikiti-dt-border)',
			'--forma-accent:var(--iikiti-dt-accent)',
			'--forma-accent-hover:var(--iikiti-dt-accent-hover)',
			'--forma-on-accent:var(--iikiti-dt-on-accent)',
			'--forma-focus:var(--iikiti-dt-focus)',
			'--forma-danger:var(--iikiti-dt-danger)',
			'--forma-success:var(--iikiti-dt-success)',
			'--forma-warning:var(--iikiti-dt-warning)',
		];

		return 'body.forma-theme{'.implode(';', $vars).';}'.
			'html.dark body.forma-theme{'.implode(';', $darkVars).';}';
	}
}
