<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Service;

use iikiti\CMS\Forms\Event\FormSubmissionEvent;
use iikiti\CMS\Forms\Mapping\FormObjectTargetProviderInterface;
use iikiti\CMS\Web\CustomContent\CustomContentEntryManager;
use iikiti\Extension\Forms\Entity\FormDefinition;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Maps submitted form fields (including dot-notation composite sub-fields like
 * `name.first` or `address.street1`) to allowlisted CustomContentEntry (`ct_<slug>`)
 * or plugin-registered FormObjectTargetProviderInterface targets.
 */
final readonly class FormObjectMapper
{
	private const BLOCKED_CORE_TARGETS = ['user', 'role', 'site', 'apitoken', 'connectedaccount'];

	/** @var array<string,FormObjectTargetProviderInterface> */
	private array $providers;

	/**
	 * @param iterable<FormObjectTargetProviderInterface> $providers
	 */
	public function __construct(
		private CustomContentEntryManager $contentEntries,
		private EventDispatcherInterface $eventDispatcher,
		#[AutowireIterator('iikiti.forms.object_target_provider')]
		iterable $providers = [],
		private ?LoggerInterface $logger = null,
	) {
		$map = [];
		foreach ($providers as $p) {
			$key = strtolower(trim($p->getTargetType()));
			if (!in_array($key, self::BLOCKED_CORE_TARGETS, true)) {
				$map[$key] = $p;
			}
		}
		$this->providers = $map;
	}

	/**
	 * @param array<string,mixed> $payload
	 *
	 * @return list<array{type:string,id:int,action:string}>
	 */
	public function mapSubmission(FormDefinition $form, array $payload, ?int $submissionId = null, int $creatorId = 0): array
	{
		if (!$form->isContentIntake()) {
			return [];
		}

		$results = [];
		foreach ($form->getObjectMappings() as $mapping) {
			if (true !== ($mapping['enabled'] ?? false)) {
				continue;
			}
			$targetType = strtolower(trim((string) ($mapping['targetType'] ?? '')));
			if ('' === $targetType || in_array($targetType, self::BLOCKED_CORE_TARGETS, true)) {
				continue;
			}

			$fieldMap = is_array($mapping['fieldMap'] ?? null) ? $mapping['fieldMap'] : [];
			$mappedValues = [];
			foreach ($fieldMap as $sourcePath => $targetProp) {
				if (!is_string($sourcePath) || !is_string($targetProp) || '' === trim($targetProp)) {
					continue;
				}
				$val = $this->extractDotValue($payload, $sourcePath);
				if (null !== $val) {
					$mappedValues[trim($targetProp)] = $val;
				}
			}

			$beforeEvent = new FormSubmissionEvent(
				siteId: $form->getSiteId(),
				formId: (int) $form->getId(),
				formSlug: $form->getSlug(),
				payload: $mappedValues,
				context: ['targetType' => $targetType, 'mapping' => $mapping],
				submissionId: $submissionId,
			);
			$this->eventDispatcher->dispatch($beforeEvent, FormSubmissionEvent::OBJECT_MAPPED_BEFORE);
			if ($beforeEvent->isCancelled()) {
				continue;
			}
			$mappedValues = $beforeEvent->payload;

			try {
				if (str_starts_with($targetType, 'ct_')) {
					$ctSlug = substr($targetType, 3);
					$titleField = is_string($mapping['titleField'] ?? null) ? $mapping['titleField'] : '';
					$title = '' !== $titleField ? (string) ($this->extractDotValue($payload, $titleField) ?? '') : '';
					$res = $this->contentEntries->createOrUpdate(
						siteId: $form->getSiteId(),
						contentTypeSlug: $ctSlug,
						title: $title,
						values: $mappedValues,
						mode: is_string($mapping['mode'] ?? null) ? $mapping['mode'] : 'create',
						upsertMatchProperty: is_string($mapping['upsertMatchProperty'] ?? null) ? $mapping['upsertMatchProperty'] : null,
						initialStatus: is_string($mapping['initialStatus'] ?? null) ? $mapping['initialStatus'] : 'default',
						creatorId: $creatorId,
					);
					$record = ['type' => $targetType, 'id' => (int) $res['entry']->getId(), 'action' => $res['action']];
				} elseif (isset($this->providers[$targetType])) {
					$res = $this->providers[$targetType]->persistMappedObject($form->getSiteId(), $mappedValues, $mapping);
					$record = ['type' => $targetType, 'id' => $res['id'], 'action' => $res['action']];
				} else {
					continue;
				}

				$results[] = $record;
				$this->eventDispatcher->dispatch(
					new FormSubmissionEvent($form->getSiteId(), (int) $form->getId(), $form->getSlug(), $mappedValues, $record, $submissionId),
					FormSubmissionEvent::OBJECT_MAPPED_AFTER,
				);
			} catch (\Throwable $exception) {
				$this->logger?->warning('Form object mapping failed.', [
					'formSlug' => $form->getSlug(),
					'targetType' => $targetType,
					'error' => $exception->getMessage(),
				]);
			}
		}

		return $results;
	}

	/** @param array<string,mixed> $payload */
	private function extractDotValue(array $payload, string $path): mixed
	{
		$segments = explode('.', $path);
		$current = $payload;
		foreach ($segments as $seg) {
			if (!is_array($current) || !array_key_exists($seg, $current)) {
				return null;
			}
			$current = $current[$seg];
		}

		return $current;
	}
}
