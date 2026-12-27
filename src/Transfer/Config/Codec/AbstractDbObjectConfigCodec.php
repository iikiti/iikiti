<?php

declare(strict_types=1);

namespace iikiti\CMS\Transfer\Config\Codec;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Transfer\Config\ApplyContext;
use iikiti\CMS\Transfer\Config\ConfigCodecInterface;
use iikiti\CMS\Transfer\Config\ConfigItem;
use iikiti\CMS\Transfer\Config\ConfigRef;
use iikiti\CMS\Transfer\Config\ConfigScope;
use iikiti\CMS\Transfer\Config\SecretSanitizer;
use Symfony\Component\Uid\Uuid;

/**
 * Shared base for DbObject-backed config codecs that persist properties via
 * Doctrine ORM and preserve stable `object_identity.uuid` values across envs.
 */
abstract class AbstractDbObjectConfigCodec implements ConfigCodecInterface
{
	public function __construct(
		protected readonly EntityManagerInterface $entityManager,
	) {
	}

	/** @return class-string<DbObject> */
	abstract protected function getEntityClass(): string;

	abstract protected function extractDisplayKey(DbObject $object): string;

	public function isGitOpsEligible(): bool
	{
		return true;
	}

	public function list(?Site $site = null): iterable
	{
		$repo = $this->entityManager->getRepository($this->getEntityClass());
		if (ConfigScope::GLOBAL === $this->getScope()) {
			return $repo->findBy(['site' => 0]);
		}
		if ($site instanceof Site && null !== $site->getId()) {
			return $repo->findBy(['site' => (int) $site->getId()]);
		}

		return $repo->findAll();
	}

	public function normalize(object $item): ConfigItem
	{
		$class = $this->getEntityClass();
		if (!$item instanceof $class) {
			throw new \InvalidArgumentException(sprintf('Expected instance of %s, got %s.', $class, $item::class));
		}
		$uuid = $item->getUuid() ?? throw new \LogicException(sprintf('%s #%s has no UUID assigned.', $class, (string) $item->getId()));
		$siteKey = ConfigScope::GLOBAL === $this->getScope() ?
			ConfigRef::GLOBAL_SITE_KEY :
			$this->resolveSiteUuid((int) $item->getSiteId());

		$rawProps = [];
		foreach ($item->getProperties() as $name => $property) {
			if ($property->isSecret()) {
				$rawProps[$name] = ['secretRef' => $name];
				continue;
			}
			$rawProps[$name] = $property->getValue();
		}
		$sanitized = SecretSanitizer::sanitizeProperties($rawProps);

		$payload = $this->extractPayload($item, $sanitized['sanitized']);
		SecretSanitizer::assertNoRawSecrets($payload);

		return ConfigItem::fromPayload(
			type: $this->getType(),
			key: strtolower($uuid),
			displayKey: $this->extractDisplayKey($item),
			siteKey: $siteKey,
			payload: $payload,
			secretRefs: $sanitized['secretRefs'],
		);
	}

	/**
	 * @param array<string, mixed> $sanitizedProperties
	 *
	 * @return array<string, mixed>
	 */
	protected function extractPayload(DbObject $item, array $sanitizedProperties): array
	{
		return [
			'properties' => $sanitizedProperties,
		];
	}

	public function findAndNormalize(ConfigRef $ref): ?ConfigItem
	{
		if (!Uuid::isValid($ref->key)) {
			return null;
		}
		$existing = $this->entityManager->getRepository($this->getEntityClass())->findOneBy(['uuid' => strtolower($ref->key)]);

		return $existing instanceof DbObject ? $this->normalize($existing) : null;
	}

	public function dependencies(ConfigItem $item): array
	{
		return [];
	}

