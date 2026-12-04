<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\Scaffold;

use iikiti\CMS\Admin\AdminExtensionInterface;
use iikiti\CMS\Admin\PluginOwnedAdminExtensionInterface;
use iikiti\CMS\Audit\AuditActionProviderInterface;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Filters\ResponseFilterInterface;
use iikiti\CMS\Plugin\Exception\PluginException;
use iikiti\CMS\Query\Table\TableProviderInterface;
use iikiti\CMS\Repository\ObjectRepository;
use iikiti\CMS\Service\CspDirectiveContributorInterface;
use iikiti\CMS\Web\BlockEditor\BlockType\BlockTypeInterface;
use iikiti\CMS\Web\BlockEditor\FrontendConfigContributorInterface;
use iikiti\CMS\Web\BlockEditor\PageRenderContributorInterface;
use iikiti\CMS\Web\BlockEditor\Render\BlockTreeValidatorInterface;
use iikiti\CMS\Workflow\FlowProviderInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\When;

/**
 * Data-driven registry of curated extension contract stubs supported by
 * `iikiti:plugin:make --with=<key>`.
 *
 * Adding a new contract stub requires only a single catalog entry plus its
 * Twig templates.
 *
 * @phpstan-type StubFileSpec array{template: string, path: string}
 * @phpstan-type StubEntry array{
 *     key: string,
 *     description: string,
 *     contracts: list<string>,
 *     files: list<StubFileSpec>,
 *     testTemplate: string,
 *     testFilename: string,
 *     docsAnchor: string
 * }
 */
