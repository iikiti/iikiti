<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Socket;

final readonly class PipelineSocketTypeDescriptor
{
	/**
	 * @param list<string>                              $acceptsFrom
	 * @param class-string<SocketCoercerInterface>|null $coercerClass
	 */
	public function __construct(
		public string $key,
		public string $label,
		public string $colorToken = 'slate',
		public array $acceptsFrom = [],
		public ?string $coercerClass = null,
		public string $pluginSlug = 'core',
	) {
	}

	/** @return array<string, mixed> */
	public function toArray(): array
	{
		return [
			'key' => $this->key,
			'label' => $this->label,
			'colorToken' => $this->colorToken,
			'acceptsFrom' => $this->acceptsFrom,
			'pluginSlug' => $this->pluginSlug,
		];
	}
}
