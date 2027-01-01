<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Admin;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Api\PluginObjectApiRegistry;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\PermissionChecker;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Generic CRUD Admin & MCP API for plugin-exposed `DbObject` subtypes with
 * per-plugin activation checks, `PermissionChecker` RBAC, sensitive-field
 * redaction, and `AuditRecorder` logging.
 */
#[Route('/api/admin/plugins/{slug}/objects', name: 'api_admin_plugin_objects_')]
final class PluginObjectAdminController extends AbstractController
{
	private const string SENSITIVE_KEY_PATTERN = '/secret|password|token|api_?key|credential/i';

	public function __construct(
		private readonly PluginObjectApiRegistry $objectApiRegistry,
		private readonly PluginActivationChecker $activationChecker,
		private readonly EntityManagerInterface $entityManager,
		private readonly PermissionChecker $permissionChecker,
		private readonly AuditRecorder $auditRecorder,
	) {
	}

	#[Route('', name: 'types', methods: ['GET'])]
	public function listTypes(string $slug): JsonResponse
	{
		$this->assertPluginActive($slug);
		$types = array_keys($this->objectApiRegistry->getTypesForPlugin($slug));

		return $this->json(['plugin' => $slug, 'types' => $types]);
	}

	#[Route('/{type}', name: 'list', methods: ['GET'])]
	public function list(string $slug, string $type, Request $request): JsonResponse
	{
		$user = $this->requireUser();
		$className = $this->resolveAuthorizedClass($slug, $type, $user, 'read');
		$limit = max(1, min(100, $request->query->getInt('limit', 50)));
		$offset = max(0, $request->query->getInt('offset', 0));

		$criteria = [];
		if ($this->isSiteSpecific($className) && SiteRegistry::hasCurrent()) {
			$criteria['site'] = (int) SiteRegistry::getCurrent()->getId();
		}

		$items = $this->entityManager->getRepository($className)->findBy($criteria, ['id' => 'DESC'], $limit, $offset);
		$serialized = array_map(fn (DbObject $obj): array => $this->serializeObject($obj), $items);

		return $this->json(['items' => $serialized, 'limit' => $limit, 'offset' => $offset]);
	}

	#[Route('/{type}/{id}', name: 'show', requirements: ['id' => '\d+'], methods: ['GET'])]
	public function show(string $slug, string $type, int $id): JsonResponse
	{
		$user = $this->requireUser();
		$className = $this->resolveAuthorizedClass($slug, $type, $user, 'read');
		$object = $this->findAuthorizedObject($className, $id);

		return $this->json($this->serializeObject($object));
	}

