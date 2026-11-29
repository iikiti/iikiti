<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\Template;

use iikiti\CMS\Entity\Object\Template;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Twig\Environment;

/**
 * Discovers available Twig page layouts and registered template/shell assignment rules.
 */
final class TemplateLayoutCatalog
{
	/** @var list<TemplateRuleInterface> */
	private readonly array $rules;

	/**
	 * @param iterable<TemplateRuleInterface> $rules
	 */
	public function __construct(
		#[Autowire('%kernel.project_dir%/templates/layouts')]
		private readonly string $layoutsDir,
		#[AutowireIterator('iikiti.cms.template_rule')]
		iterable $rules = [],
		private readonly ?Environment $twig = null,
	) {
		$list = [];
		foreach ($rules as $rule) {
			$list[] = $rule;
		}
		$this->rules = $list;
	}

	/**
	 * @return list<array{id: string, label: string}>
	 */
	public function layouts(): array
	{
		$out = [
			['id' => Template::DEFAULT_LAYOUT, 'label' => 'Default (Forma 2026)'],
			['id' => Template::LEGACY_DEFAULT_LAYOUT, 'label' => 'Base Default'],
			['id' => 'base/fallback-block-editor-content.twig', 'label' => 'Fallback Block Content'],
		];
		$seen = array_column($out, 'id', 'id');

		if (is_dir($this->layoutsDir)) {
			$files = glob($this->layoutsDir.'/*.twig') ?: [];
			foreach ($files as $file) {
				$id = 'layouts/'.basename($file);
				if (isset($seen[$id])) {
					continue;
				}
				$seen[$id] = true;
				$name = preg_replace('/\.(html\.)?twig$/', '', basename($file)) ?? basename($file);
				$out[] = ['id' => $id, 'label' => ucwords(str_replace(['-', '_'], ' ', $name))];
			}
		}

		return $out;
	}

	public function hasLayout(string $layoutId): bool
	{
		foreach ($this->layouts() as $layout) {
			if ($layout['id'] === $layoutId) {
				return true;
			}
		}

		return null !== $this->twig && $this->twig->getLoader()->exists($layoutId);
	}

	/**
	 * @return list<array{name: string, label: string}>
	 */
	public function rules(): array
	{
		$out = [];
		foreach ($this->rules as $rule) {
			$name = $rule->getName();
			$out[] = [
				'name' => $name,
				'label' => ucwords(str_replace(['_', '-'], ' ', $name)),
			];
		}
		usort($out, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

		return $out;
	}

	/**
	 * @return list<string>
	 */
	public function ruleNames(): array
	{
		return array_map(static fn (TemplateRuleInterface $r): string => $r->getName(), $this->rules);
	}
}
