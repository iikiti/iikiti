<?php

declare(strict_types=1);

namespace iikiti\Extension\Redirects\Service;

use iikiti\Extension\Redirects\Dto\ControllerTargetDescriptor;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouterInterface;

/**
 * Discovers eligible Symfony route controller methods for `controller`-action
 * redirect rules.
 *
 * All Symfony `#[Route]` controller methods allowing `GET` are opted in by
 * default unless they set `options: ['redirect_optout' => true]` or match
 * system/firewall-restricted prefixes (`/api`, `/admin`, `/_`, `/forms`,
 * `/admin-plugins`, `/plugin-assets`, `/logout`, `/mfa`, internal `_` route
 * names, or the catch-all `page` route).
 */
final class RedirectControllerTargetRegistry
{
	/** @var list<string> */
	private const EXCLUDED_PATH_PREFIXES = [
		'/api',
		'/admin',
		'/_',
		'/forms',
		'/admin-plugins',
		'/plugin-assets',
		'/assets',
		'/login',
		'/logout',
		'/register',
		'/mfa',
	];

	/** @var array<string, ControllerTargetDescriptor>|null */
	private ?array $index = null;

	public function __construct(
		private readonly RouterInterface $router,
	) {
	}

	/**
	 * @return list<ControllerTargetDescriptor>
	 */
	public function all(?string $search = null): array
	{
		$items = array_values($this->getIndex());
		if (null === $search || '' === trim($search)) {
			return $items;
		}

		$needle = strtolower(trim($search));

		return array_values(array_filter(
			$items,
			static fn (ControllerTargetDescriptor $d): bool => str_contains(strtolower($d->controllerName), $needle) ||
				str_contains(strtolower($d->methodName), $needle) ||
				str_contains(strtolower($d->controller), $needle) ||
				str_contains(strtolower($d->routeName), $needle) ||
				str_contains(strtolower($d->path), $needle) ||
				str_contains(strtolower($d->group), $needle),
		));
	}

	public function get(string $routeName): ?ControllerTargetDescriptor
	{
		return $this->getIndex()[$routeName] ?? null;
	}

	/**
	 * @return array<string, ControllerTargetDescriptor>
	 */
	private function getIndex(): array
	{
		if (null !== $this->index) {
			return $this->index;
		}

		$discovered = [];
		foreach ($this->router->getRouteCollection()->all() as $routeName => $route) {
			$descriptor = $this->buildDescriptor($routeName, $route);
			if (null !== $descriptor) {
				$discovered[$routeName] = $descriptor;
			}
		}

		uasort($discovered, static function (ControllerTargetDescriptor $a, ControllerTargetDescriptor $b): int {
			$byGroup = strcmp($a->group, $b->group);
			if (0 !== $byGroup) {
				return $byGroup;
			}
			$byController = strcmp($a->controllerName, $b->controllerName);
			if (0 !== $byController) {
				return $byController;
			}

			return strcmp($a->methodName, $b->methodName);
		});

		$this->index = $discovered;

		return $this->index;
	}

