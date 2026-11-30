<?php

declare(strict_types=1);

namespace iikiti\CMS\State\Processor;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\ApiResource\TemplateResource;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\TemplateRepository;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Web\BlockEditor\Render\BlockTreeValidatorInterface;
use iikiti\CMS\Web\BlockEditor\Render\ContextAwareBlockTreeValidatorInterface;
use iikiti\CMS\Web\BlockEditor\Render\RootContainerRule;
use iikiti\CMS\Web\BlockEditor\Reusable\ReusableBlockUsageIndexer;
use iikiti\CMS\Web\BlockEditor\Sanitize\BlockTreeSanitizer;
use iikiti\CMS\Web\Template\TemplateValidator;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Handles admin create/update of front-end block-editor templates.
 *
 * @implements ProcessorInterface<TemplateResource, TemplateResource>
 */
#[AutoconfigureTag('api_platform.state_processor')]
readonly class TemplateProcessor implements ProcessorInterface
{
	/** @var list<BlockTreeValidatorInterface> */
	private array $treeValidators;

	/** @var list<ContextAwareBlockTreeValidatorInterface> */
	private array $contextValidators;

	/**
	 * @param iterable<BlockTreeValidatorInterface>             $treeValidators
	 * @param iterable<ContextAwareBlockTreeValidatorInterface> $contextValidators
	 */
	public function __construct(
		private TemplateRepository $templateRepository,
		private EntityManagerInterface $entityManager,
		private ?Security $security = null,
		private ?TemplateValidator $validator = null,
		private ?BlockTreeSanitizer $treeSanitizer = null,
		private ?SiteAccessPolicy $siteAccessPolicy = null,
		#[AutowireIterator('iikiti.cms.block_tree_validator')]
		iterable $treeValidators = [],
		#[AutowireIterator('iikiti.cms.context_block_tree_validator')]
		iterable $contextValidators = [],
		private ?ReusableBlockUsageIndexer $usageIndexer = null,
	) {
		$validators = [];
		foreach ($treeValidators as $treeValidator) {
			$validators[] = $treeValidator;
		}
		$this->treeValidators = $validators;

		$ctxValidators = [];
		foreach ($contextValidators as $ctxValidator) {
			$ctxValidators[] = $ctxValidator;
		}
		$this->contextValidators = $ctxValidators;
	}

	#[\Override]
	public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
	{
		return match ($operation->getName()) {
			'admin_template_create' => $this->create($data),
			'admin_template_update' => $this->update($data, $uriVariables['id'] ?? null),
			default => $data,
		};
	}

	private function create(TemplateResource $resource): TemplateResource
	{
		$user = $this->security?->getUser();
		$siteId = SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0;
		if (0 === $siteId) {
			if (null === $this->security || !$user instanceof User || null === $this->siteAccessPolicy || !$this->siteAccessPolicy->isGlobalAdmin($user)) {
				throw new AccessDeniedHttpException('Only global administrators can create global templates.');
			}
		}

		$template = new Template();
		$template->setProperties(new ArrayCollection());
		$template->setSiteId($siteId);
		$template->setCreatorId($user instanceof User ? (int) ($user->getId() ?? 0) : 0);
		$template->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$this->apply($template, $resource);

		$this->entityManager->persist($template);
		$this->entityManager->flush();
		if (null !== $resource->blocks && null !== $template->getId()) {
			$this->usageIndexer?->reindexContext('template', (int) $template->getId());
		}

		return TemplateResource::fromEntity($template);
	}

	private function update(TemplateResource $resource, int|string|null $id): TemplateResource
	{
		if (null === $id) {
			throw new NotFoundHttpException('Template not found.');
		}
		$template = $this->templateRepository->find($id, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$template instanceof Template) {
			throw new NotFoundHttpException(sprintf('Template %s not found.', $id));
		}

		$currentSiteId = SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0;
		$templateSiteId = (int) $template->getSiteId();
		if (0 !== $templateSiteId && $templateSiteId !== $currentSiteId) {
			throw new NotFoundHttpException(sprintf('Template %s not found.', $id));
		}
		if (0 === $templateSiteId) {
			$user = $this->security?->getUser();
			if (!$user instanceof User || null === $this->siteAccessPolicy || !$this->siteAccessPolicy->isGlobalAdmin($user)) {
				throw new AccessDeniedHttpException('Only global administrators can modify global templates.');
			}
		}

		$this->apply($template, $resource);

		$this->entityManager->persist($template);
		$this->entityManager->flush();
		if (null !== $resource->blocks && null !== $template->getId()) {
			$this->usageIndexer?->reindexContext('template', (int) $template->getId());
		}

		return TemplateResource::fromEntity($template);
	}

	private function apply(Template $template, TemplateResource $resource): void
	{
		$title = $resource->title ?? '';
		$layout = null !== $resource->layout && '' !== $resource->layout ? $resource->layout : Template::DEFAULT_LAYOUT;
		$regions = $resource->regions ?? [];
		$assignments = $resource->assignments ?? [];

		if (null !== $this->validator) {
			$errors = $this->validator->validate($title, $layout, $regions, $assignments);
			if ([] !== $errors) {
				throw new BadRequestHttpException(implode(' ', $errors));
			}
		}

		$template->setProperty('title', trim($title));
		$template->setLayout($layout);
		$template->setRegions($regions);
		$template->setAssignments($assignments);

		if (null !== $resource->blocks) {
			// Preserve associative region keys ('main' => [...], etc.).
			$blocks = $resource->blocks;
			if (null !== $this->treeSanitizer) {
				$blocks = $this->treeSanitizer->sanitizeTree($blocks);
			}
			$this->validateTemplateBlocks($blocks, (int) ($template->getId() ?? 0), (int) $template->getSiteId());
			$template->setProperty('blocks', $blocks);
			$template->setProperty('blocks_draft', $blocks);
		}

		if (null !== $resource->settings) {
			// Preserve associative settings keys.
			$template->setProperty('settings', $resource->settings);
		}
	}

	/** @param array<string, mixed> $blocks */
	private function validateTemplateBlocks(array $blocks, int $templateId, int $siteId): void
	{
		$rootViolations = RootContainerRule::violations($blocks);
		if ([] !== $rootViolations) {
			throw new BadRequestHttpException('Only container blocks may be placed at the root of a template region.');
		}

		foreach ($this->treeValidators as $validator) {
			$violation = $validator->validate($blocks);
			if (null !== $violation) {
				throw new BadRequestHttpException($violation->message);
			}
		}

		foreach ($this->contextValidators as $validator) {
			$violation = $validator->validateForContext($blocks, 'template', $templateId, $siteId);
			if (null !== $violation) {
				throw new BadRequestHttpException($violation->message);
			}
		}
	}
}
