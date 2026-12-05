<?php

declare(strict_types=1);

namespace iikiti\Extension\AiAuthoring\Prompt;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Extracts semantic CSS custom properties (`--forma-*` / `--ik-*`) from the
 * active theme stylesheet so the LLM reuses theme tokens instead of hardcoded
 * light-mode hex colors.
 */
final class ThemeTokenCatalogBuilder
{
	/** @var array<string,list<string>>|null */
	private ?array $cachedTokens = null;

	public function __construct(
		#[Autowire('%kernel.project_dir%')]
		private readonly string $projectDir,
	) {
	}

	/**
	 * @return array<string,list<string>>
	 */
	public function build(): array
	{
		if (null !== $this->cachedTokens) {
			return $this->cachedTokens;
		}

		$groups = [
			'colors' => [],
			'spacing' => [],
			'layout' => [],
		];

		$themeCss = $this->projectDir.'/plugins/forma-2026/assets/theme.css';
		if (is_file($themeCss) && is_readable($themeCss)) {
			$content = file_get_contents($themeCss);
			if (is_string($content) && 1 <= (int) preg_match_all('/(--(?:forma|ik)-[a-z0-9-]{1,64})\s*:/', $content, $matches)) {
				$unique = array_values(array_unique($matches[1]));
				foreach ($unique as $token) {
					$ref = sprintf('var(%s)', $token);
					if (str_contains($token, 'space') || str_contains($token, 'gap')) {
						$groups['spacing'][] = $ref;
					} elseif (str_contains($token, 'width') || str_contains($token, 'radius')) {
						$groups['layout'][] = $ref;
					} else {
						$groups['colors'][] = $ref;
					}
				}
			}
		}

		return $this->cachedTokens = $groups;
	}
}
