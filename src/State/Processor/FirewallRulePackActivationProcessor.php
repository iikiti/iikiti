<?php

declare(strict_types=1);

namespace iikiti\CMS\State\Processor;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use iikiti\CMS\ApiResource\FirewallRulePackActivationResource;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Security\Firewall\FirewallRulePackStore;
use iikiti\CMS\Security\Firewall\FirewallAdminScopeGuard;
use iikiti\CMS\Security\SudoModeGuard;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Lock\LockFactory;

/** @implements ProcessorInterface<FirewallRulePackActivationResource,FirewallRulePackActivationResource> */
#[AutoconfigureTag('api_platform.state_processor')]
final readonly class FirewallRulePackActivationProcessor implements ProcessorInterface
{
	public function __construct(
		private FirewallRulePackStore $packs,
		private ?SudoModeGuard $sudoMode = null,
		#[Autowire(service: 'lock.factory')]
		private ?LockFactory $lockFactory = null,
		private ?AuditRecorder $auditRecorder = null,
		private ?FirewallAdminScopeGuard $scopeGuard = null,
	) {
	}

	public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): FirewallRulePackActivationResource
	{
		($this->scopeGuard ?? new FirewallAdminScopeGuard())->assertGlobalAccess();
		$this->sudoMode?->requireRecentAuthentication();

		$key = $uriVariables['key'] ?? null;
		if (!is_string($key) || $key !== $data->key || '' === $data->version) {
			throw new BadRequestHttpException('Firewall rule-pack activation request is invalid.');
		}
		$lock = $this->lockFactory?->createLock('firewall_rule_pack_activate_'.$key, 30.0);
		$lockAcquired = false;
		if (null !== $lock) {
			$lockAcquired = $lock->acquire(false);
			if (!$lockAcquired) {
				throw new ConflictHttpException('Firewall rule-pack activation is already in progress.');
			}
		}
		try {
			$this->packs->activateVersion($key, $data->version);
		} catch (\InvalidArgumentException $exception) {
			throw new UnprocessableEntityHttpException('Firewall rule-pack version cannot be activated.', $exception);
		} catch (\RuntimeException $exception) {
			throw new NotFoundHttpException('Firewall rule-pack version was not found.', $exception);
		} finally {
			if ($lockAcquired) {
				$lock->release();
			}
		}
		$this->auditRecorder?->record(
			sprintf('Activated firewall rule pack "%s" version "%s"', $key, $data->version),
			'firewall_rule_pack_activated',
			'firewall_rule_pack',
			$key,
			details: ['key' => $key, 'version' => $data->version],
		);
		$data->success = true;

		return $data;
	}
}
