<?php

declare(strict_types=1);

namespace iikiti\Extension\Redirects\Dto;

/**
 * Describes an eligible Symfony route controller method that can be bound
 * as a `controller`-action target in `iikiti-redirects`.
 */
final readonly class ControllerTargetDescriptor
{
	/**
	 * @param array<string, mixed>                                                            $defaults
	 * @param array<string, string>                                                           $requirements
	 * @param list<array{name: string, required: bool, requirement: ?string, default: mixed}> $parameters
	 */
	public function __construct(
		public string $routeName,
		public string $controllerName,
		public string $methodName,
		public string $controller,
		public string $path,
		public string $group,
		public ?string $description = null,
		public ?string $format = null,
		public array $defaults = [],
		public array $requirements = [],
		public array $parameters = [],
	) {
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'routeName' => $this->routeName,
			'controllerName' => $this->controllerName,
			'methodName' => $this->methodName,
			'controller' => $this->controller,
			'path' => $this->path,
			'group' => $this->group,
			'description' => $this->description,
			'parameters' => $this->parameters,
		];
	}
}
