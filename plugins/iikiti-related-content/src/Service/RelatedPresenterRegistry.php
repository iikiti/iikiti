<?php

declare(strict_types=1);

namespace iikiti\Extension\RelatedContent\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\DbObject;
use iikiti\Extension\RelatedContent\Contract\RelatedItemPresenterInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final readonly class RelatedPresenterRegistry
{
	/** @var list<RelatedItemPresenterInterface> */
	private array $presenters;

	/**
	 * @param iterable<RelatedItemPresenterInterface> $presenters
	 */
	public function __construct(
		#[AutowireIterator('iikiti.related_content.presenter')]
		iterable $presenters = [],
		private ?EntityManagerInterface $entityManager = null,
	) {
		$this->presenters = is_array($presenters) ? array_values($presenters) : iterator_to_array($presenters, false);
	}

	public function hasPresenterFor(string $objectType): bool
	{
		return null !== $this->resolve($objectType);
	}

	public function resolve(string $objectType): ?RelatedItemPresenterInterface
	{
		$normalized = strtolower(trim($objectType));
		foreach ($this->presenters as $presenter) {
			if ($presenter->supports($normalized)) {
				return $presenter;
			}
		}

		return null;
	}

	/**
	 * @param array<array-key, mixed> $requested
	 *
	 * @return list<string>
	 */
	public function getSupportedTypes(array $requested = []): array
	{
		if ([] === $requested) {
			return [];
		}

		$allowed = [];
		foreach ($requested as $type) {
			if (!is_string($type)) {
				continue;
			}
			$normalized = strtolower(trim($type));
			if ('' !== $normalized && $this->hasPresenterFor($normalized)) {
				$allowed[] = $normalized;
			}
		}

		return array_values(array_unique($allowed));
	}

	public function isEligible(DbObject $object): bool
	{
		$type = DbObjectTypeResolver::resolve($object, $this->entityManager);
		$presenter = $this->resolve($type);

		return null !== $presenter && $presenter->isEligible($object);
	}
}
