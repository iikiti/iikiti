<?php

declare(strict_types=1);

namespace iikiti\CMS\Privacy;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Aggregates and deterministically orders all tagged {@see DataSubjectContributorInterface}
 * implementations across core and installed plugins.
 */
final class DataSubjectContributorRegistry implements ResetInterface
{
	public const string KEY_PATTERN = '/^[a-z0-9][a-z0-9._-]{1,119}$/D';

	/** @var list<DataSubjectContributorInterface>|null */
	private ?array $sorted = null;

	/** @var array<string, DataSubjectContributorInterface>|null */
	private ?array $byKey = null;

	/**
	 * @param iterable<DataSubjectContributorInterface> $contributors
	 */
	public function __construct(
		#[AutowireIterator('iikiti.privacy.data_subject_contributor')]
		private readonly iterable $contributors = [],
	) {
	}

	/**
	 * @return list<DataSubjectContributorInterface>
	 */
	public function all(): array
	{
		$this->initialize();

		return $this->sorted ?? [];
	}

	/**
	 * @return array<string, DataSubjectContributorInterface>
	 */
	public function byKey(): array
	{
		$this->initialize();

		return $this->byKey ?? [];
	}

	public function get(string $contributorKey): ?DataSubjectContributorInterface
	{
		return $this->byKey()[$contributorKey] ?? null;
	}

	/**
	 * @return list<array{contributorKey: string, pluginSlug: string, contributorLabel: string, category: DataSubjectCategoryDescriptor}>
	 */
	public function allCategories(): array
	{
		$list = [];
		foreach ($this->all() as $contributor) {
			foreach ($contributor->getDataCategories() as $category) {
				$list[] = [
					'contributorKey' => $contributor->getContributorKey(),
					'pluginSlug' => $contributor->getPluginSlug(),
					'contributorLabel' => $contributor->getLabel(),
					'category' => $category,
				];
			}
		}

		return $list;
	}

	#[\Override]
	public function reset(): void
	{
		$this->sorted = null;
		$this->byKey = null;
	}

	private function initialize(): void
	{
		if (null !== $this->sorted && null !== $this->byKey) {
			return;
		}

		$list = [];
		$map = [];
		foreach ($this->contributors as $contributor) {
			$key = $contributor->getContributorKey();
			if (1 !== preg_match(self::KEY_PATTERN, $key)) {
				throw new \InvalidArgumentException(sprintf('Invalid data subject contributor key "%s".', $key));
			}
			if (isset($map[$key])) {
				throw new \LogicException(sprintf('Duplicate data subject contributor key "%s".', $key));
			}
			$map[$key] = $contributor;
			$list[] = $contributor;
		}

		usort($list, static function (DataSubjectContributorInterface $a, DataSubjectContributorInterface $b): int {
			$prioCmp = $b->getExecutionPriority() <=> $a->getExecutionPriority();

			return 0 !== $prioCmp ? $prioCmp : ($a->getContributorKey() <=> $b->getContributorKey());
		});

		$this->sorted = $list;
		$this->byKey = $map;
	}
}