#[When('dev')]
#[When('test')]
final class PluginContractStubCatalog
{
	/**
	 * @var array<string, StubEntry>
	 */
	private const array CATALOG = [
		'page-render' => [
			'key' => 'page-render',
			'description' => 'Contribute <head> tags, JSON data blocks, or body fragments to rendered pages.',
			'contracts' => [PageRenderContributorInterface::class],
			'files' => [
				[
					'template' => 'stubs/page_render.php.twig',
					'path' => 'src/Render/{Pascal}PageRenderContributor.php',
				],
			],
			'testTemplate' => 'tests/stub_page_render_test.php.twig',
			'testFilename' => '{Pascal}PageRenderContributorTest.php',
			'docsAnchor' => 'page-render',
		],
		'frontend-config' => [
			'key' => 'frontend-config',
			'description' => 'Contribute entries to the window.iikiti.config bootstrap payload.',
			'contracts' => [FrontendConfigContributorInterface::class],
			'files' => [
				[
					'template' => 'stubs/frontend_config.php.twig',
					'path' => 'src/Editor/{Pascal}FrontendConfigContributor.php',
				],
			],
			'testTemplate' => 'tests/stub_frontend_config_test.php.twig',
			'testFilename' => '{Pascal}FrontendConfigContributorTest.php',
			'docsAnchor' => 'frontend-config',
		],
		'block-type' => [
			'key' => 'block-type',
			'description' => 'Register a custom block type with a Twig render template.',
			'contracts' => [BlockTypeInterface::class],
			'files' => [
				[
					'template' => 'stubs/block_type.php.twig',
					'path' => 'src/BlockType/{Pascal}BlockTypeProvider.php',
				],
				[
					'template' => 'stubs/block_type.twig.twig',
					'path' => 'templates/blocks/{slug}.twig',
				],
			],
			'testTemplate' => 'tests/stub_block_type_test.php.twig',
			'testFilename' => '{Pascal}BlockTypeProviderTest.php',
			'docsAnchor' => 'block-type',
		],
		'block-validator' => [
			'key' => 'block-validator',
			'description' => 'Validate block editor trees before they are saved.',
			'contracts' => [BlockTreeValidatorInterface::class],
			'files' => [
				[
					'template' => 'stubs/block_validator.php.twig',
					'path' => 'src/Validation/{Pascal}BlockTreeValidator.php',
				],
			],
			'testTemplate' => 'tests/stub_block_validator_test.php.twig',
			'testFilename' => '{Pascal}BlockTreeValidatorTest.php',
			'docsAnchor' => 'block-validator',
		],
		'response-filter' => [
			'key' => 'response-filter',
			'description' => 'Inspect or transform HTTP responses during the output filter lifecycle.',
			'contracts' => [ResponseFilterInterface::class],
			'files' => [
				[
					'template' => 'stubs/response_filter.php.twig',
					'path' => 'src/Filter/{Pascal}ResponseFilter.php',
				],
			],
			'testTemplate' => 'tests/stub_response_filter_test.php.twig',
			'testFilename' => '{Pascal}ResponseFilterTest.php',
			'docsAnchor' => 'response-filter',
		],
		'csp' => [
			'key' => 'csp',
			'description' => 'Contribute Content-Security-Policy directive tokens.',
			'contracts' => [CspDirectiveContributorInterface::class],
			'files' => [
				[
					'template' => 'stubs/csp.php.twig',
					'path' => 'src/Security/{Pascal}CspDirectiveContributor.php',
				],
			],
			'testTemplate' => 'tests/stub_csp_test.php.twig',
			'testFilename' => '{Pascal}CspDirectiveContributorTest.php',
			'docsAnchor' => 'csp',
		],
		'audit-actions' => [
			'key' => 'audit-actions',
			'description' => 'Register custom audit log action names.',
			'contracts' => [AuditActionProviderInterface::class],
			'files' => [
				[
					'template' => 'stubs/audit_actions.php.twig',
					'path' => 'src/Audit/{Pascal}AuditActionProvider.php',
				],
			],
			'testTemplate' => 'tests/stub_audit_actions_test.php.twig',
			'testFilename' => '{Pascal}AuditActionProviderTest.php',
			'docsAnchor' => 'audit-actions',
		],
		'admin' => [
			'key' => 'admin',
			'description' => 'Contribute admin menu items and admin SPA screens.',
			'contracts' => [AdminExtensionInterface::class, PluginOwnedAdminExtensionInterface::class],
			'files' => [
				[
					'template' => 'stubs/admin.php.twig',
					'path' => 'src/Admin/{Pascal}AdminExtension.php',
				],
			],
			'testTemplate' => 'tests/stub_admin_test.php.twig',
			'testFilename' => '{Pascal}AdminExtensionTest.php',
			'docsAnchor' => 'admin',
		],
		'flow' => [
			'key' => 'flow',
			'description' => 'Register interactive session-based workflow flows.',
			'contracts' => [FlowProviderInterface::class],
			'files' => [
				[
					'template' => 'stubs/flow.php.twig',
					'path' => 'src/Workflow/{Pascal}FlowProvider.php',
				],
			],
			'testTemplate' => 'tests/stub_flow_test.php.twig',
			'testFilename' => '{Pascal}FlowProviderTest.php',
			'docsAnchor' => 'flow',
		],
		'api-controller' => [
			'key' => 'api-controller',
			'description' => 'Expose an admin-protected, plugin-gated API controller backed by an API service.',
			'contracts' => [AbstractController::class],
			'files' => [
				[
					'template' => 'stubs/api_service.php.twig',
					'path' => 'src/Api/{Pascal}Api.php',
				],
				[
					'template' => 'stubs/api_controller.php.twig',
					'path' => 'src/Controller/{Pascal}ApiController.php',
				],
			],
			'testTemplate' => 'tests/stub_api_controller_test.php.twig',
			'testFilename' => '{Pascal}ApiControllerTest.php',
			'docsAnchor' => 'api-controller',
		],
		'dbobject' => [
			'key' => 'dbobject',
			'description' => 'Add a DbObject subtype entity (property-backed, no new table columns) and repository.',
			'contracts' => [DbObject::class, ObjectRepository::class],
			'files' => [
				[
					'template' => 'stubs/dbobject_entity.php.twig',
					'path' => 'src/Entity/{Pascal}Item.php',
				],
				[
					'template' => 'stubs/dbobject_repository.php.twig',
					'path' => 'src/Repository/{Pascal}ItemRepository.php',
				],
			],
			'testTemplate' => 'tests/stub_dbobject_test.php.twig',
			'testFilename' => '{Pascal}ItemTest.php',
			'docsAnchor' => 'dbobject',
		],
		'plugin-table' => [
			'key' => 'plugin-table',
			'description' => 'Register standalone plugin database tables with TableRegistry for QueryBuilder, Site Transfer, audit logging, and Block Editor queries.',
			'contracts' => [TableProviderInterface::class],
			'files' => [
				[
					'template' => 'stubs/plugin_table.php.twig',
					'path' => 'src/Table/{Pascal}TableProvider.php',
				],
			],
			'testTemplate' => 'tests/stub_plugin_table_test.php.twig',
			'testFilename' => '{Pascal}TableProviderTest.php',
			'docsAnchor' => 'plugin-table',
		],
	];

	/**
	 * @return list<string>
	 */
	public static function knownKeys(): array
	{
		return array_keys(self::CATALOG);
	}

	/**
	 * @return array<string, StubEntry>
	 */
	public function all(): array
	{
		return self::CATALOG;
	}

	/**
	 * @return StubEntry
	 */
	public function get(string $key): array
	{
		if (!isset(self::CATALOG[$key])) {
			throw new \InvalidArgumentException(sprintf('Unknown contract stub "%s". Available stubs: %s.', $key, implode(', ', self::knownKeys())));
		}

		return self::CATALOG[$key];
	}

	/**
	 * Verify every interface/base class required by the selected stub keys exists
	 * before any file is rendered or written, failing fast if a core contract was renamed.
	 *
	 * @param list<string> $keys
	 *
	 * @throws PluginException
	 */
	public function assertContractsExist(array $keys): void
	{
		foreach ($keys as $key) {
			$entry = $this->get($key);
			foreach ($entry['contracts'] as $contract) {
				if (!interface_exists($contract) && !class_exists($contract)) {
					throw new PluginException(sprintf('Contract "%s" required by stub "%s" does not exist in this codebase.', $contract, $key));
				}
			}
		}
	}
}
