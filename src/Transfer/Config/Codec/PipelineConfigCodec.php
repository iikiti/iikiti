<?php

declare(strict_types=1);

namespace iikiti\CMS\Transfer\Config\Codec;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Pipeline\Pipeline;
use iikiti\CMS\Entity\Pipeline\PipelineVersion;
use iikiti\CMS\Transfer\Config\ApplyContext;
use iikiti\CMS\Transfer\Config\CanonicalSerializer;
use iikiti\CMS\Transfer\Config\ConfigCodecInterface;
use iikiti\CMS\Transfer\Config\ConfigItem;
use iikiti\CMS\Transfer\Config\ConfigRef;
use iikiti\CMS\Transfer\Config\ConfigScope;
use iikiti\CMS\Transfer\Config\SecretSanitizer;

/**
 * Serializes Visual Pipelines using `global/<slug>` when `site_id = 0` or
 * `<site-uuid>/<slug>` for site-scoped pipelines.
 */
final class PipelineConfigCodec implements ConfigCodecInterface
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
	) {
	}

	public function getType(): string
	{
		return 'pipeline';
	}

	public function getScope(): ConfigScope
	{
		return ConfigScope::GLOBAL;
	}

	public function isGitOpsEligible(): bool
	{
		return true;
	}

	public function list(?Site $site = null): iterable
	{
		$repo = $this->entityManager->getRepository(Pipeline::class);
		if ($site instanceof Site && null !== $site->getId()) {
			return $repo->findBy(['siteId' => (int) $site->getId()]);
		}

		return $repo->findAll();
	}

	public function normalize(object $item): ConfigItem
	{
		if (!$item instanceof Pipeline) {
			throw new \InvalidArgumentException(sprintf('Expected Pipeline, got %s.', $item::class));
		}

		$siteKey = 0 === $item->getSiteId() ? ConfigRef::GLOBAL_SITE_KEY : $this->resolveSiteUuid($item->getSiteId());
		$versionId = $item->getCurrentVersionId();
		$activeVersion = null !== $versionId ? $this->entityManager->find(PipelineVersion::class, $versionId) : null;

		$payload = [
			'category' => $item->getCategory(),
			'description' => $item->getDescription(),
			'executionMode' => $item->getExecutionMode(),
			'graph' => $activeVersion instanceof PipelineVersion ? $activeVersion->getGraphJson() : [],
			'name' => $item->getName(),
			'slug' => $item->getSlug(),
		];
		SecretSanitizer::assertNoRawSecrets($payload);

		return ConfigItem::fromPayload(
			type: $this->getType(),
			key: sprintf('%s/%s', $siteKey, $item->getSlug()),
			displayKey: $item->getSlug(),
			siteKey: $siteKey,
			payload: $payload,
			updatedAt: $item->getUpdatedAt(),
		);
	}

	public function findAndNormalize(ConfigRef $ref): ?ConfigItem
	{
		$parts = explode('/', $ref->key, 2);
		if (2 !== count($parts)) {
			return null;
		}
		$siteId = ConfigRef::GLOBAL_SITE_KEY === $parts[0] ? 0 : $this->findSiteIdByUuid($parts[0]);
		if (null === $siteId) {
			return null;
		}
		$existing = $this->entityManager->getRepository(Pipeline::class)->findOneBy([
			'siteId' => $siteId,
			'slug' => $parts[1],
		]);

		return $existing instanceof Pipeline ? $this->normalize($existing) : null;
	}

	public function dependencies(ConfigItem $item): array
	{
		return [];
	}

	public function validate(ConfigItem $item): array
	{
		$violations = [];
		if (!str_contains($item->key, '/')) {
			$violations[] = sprintf('Pipeline key "%s" must be "<global|site-uuid>/<slug>".', $item->key);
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
		$siteId = $context->resolveSiteId($item->siteKey);
		if (null === $siteId) {
			throw new \InvalidArgumentException(sprintf('Unknown target site key "%s" for pipeline "%s".', $item->siteKey, $item->key));
		}
		$slug = is_string($item->payload['slug'] ?? null) ? $item->payload['slug'] : $item->displayKey;
		$name = is_string($item->payload['name'] ?? null) ? $item->payload['name'] : $slug;
		$category = is_string($item->payload['category'] ?? null) ? $item->payload['category'] : 'automation';
		$executionMode = is_string($item->payload['executionMode'] ?? null) ? $item->payload['executionMode'] : 'async';
		$description = array_key_exists('description', $item->payload) && is_string($item->payload['description']) ?
			$item->payload['description'] :
			null;

		$existing = $this->entityManager->getRepository(Pipeline::class)->findOneBy([
			'siteId' => $siteId,
			'slug' => $slug,
		]);

		if ($existing instanceof Pipeline) {
			$pipeline = $existing;
			$pipeline->setName($name);
			$pipeline->setDescription($description);
			$pipeline->setCategory($category);
		} else {
			$ownerType = 0 === $siteId ? 'global' : 'site';
			$pipeline = new Pipeline($siteId, $slug, $name, $category, $executionMode, $ownerType);
			$pipeline->setDescription($description);
		}

		$this->entityManager->persist($pipeline);
		$this->entityManager->flush();

		$graph = is_array($item->payload['graph'] ?? null) ? $item->payload['graph'] : [];
		if ([] !== $graph) {
			$graphHash = CanonicalSerializer::hash($graph);
			$currentId = $pipeline->getCurrentVersionId();
			$currentVer = null !== $currentId ? $this->entityManager->find(PipelineVersion::class, $currentId) : null;
			if (!$currentVer instanceof PipelineVersion || $currentVer->getGraphHash() !== $graphHash) {
				$nextNumber = $currentVer instanceof PipelineVersion ? $currentVer->getVersionNumber() + 1 : 1;
				$version = new PipelineVersion($pipeline, $nextNumber, $graph, $graphHash);
				$version->setStatus('published');
				$this->entityManager->persist($version);
				$this->entityManager->flush();
				$pipeline->setCurrentVersionId($version->getId());
				$this->entityManager->persist($pipeline);
				$this->entityManager->flush();
			}
		}
	}

	public function delete(ConfigRef $ref, ApplyContext $context): void
	{
		if ($context->dryRun || !$context->allowDelete) {
			return;
		}
		$parts = explode('/', $ref->key, 2);
		if (2 !== count($parts)) {
			return;
		}
		$siteId = $context->resolveSiteId($parts[0]);
		if (null === $siteId) {
			return;
		}
		$existing = $this->entityManager->getRepository(Pipeline::class)->findOneBy([
			'siteId' => $siteId,
			'slug' => $parts[1],
		]);
		if ($existing instanceof Pipeline) {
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
				'key' => ['type' => 'string'],
				'displayKey' => ['type' => 'string'],
				'siteKey' => ['type' => 'string'],
				'payload' => [
					'type' => 'object',
					'properties' => [
						'slug' => ['type' => 'string'],
						'graph' => ['type' => 'object'],
					],
				],
			],
		];
	}

	private function resolveSiteUuid(int $siteId): string
	{
		$site = $this->entityManager->find(Site::class, $siteId);

		return $site instanceof Site && null !== $site->getUuid() ? strtolower($site->getUuid()) : (string) $siteId;
	}

	private function findSiteIdByUuid(string $uuid): ?int
	{
		$site = $this->entityManager->getRepository(Site::class)->findOneBy(['uuid' => strtolower($uuid)]);

		return $site instanceof Site && null !== $site->getId() ? (int) $site->getId() : null;
	}
}