	private function buildDescriptor(string $routeName, Route $route): ?ControllerTargetDescriptor
	{
		if ('' === $routeName || str_starts_with($routeName, '_') || 'page' === $routeName) {
			return null;
		}
		if (true === $route->getOption('redirect_optout')) {
			return null;
		}
		if ('' !== $route->getHost() || [] !== $route->getSchemes() || '' !== $route->getCondition()) {
			return null;
		}
		$routeFirewall = $route->getOption('firewall');
		if (is_string($routeFirewall) && '' !== $routeFirewall && 'main' !== $routeFirewall) {
			return null;
		}

		$methods = array_map('strtoupper', $route->getMethods());
		if ([] !== $methods && !in_array('GET', $methods, true)) {
			return null;
		}

		$path = $route->getPath();
		if ($this->isExcludedPath($path)) {
			return null;
		}

		$rawController = $route->getDefault('_controller');
		if (!is_string($rawController) || '' === trim($rawController)) {
			return null;
		}
		$parsed = $this->parseControllerString(trim($rawController));
		if (null === $parsed) {
			return null;
		}

		$meta = $route->getOption('redirect_target');
		$metaArray = is_array($meta) ? $meta : [];
		$group = is_string($metaArray['group'] ?? null) && '' !== trim($metaArray['group']) ?
			trim($metaArray['group']) :
			$this->deriveGroup($parsed['fqcn']);
		$description = is_string($metaArray['description'] ?? null) && '' !== trim($metaArray['description']) ?
			trim($metaArray['description']) :
			null;

		$rawFormat = $route->getDefault('_format');
		$format = is_string($rawFormat) && '' !== trim($rawFormat) ? trim($rawFormat) : null;

		$nonInternalDefaults = [];
		foreach ($route->getDefaults() as $key => $value) {
			if (!str_starts_with((string) $key, '_')) {
				$nonInternalDefaults[(string) $key] = $value;
			}
		}

		$requirements = [];
		foreach ($route->getRequirements() as $key => $regex) {
			if (!str_starts_with((string) $key, '_') && is_string($regex) && '' !== $regex) {
				$requirements[(string) $key] = $regex;
			}
		}

		$pathVars = $route->compile()->getPathVariables();
		$parameters = [];
		$seen = [];
		foreach ($pathVars as $var) {
			if (str_starts_with($var, '_')) {
				continue;
			}
			$seen[$var] = true;
			$hasDefault = array_key_exists($var, $nonInternalDefaults);
			// Default missing path-variable requirements to Symfony's single-segment `[^/]+`.
			if (!isset($requirements[$var])) {
				$requirements[$var] = '[^/]+';
			}
			$parameters[] = [
				'name' => $var,
				'required' => !$hasDefault,
				'requirement' => $requirements[$var],
				'default' => $hasDefault ? $nonInternalDefaults[$var] : null,
			];
		}
		foreach ($nonInternalDefaults as $var => $defaultValue) {
			if (isset($seen[$var])) {
				continue;
			}
			$parameters[] = [
				'name' => $var,
				'required' => false,
				'requirement' => $requirements[$var] ?? null,
				'default' => $defaultValue,
			];
		}

		return new ControllerTargetDescriptor(
			routeName: $routeName,
			controllerName: $parsed['shortClass'],
			methodName: $parsed['method'],
			controller: $parsed['controller'],
			path: $path,
			group: $group,
			description: $description,
			format: $format,
			defaults: $nonInternalDefaults,
			requirements: $requirements,
			parameters: $parameters,
		);
	}

	private function isExcludedPath(string $path): bool
	{
		$lower = strtolower($path);
		foreach (self::EXCLUDED_PATH_PREFIXES as $prefix) {
			if ('/_' === $prefix) {
				if (str_starts_with($lower, '/_')) {
					return true;
				}
				continue;
			}
			if ($lower === $prefix || str_starts_with($lower, $prefix.'/')) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @return array{fqcn: string, shortClass: string, method: string, controller: string}|null
	 */
	private function parseControllerString(string $rawController): ?array
	{
		if (str_contains($rawController, '::')) {
			[$fqcn, $method] = explode('::', $rawController, 2);
		} else {
			$fqcn = $rawController;
			$method = '__invoke';
		}

		$fqcn = ltrim(trim($fqcn), '\\');
		$method = trim($method);
		if ('' === $fqcn || '' === $method || !str_contains($fqcn, '\\')) {
			return null;
		}
		if (1 !== preg_match('/^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*$/', $method)) {
			return null;
		}

		$parts = explode('\\', $fqcn);
		$shortClass = end($parts);
		if ('' === $shortClass) {
			return null;
		}

		return [
			'fqcn' => $fqcn,
			'shortClass' => $shortClass,
			'method' => $method,
			'controller' => $rawController,
		];
	}

	private function deriveGroup(string $fqcn): string
	{
		if (str_starts_with($fqcn, 'iikiti\\Extension\\')) {
			$parts = explode('\\', $fqcn);

			return $parts[2] ?? 'Plugin';
		}
		if (str_starts_with($fqcn, 'iikiti\\CMS\\')) {
			return 'Core CMS';
		}
		$parts = explode('\\', $fqcn);

		return '' !== $parts[0] ? $parts[0] : 'Application';
	}
}
