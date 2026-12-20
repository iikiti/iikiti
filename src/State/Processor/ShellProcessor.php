<?php

declare(strict_types=1);

namespace iikiti\CMS\State\Processor;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\ApiResource\ShellResource;
use iikiti\CMS\Content\Reference\ImpactGuardService;
use iikiti\CMS\Entity\Object\Shell;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\ShellRepository;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Web\BlockEditor\Sanitize\BlockTreeSanitizer;
use iikiti\CMS\Web\Template\ShellValidator;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Create/update for global shells. Validation runs before anything is persisted.
 *
 * @implements ProcessorInterface<ShellResource, ShellResource|null>
 */
#[AutoconfigureTag('api_platform.state_processor')]
readonly class ShellProcessor implements ProcessorInterface
{
	public function __construct(
		private ShellRepository $shellRepository,
		private EntityManagerInterface $entityManager,
		private ShellValidator $validator,
		private Security $security,
		private ?BlockTreeSanitizer $treeSanitizer = null,
		private ?SiteAccessPolicy $siteAccessPolicy = null,
		private ?ImpactGuardService $impactGuard = null,
		private ?RequestStack $requestStack = null,
	) {
	}

	#[\Override]
	public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
	{
		return match ($operation->getName()) {
			'admin_shell_create' => $this->save(new Shell(), $data, true),
			'admin_shell_update' => $this->save($this->find($uriVariables['id'] ?? null), $data, false),
			'admin_shell_delete' => $this->delete($uriVariables['id'] ?? null, $context),
			default => $data,
		};
	}

	/**
	 * @param array<string, mixed> $context
	 */
	private function delete(int|string|null $id, array $context = []): null
	{
		$shell = $this->find($id);
		if (null !== $this->impactGuard && null !== $shell->getId()) {
			$request = $context['request'] ?? $this->requestStack?->getCurrentRequest();
			$force = $request instanceof Request && $request->query->getBoolean('force');
			$user = $this->security->getUser();
			$shellSiteId = (int) $shell->getSiteId();
			$crossSiteAdmin = 0 === $shellSiteId && $user instanceof User && null !== $this->siteAccessPolicy && $this->siteAccessPolicy->isGlobalAdmin($user);
			$this->impactGuard->assertCanProceed(
				'shell',
				(string) $shell->getId(),
				'delete',
				$shellSiteId,
				$force,
				$user instanceof User ? $user : null,
				crossSiteAdmin: $crossSiteAdmin,
			);
		}
		$this->entityManager->remove($shell);
		$this->entityManager->flush();

		return null;
	}

	private function find(int|string|null $id): Shell
	{
		if (null === $id) {
			throw new NotFoundHttpException('Shell not found.');
		}
		$shell = $this->shellRepository->find($id, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$shell instanceof Shell) {
			throw new NotFoundHttpException(sprintf('Shell %s not found.', $id));
		}

		$currentSiteId = SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0;
		$shellSiteId = (int) $shell->getSiteId();
		if (0 !== $shellSiteId && $shellSiteId !== $currentSiteId) {
			throw new NotFoundHttpException(sprintf('Shell %s not found.', $id));
		}
		if (0 === $shellSiteId) {
			$user = $this->security->getUser();
			if (!$user instanceof User || null === $this->siteAccessPolicy || !$this->siteAccessPolicy->isGlobalAdmin($user)) {
				throw new AccessDeniedHttpException('Only global administrators can modify global shells.');
			}
		}

		return $shell;
	}

	/**
	 * Sets the NOT NULL site and creator a new shell needs (see DbObject).
	 */
	private function assignOwnership(Shell $shell): void
	{
		$user = $this->security->getUser();
		if (!$user instanceof User || !SiteRegistry::hasCurrent()) {
			throw new AccessDeniedHttpException('Site context is required to create a shell.');
		}
		$site = SiteRegistry::getCurrent();
		if (null === $this->siteAccessPolicy || !$this->siteAccessPolicy->canManageSite($user, $site)) {
			throw new AccessDeniedHttpException('You do not have permission to create shells for this site.');
		}
		$shell->setProperties(new ArrayCollection());
		$shell->setSite($site);
		$shell->setCreatorId((int) ($user->getId() ?? 0));
		$shell->setCreatedDate(new \DateTimeImmutable());
	}

	private function save(Shell $shell, ShellResource $resource, bool $isNew): ShellResource
	{
		$role = $resource->role ?? '';
		$blocks = $resource->blocks ?? [];
		$displayRules = $resource->displayRules ?? [];

		$errors = $this->validator->validate($role, $blocks, $displayRules);
		if ([] !== $errors) {
			throw new BadRequestHttpException(implode(' ', $errors));
		}

		if ($isNew) {
			$this->assignOwnership($shell);
		}

		if (null !== $this->treeSanitizer) {
			$blocks = $this->treeSanitizer->sanitizeNodeList($blocks);
		}
		$shell->setRole($role);
		$shell->setName($resource->name ?? '');
		$shell->setPriority($resource->priority ?? 0);
		$shell->setEnabled($resource->enabled ?? true);
		$shell->setDisplayRules($displayRules);
		$shell->setBlocks($blocks);

		$this->entityManager->persist($shell);
		$this->entityManager->flush();

		return ShellResource::fromEntity($shell);
	}
}