	#[Route('/{type}', name: 'create', methods: ['POST'])]
	public function create(string $slug, string $type, Request $request): JsonResponse
	{
		$user = $this->requireUser();
		$className = $this->resolveAuthorizedClass($slug, $type, $user, 'write');
		$data = $request->toArray();

		/** @var DbObject $object */
		$object = new $className();
		$object->setProperties(new ArrayCollection());
		$siteId = ($this->isSiteSpecific($className) && SiteRegistry::hasCurrent()) ? (int) SiteRegistry::getCurrent()->getId() : 0;
		$object->setSiteId($siteId);
		$object->setCreatorId((int) ($user->getId() ?? 0));
		$object->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));

		$properties = is_array($data['properties'] ?? null) ? $data['properties'] : [];
		foreach ($properties as $key => $value) {
			if (is_string($key) && '' !== $key) {
				$object->setProperty($key, $value);
			}
		}

		$this->entityManager->persist($object);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			sprintf('Created %s object #%s in plugin "%s"', $type, (string) $object->getId(), $slug),
			'created',
			$type,
			$object->getId(),
			siteId: $siteId > 0 ? $siteId : null,
		);

		return $this->json($this->serializeObject($object), Response::HTTP_CREATED);
	}

	#[Route('/{type}/{id}', name: 'update', requirements: ['id' => '\d+'], methods: ['PATCH'])]
	public function update(string $slug, string $type, int $id, Request $request): JsonResponse
	{
		$user = $this->requireUser();
		$className = $this->resolveAuthorizedClass($slug, $type, $user, 'write');
		$object = $this->findAuthorizedObject($className, $id);
		$data = $request->toArray();

		$properties = is_array($data['properties'] ?? null) ? $data['properties'] : [];
		foreach ($properties as $key => $value) {
			if (is_string($key) && '' !== $key) {
				$object->setProperty($key, $value);
			}
		}

		$this->entityManager->flush();

		$this->auditRecorder->record(
			sprintf('Updated %s object #%d in plugin "%s"', $type, $id, $slug),
			'updated',
			$type,
			$id,
			siteId: (int) $object->getSiteId() > 0 ? (int) $object->getSiteId() : null,
		);

		return $this->json($this->serializeObject($object));
	}

	#[Route('/{type}/{id}', name: 'delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
	public function delete(string $slug, string $type, int $id): JsonResponse
	{
		$user = $this->requireUser();
		$className = $this->resolveAuthorizedClass($slug, $type, $user, 'delete');
		$object = $this->findAuthorizedObject($className, $id);
		$siteId = (int) $object->getSiteId();

		$this->entityManager->remove($object);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			sprintf('Deleted %s object #%d in plugin "%s"', $type, $id, $slug),
			'deleted',
			$type,
			$id,
			siteId: $siteId > 0 ? $siteId : null,
		);

		return $this->json(['deleted' => true, 'id' => $id]);
	}

	private function assertPluginActive(string $slug): void
	{
		if (!$this->activationChecker->isActive($slug)) {
			throw $this->createNotFoundException(sprintf('Plugin "%s" is not active.', $slug));
		}
	}

	/** @return class-string<DbObject> */
	private function resolveAuthorizedClass(string $slug, string $type, User $user, string $action): string
	{
		$this->assertPluginActive($slug);
		$className = $this->objectApiRegistry->resolveType($slug, $type);
		if (null === $className) {
			throw $this->createNotFoundException(sprintf('Object type "%s" is not exposed by plugin "%s".', $type, $slug));
		}
		if (!$this->permissionChecker->canAccess($user, $type, $action)) {
			throw $this->createAccessDeniedException('Forbidden.');
		}

		return $className;
	}

	/** @param class-string<DbObject> $className */
	private function findAuthorizedObject(string $className, int $id): DbObject
	{
		$object = $this->entityManager->find($className, $id);
		if (!$object instanceof DbObject) {
			throw $this->createNotFoundException(sprintf('Object #%d not found.', $id));
		}
		if ($this->isSiteSpecific($className) && SiteRegistry::hasCurrent() && (int) $object->getSiteId() !== (int) SiteRegistry::getCurrent()->getId()) {
			throw $this->createNotFoundException(sprintf('Object #%d not found.', $id));
		}

		return $object;
	}

	/** @param class-string<DbObject> $className */
	private function isSiteSpecific(string $className): bool
	{
		return defined($className.'::SITE_SPECIFIC') ? (bool) constant($className.'::SITE_SPECIFIC') : true;
	}

	/** @return array<string, mixed> */
	private function serializeObject(DbObject $object): array
	{
		$props = [];
		foreach ($object->getProperties() as $key => $prop) {
			$name = '' !== $key ? $key : $prop->getName();
			$props[$name] = 1 === preg_match(self::SENSITIVE_KEY_PATTERN, $name) ? '[REDACTED]' : $prop->getValue();
		}

		return [
			'id' => $object->getId(),
			'uuid' => $object->getUuid(),
			'siteId' => $object->getSiteId(),
			'creatorId' => $object->getCreatorId(),
			'createdDate' => $object->getCreatedDate()?->format(\DateTimeInterface::ATOM),
			'properties' => $props,
		];
	}

	private function requireUser(): User
	{
		$user = $this->getUser();
		if (!$user instanceof User) {
			throw $this->createAccessDeniedException('Authentication required.');
		}

		return $user;
	}
}
