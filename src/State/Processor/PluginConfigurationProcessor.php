<?php

declare(strict_types=1);

namespace iikiti\CMS\State\Processor;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\ApiResource\PluginConfigurationOperation;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Exception\PluginException;
use iikiti\CMS\Plugin\Exception\PluginNotFoundException;
use iikiti\CMS\Plugin\PluginManager;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Security\SudoModeGuard;
use iikiti\CMS\Service\Configuration;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/** @implements ProcessorInterface<PluginConfigurationOperation, PluginConfigurationOperation> */
#[AutoconfigureTag('api_platform.state_processor')]
readonly class PluginConfigurationProcessor implements ProcessorInterface
{
	public function __construct(
		private PluginManager $pluginManager,
		private EntityManagerInterface $entityManager,
		private ?SudoModeGuard $sudoMode = null,
		private ?AuditRecorder $auditRecorder = null,
		private ?Security $security = null,
		private ?SiteAccessPolicy $siteAccessPolicy = null,
	) {
	}

	#[\Override]
	public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
	{
		$this->sudoMode?->requireRecentAuthentication();

		try {
			if ('admin_plugin_migrate_configuration' === $operation->getName()) {
				$this->migrate($data);
			} else {
				$this->configure($data);
			}
		} catch (PluginException $exception) {
			$data->success = false;
			$data->message = $exception->getMessage();

			if ($exception instanceof PluginNotFoundException) {
				throw new NotFoundHttpException($exception->getMessage(), $exception);
			}

			throw new UnprocessableEntityHttpException($exception->getMessage(), $exception);
		}

		return $data;
	}

	private function configure(PluginConfigurationOperation $operation): void
	{
		if ('' === trim($operation->slug)) {
			throw new PluginException('A plugin slug is required.');
		}
		if (!isset($this->pluginManager->getInstalled()[$operation->slug])) {
			throw new PluginNotFoundException(sprintf('Plugin "%s" is not installed.', $operation->slug));
		}

		$hasChanges = [] !== $operation->set || [] !== $operation->unset;
		if ($hasChanges && null === $operation->siteId) {
			throw new PluginException('A site id is required when setting plugin configuration.');
		}
		if (!$hasChanges && null === $operation->siteId) {
			$this->requireGlobalAdmin('Only global administrators can inspect global plugin configuration.');
			$operation->configuration = [];
			$operation->success = true;
			$operation->message = 'Plugin configuration loaded.';

			return;
		}

		$user = $this->requireAuthenticatedUser();
		foreach ($this->pluginManager->getSites() as $site) {
			if ((string) $site->getId() !== $operation->siteId) {
				continue;
			}
			if (null === $this->siteAccessPolicy || !$this->siteAccessPolicy->canManageSite($user, $site)) {
				throw new AccessDeniedHttpException('You do not have permission to configure plugins for this site.');
			}

			$configuration = $site->getConfiguration();
			$config = (array) $configuration->getPluginConfiguration($operation->slug);
			if (!$hasChanges) {
				$operation->configuration = $config;
				$operation->success = true;
				$operation->message = 'Plugin configuration loaded.';

				return;
			}

			foreach ($operation->set as $pair) {
				if (!str_contains($pair, '=')) {
					throw new PluginException(sprintf('Invalid --set value "%s"; expected key=value.', $pair));
				}
				[$key, $value] = explode('=', $pair, 2);
				$config[$key] = $value;
			}
			foreach ($operation->unset as $key) {
				unset($config[$key]);
			}

			$configuration->setPluginConfiguration($operation->slug, $config);
			$site->setConfiguration($configuration);
			$this->entityManager->flush();
			$this->auditRecorder?->record(
				sprintf('Updated configuration for plugin "%s"', $operation->slug),
				'updated_configuration',
				'plugin',
				$operation->slug,
				details: [
					'plugin' => $operation->slug,
					'set_count' => count($operation->set),
					'unset_count' => count($operation->unset),
				],
				siteId: null !== $site->getId() ? (int) $site->getId() : null,
			);

			$operation->configuration = $config;
			$operation->success = true;
			$operation->message = sprintf('Configuration updated for "%s" on site %s.', $operation->slug, $operation->siteId);

			return;
		}

		if ($hasChanges) {
			throw new PluginException(sprintf('Site "%s" was not found.', $operation->siteId));
		}

		$operation->configuration = [];
		$operation->success = true;
		$operation->message = 'Plugin configuration loaded.';
	}

	private function migrate(PluginConfigurationOperation $operation): void
	{
		$this->requireGlobalAdmin('Only global administrators can migrate plugin configuration across sites.');

		$migrated = 0;
		foreach ($this->pluginManager->getSites() as $site) {
			$configuration = $site->getConfiguration();
			$json = (array) $configuration->getJson();

			if (!isset($json['extensions']) || !is_array($json['extensions'])) {
				continue;
			}

			$plugins = isset($json['plugins']) && is_array($json['plugins']) ? $json['plugins'] : [];
			$json['plugins'] = array_replace($json['extensions'], $plugins);
			unset($json['extensions']);
			$site->setConfiguration(new Configuration($json));
			++$migrated;
		}

		if ($migrated > 0) {
			$this->entityManager->flush();
			$this->auditRecorder?->record(
				sprintf('Migrated plugin configuration for %d site(s)', $migrated),
				'updated_configuration',
				'plugin',
				details: ['migrated_sites' => $migrated],
			);
		}

		$operation->success = true;
		$operation->message = sprintf('Migrated configuration for %d site(s).', $migrated);
		$operation->result = ['migratedSites' => $migrated];
	}

	private function requireAuthenticatedUser(): User
	{
		$user = $this->security?->getUser();
		if (!$user instanceof User) {
			throw new AccessDeniedHttpException('Authentication is required.');
		}

		return $user;
	}

	private function requireGlobalAdmin(string $message): void
	{
		$user = $this->requireAuthenticatedUser();
		if (null === $this->siteAccessPolicy || !$this->siteAccessPolicy->isGlobalAdmin($user)) {
			throw new AccessDeniedHttpException($message);
		}
	}
}
