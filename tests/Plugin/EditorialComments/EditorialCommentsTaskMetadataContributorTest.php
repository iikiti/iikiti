<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\EditorialComments;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use iikiti\CMS\Content\Publishing\ContentWorkflowSubjectResolver;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\Workflow\WorkflowDefinition;
use iikiti\CMS\Entity\Workflow\WorkflowDefinitionVersion;
use iikiti\CMS\Entity\Workflow\WorkflowInstance;
use iikiti\CMS\Entity\Workflow\WorkflowTask;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Plugin\PluginManifest;
use iikiti\CMS\Plugin\PluginRegistry;
use iikiti\CMS\Registry\ApplicationRegistry;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EditorialComments\Workflow\EditorialCommentsTaskMetadataContributor;
use PHPUnit\Framework\TestCase;

final class EditorialCommentsTaskMetadataContributorTest extends TestCase
{
	public function testParsesContentPublishingCompositeSubjectIds(): void
	{
		$site = new Site();
		new \ReflectionProperty($site, 'id')->setValue($site, 1);

		$user = self::createStub(User::class);
		$user->method('getId')->willReturn(5);

		$def = new WorkflowDefinition('content_publishing', 'Content Publishing', 'site', '1');
		$version = new WorkflowDefinitionVersion($def, 1, [
			'places' => ['in_review', 'approved'],
			'initialPlaces' => ['in_review'],
			'finalPlaces' => ['approved'],
			'transitions' => [['name' => 'approve', 'from' => 'in_review', 'to' => 'approved']],
		]);
		$instance = new WorkflowInstance($version, $site, ContentWorkflowSubjectResolver::KEY, 'page:42', []);
		$task = new WorkflowTask($instance, 'in_review', 0, 'Review content', $site, $user);
		new \ReflectionProperty($task, 'id')->setValue($task, 99);

		$connection = $this->createMock(Connection::class);
		$connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
		$connection->method('quoteSingleIdentifier')->willReturnCallback(static fn (string $id): string => '"'.$id.'"');
		$connection->expects(self::once())->
			method('fetchAllAssociative')->
			with(
				self::stringContains('editorial_comment_threads'),
				['siteId' => 1, 'contextIds' => [42]],
				['contextIds' => ArrayParameterType::INTEGER],
			)->
			willReturn([
				['context_id' => 42, 'open_threads' => 3, 'block_count' => 2],
			]);

		$tableNames = new DatabaseTableNameResolver($connection, 'public');
		$registry = new PluginRegistry();
		$registry->add(PluginManifest::fromArray([
			'name' => 'Editorial Comments',
			'slug' => 'iikiti-editorial-comments',
			'namespace' => 'iikiti\\Extension\\EditorialComments',
			'bundle_class' => 'iikiti\\Extension\\EditorialComments\\EditorialCommentsBundle',
			'version' => '1.0.0',
			'iikiti_version' => '^1.0',
			'activation_mode' => 'default_on',
			'scope' => 'site',
			'primary_category' => 'content.collaboration',
		]));
		$checker = new PluginActivationChecker($registry, self::createStub(SiteRegistry::class), self::createStub(ApplicationRegistry::class));

		$contributor = new EditorialCommentsTaskMetadataContributor($connection, $tableNames, $checker);
		$metadata = $contributor->contribute([$task], $user);

		self::assertSame([
			99 => [
				'editorialComments' => [
					'openThreads' => 3,
					'blockCount' => 2,
				],
			],
		], $metadata);
	}
}
