<?php

declare(strict_types=1);

namespace iikiti\CMS\State\Processor;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\ApiResource\FirewallSitePolicyResource;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\Firewall\FirewallRuleSetCache;
use iikiti\CMS\Security\Firewall\FirewallRuleValidator;
use iikiti\CMS\Security\Firewall\FirewallSitePolicyStore;
use iikiti\CMS\Security\SudoModeGuard;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** @implements ProcessorInterface<FirewallSitePolicyResource,FirewallSitePolicyResource> */
#[AutoconfigureTag('api_platform.state_processor')]
final readonly class FirewallSitePolicyProcessor implements ProcessorInterface
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private FirewallRuleValidator $validator,
		private FirewallRuleSetCache $ruleSetCache,
		private FirewallSitePolicyStore $policies,
		private ?SudoModeGuard $sudoMode = null,
		private ?AuditRecorder $auditRecorder = null,
	) {
	}

	public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): FirewallSitePolicyResource
	{
		$this->sudoMode?->requireRecentAuthentication();

		$site = SiteRegistry::getCurrent();
		if ((string) $site->getId() !== (string) ($uriVariables['siteId'] ?? '')) {
			throw new NotFoundHttpException('Site firewall policy not found.');
		}
		try {
			$rules = $this->validator->validateRules($data->rules);
			$idPrefix = sprintf('site.%s:', (string) $site->getId());
			foreach ($rules as $rule) {
				if (str_starts_with($rule['id'], 'core:') || str_contains($rule['id'], ':')) {
					throw new \InvalidArgumentException('Site rule IDs cannot use reserved core or pack namespaces.');
				}
				if (strlen($idPrefix.$rule['id']) > 128) {
					throw new \InvalidArgumentException('Namespaced site firewall rule ID exceeds the maximum length.');
				}
			}
		} catch (\InvalidArgumentException $exception) {
			throw new BadRequestHttpException($exception->getMessage(), $exception);
		}

		$this->policies->setRules($site, $rules);
		$this->entityManager->persist($site);
		$this->entityManager->flush();
		$this->ruleSetCache->invalidateSite($site->getId());
		$this->auditRecorder?->record(
			sprintf('Updated firewall site policy (%d rule(s))', count($rules)),
			'firewall_policy_updated',
			'site',
			$site->getId(),
			details: ['rule_count' => count($rules)],
			siteId: null !== $site->getId() ? (int) $site->getId() : null,
		);

		return new FirewallSitePolicyResource($site->getId(), $rules);
	}
}
