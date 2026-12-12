<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Publishing;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Aggregates all registered {@see PrePublishCheckInterface} implementations and
 * fails closed with {@see PrePublishCheckBlockedException} when any check emits
 * a blocking (`error`) violation.
 */
final readonly class PrePublishCheckRunner
{
	/** @var list<string> */
	public const GATED_TRANSITIONS = ['publish_now', 'approve', 'schedule', 'reschedule', 'publish_scheduled'];

	/**
	 * @param iterable<PrePublishCheckInterface> $checks
	 */
	public function __construct(
		#[AutowireIterator('iikiti.content.pre_publish_check')]
		private iterable $checks = [],
	) {
	}

	/**
	 * @param array<string, mixed> $context
	 *
	 * @throws PrePublishCheckBlockedException
	 */
	public function assertPasses(
		DbObject $object,
		?Site $site,
		?User $actor,
		string $transition,
		array $context = [],
	): void {
		if (!in_array($transition, self::GATED_TRANSITIONS, true)) {
			return;
		}

		$blocking = [];
		foreach ($this->checks as $check) {
			foreach ($check->check($object, $site, $actor, $transition, $context) as $violation) {
				if ($violation->isBlocking()) {
					$blocking[] = $violation;
				}
			}
		}

		if ([] !== $blocking) {
			throw new PrePublishCheckBlockedException($blocking);
		}
	}
}