	public function validate(ConfigItem $item): array
	{
		$violations = [];
		if (!Uuid::isValid($item->key)) {
			$violations[] = sprintf('Item key "%s" must be a valid UUID.', $item->key);
		}
		if (ConfigScope::GLOBAL === $this->getScope() && ConfigRef::GLOBAL_SITE_KEY !== $item->siteKey) {
			$violations[] = sprintf('Global type "%s" must use siteKey "global".', $this->getType());
		}
		if (ConfigScope::SITE === $this->getScope() && ConfigRef::GLOBAL_SITE_KEY === $item->siteKey) {
			$violations[] = sprintf('Site-scoped type "%s" must specify a site UUID.', $this->getType());
		}

		try {
			SecretSanitizer::assertNoRawSecrets($item->payload);
		} catch (\LogicException $e) {
			$violations[] = $e->getMessage();
		}

		return $violations;
	}

	public function apply(ConfigItem $item, ApplyContext $context): void
	{
		if ($context->dryRun) {
			return;
		}
		$targetSiteId = $context->resolveSiteId($item->siteKey);
		if (null === $targetSiteId) {
			throw new \InvalidArgumentException(sprintf('Unknown target site key "%s" for %s:%s.', $item->siteKey, $this->getType(), $item->key));
		}

		$class = $this->getEntityClass();
		$repo = $this->entityManager->getRepository($class);
		$existing = $repo->findOneBy(['uuid' => strtolower($item->key)]);

		if ($existing instanceof DbObject) {
			if ((int) $existing->getSiteId() !== $targetSiteId) {
				throw new \InvalidArgumentException(sprintf('UUID "%s" belongs to site %d, expected %d.', $item->key, (int) $existing->getSiteId(), $targetSiteId));
			}
			$object = $existing;
		} else {
			$metadata = $this->entityManager->getClassMetadata($class);
			$object = $metadata->newInstance();
			if (!$object instanceof DbObject) {
				throw new \UnexpectedValueException(sprintf('%s is not a DbObject.', $class));
			}
			$object->assignUuid($item->key);
			$object->setSiteId($targetSiteId);
			$object->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
			$object->setCreatorId(ctype_digit($context->actorId) ? (int) $context->actorId : 1);
		}

		$this->hydrateObject($object, $item->payload, $context);
		$properties = $item->payload['properties'] ?? [];
		if (is_array($properties)) {
			foreach ($properties as $name => $value) {
				if (!is_string($name)) {
					continue;
				}
				// Never overwrite secret placeholder references during config apply.
				if (is_array($value) && 1 === count($value) && isset($value['secretRef'])) {
					continue;
				}
				$object->setProperty($name, $value);
			}
		}

		$this->entityManager->persist($object);
		$this->entityManager->flush();
	}

	/** @param array<string, mixed> $payload */
	protected function hydrateObject(DbObject $object, array $payload, ApplyContext $context): void
	{
	}

	public function delete(ConfigRef $ref, ApplyContext $context): void
	{
		if ($context->dryRun || !$context->allowDelete) {
			return;
		}
		$class = $this->getEntityClass();
		$existing = $this->entityManager->getRepository($class)->findOneBy(['uuid' => strtolower($ref->key)]);
		if ($existing instanceof DbObject) {
			$this->entityManager->remove($existing);
			$this->entityManager->flush();
		}
	}

	public function getJsonSchema(): array
	{
		return [
			'$schema' => 'https://json-schema.org/draft/2020-12/schema',
			'type' => 'object',
			'required' => ['type', 'key', 'displayKey', 'siteKey', 'payload'],
			'properties' => [
				'type' => ['const' => $this->getType()],
				'key' => ['type' => 'string', 'format' => 'uuid'],
				'displayKey' => ['type' => 'string'],
				'siteKey' => ['type' => 'string'],
				'payload' => [
					'type' => 'object',
					'properties' => [
						'properties' => ['type' => 'object'],
					],
				],
			],
		];
	}

	protected function resolveSiteUuid(int $siteId): string
	{
		if (0 === $siteId) {
			return ConfigRef::GLOBAL_SITE_KEY;
		}
		$site = $this->entityManager->find(Site::class, $siteId);

		return $site instanceof Site && null !== $site->getUuid() ? strtolower($site->getUuid()) : (string) $siteId;
	}
}
