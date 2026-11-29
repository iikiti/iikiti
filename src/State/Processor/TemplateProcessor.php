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
use iikiti\CMS\Web\BlockEditor\Sanitize\BlockTreeSanitizer;
use iikiti\CMS\Web\Template\TemplateValidator;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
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
	public function __construct(
		private TemplateRepository $templateRepository,
		private EntityManagerInterface $entityManager,
		private ?Security $security = null,
		private ?TemplateValidator $validator = null,
		private ?BlockTreeSanitizer $treeSanitizer = null,
		private ?SiteAccessPolicy $siteAccessPolicy = null,
	) {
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

		$template = new Template();
		$template->setProperties(new ArrayCollection());
		$template->setSiteId($siteId);
		$template->setCreatorId($user instanceof User ? (int) ($user->getId() ?? 0) : 0);
		$template->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$this->apply($template, $resource);

		$this->entityManager->persist($template);
		$this->entityManager->flush();

		return TemplateResource::fromEntity($template);
	}

	private function update(TemplateResource $resource, int|string|null $id): TemplateResource
	{
		$template = $this->templateRepository->find($id, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$template instanceof Template) {
			throw new NotFoundHttpException(sprintf('Template %s not found.', $id));
		}

		$currentSiteId = SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0;
		$templateSiteId = (int) $template->getSiteId();
		if (0 !== $templateSiteId && $templateSiteId !== $currentSiteId) {
			throw new NotFoundHttpException(sprintf('Template %s not found.', $id));
		}
		if (0 === $templateSiteId && null !== $this->security) {
			$user = $this->security->getUser();
			if (!$user instanceof User || (null !== $this->siteAccessPolicy && !$this->siteAccessPolicy->isGlobalAdmin($user))) {
				throw new AccessDeniedHttpException('Only global administrators can modify global templates.');
			}
		}

		$this->apply($template, $resource);

		$this->entityManager->persist($template);
		$this->entityManager->flush();

		return TemplateResource::fromEntity($template);
	}

	private function apply(Template $template, TemplateResource $resource): void
	{
		$title = (string) ($resource->title ?? '');
		$layout = $resource->layout ?: Template::DEFAULT_LAYOUT;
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
			$template->setProperty('blocks', $blocks);
		}

		if (null !== $resource->settings) {
			// Preserve associative settings keys.
			$template->setProperty('settings', $resource->settings);
		}
	}
}
