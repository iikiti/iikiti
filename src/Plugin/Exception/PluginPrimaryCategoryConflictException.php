<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\Exception;

/**
 * Raised when a plugin cannot be installed, updated, or activated because
 * another installed plugin already owns the same primary category.
 *
 * Unlike action conflicts, primary category conflicts are strictly enforced
 * and cannot be overridden.
 */
final class PluginPrimaryCategoryConflictException extends PluginException
{
	public function __construct(
		private readonly string $candidateSlug,
		private readonly string $primaryCategory,
		private readonly string $conflictingPluginSlug,
		private readonly string $conflictingPluginName,
	) {
		parent::__construct(sprintf(
			'Cannot install or activate plugin "%s" because primary category "%s" is already claimed by installed plugin "%s" (%s).',
			$candidateSlug,
			$primaryCategory,
			$conflictingPluginName,
			$conflictingPluginSlug,
		));
	}

	public function getCandidateSlug(): string
	{
		return $this->candidateSlug;
	}

	public function getPrimaryCategory(): string
	{
		return $this->primaryCategory;
	}

	public function getConflictingPluginSlug(): string
	{
		return $this->conflictingPluginSlug;
	}

	public function getConflictingPluginName(): string
	{
		return $this->conflictingPluginName;
	}

	/**
	 * @return array{candidate: string, category: string, primaryCategory: string, plugin: string, pluginName: string}
	 */
	public function toArray(): array
	{
		$sanitizedName = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $this->conflictingPluginName) ?? $this->conflictingPluginName;
		$sanitizedName = trim($sanitizedName);
		if (strlen($sanitizedName) > 128) {
			$sanitizedName = substr($sanitizedName, 0, 128);
		}

		return [
			'candidate' => $this->candidateSlug,
			'category' => $this->primaryCategory,
			'primaryCategory' => $this->primaryCategory,
			'plugin' => $this->conflictingPluginSlug,
			'pluginName' => $sanitizedName,
		];
	}
}
