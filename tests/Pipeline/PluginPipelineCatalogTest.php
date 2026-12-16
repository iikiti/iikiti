<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Pipeline;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Consent\ConsentGateInterface;
use iikiti\CMS\Mail\EmailSenderInterface;
use iikiti\CMS\Pipeline\Compiler\PipelineGraphCompiler;
use iikiti\CMS\Pipeline\Compiler\PipelineLockEnforcer;
use iikiti\CMS\Pipeline\Core\CoreFrontendActionProvider;
use iikiti\CMS\Pipeline\Core\CorePipelineDefinitionProvider;
use iikiti\CMS\Pipeline\Core\CorePipelineTriggerProvider;
use iikiti\CMS\Pipeline\Core\CoreSystemActionProvider;
use iikiti\CMS\Pipeline\Core\MfaPipelineProofValidator;
use iikiti\CMS\Pipeline\Model\PipelineEdge;
use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Model\PipelineGraph;
use iikiti\CMS\Pipeline\Model\PipelineNode;
use iikiti\CMS\Pipeline\Model\PipelineNodeKind;
use iikiti\CMS\Pipeline\Node\ArrayUtilNodeHandler;
use iikiti\CMS\Pipeline\Node\ConditionNodeHandler;
use iikiti\CMS\Pipeline\Node\CoreActionNodeHandler;
use iikiti\CMS\Pipeline\Node\CorePipelineActionProvider;
use iikiti\CMS\Pipeline\Node\FlowControlNodeHandler;
use iikiti\CMS\Pipeline\Node\NumberUtilNodeHandler;
use iikiti\CMS\Pipeline\Node\StringUtilNodeHandler;
use iikiti\CMS\Pipeline\Node\TransformNodeHandler;
use iikiti\CMS\Pipeline\Plugin\FirstPartyPluginPipelineProvider;
use iikiti\CMS\Pipeline\Registry\PipelineActionRegistry;
use iikiti\CMS\Pipeline\Registry\PipelineGraphValidatorRegistry;
use iikiti\CMS\Pipeline\Registry\PipelineTriggerRegistry;
use iikiti\CMS\Pipeline\Socket\CoreSocketTypeProvider;
use iikiti\CMS\Pipeline\Socket\PipelineSocketTypeRegistry;
use iikiti\CMS\Pipeline\Socket\SocketCompatibilityChecker;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use PHPUnit\Framework\TestCase;

final class PluginPipelineCatalogTest extends TestCase
{
	public function testAllSixtyActiveFirstPartyPluginsAreRepresented(): void
	{
		$provider = new FirstPartyPluginPipelineProvider();
		$slugs = [];
		foreach ($provider->getTriggers() as $t) {
			$slugs[$t->pluginSlug] = true;
		}
		foreach ($provider->getActions() as $a) {
			$slugs[$a->pluginSlug] = true;
		}

		// 60 active first-party plugins (excluding 4 pure-presentation/asset plugins)
		self::assertGreaterThanOrEqual(60, count($slugs));
		self::assertArrayHasKey('iikiti-forms', $slugs);
		self::assertArrayHasKey('iikiti-mfa-totp', $slugs);
		self::assertArrayHasKey('iikiti-ecommerce-checkout', $slugs);
		self::assertArrayHasKey('iikiti-connector-slack', $slugs);
		self::assertArrayHasKey('consent-management', $slugs);
	}

	public function testMfaPipelineProofValidatorBlocksBypassPaths(): void
	{
		$validator = new MfaPipelineProofValidator();

		$bypassGraph = new PipelineGraph(
			nodes: [
				new PipelineNode('t1', 'core.login.authenticated', PipelineNodeKind::TRIGGER),
				new PipelineNode('g1', 'core.mfa.proof_gate', PipelineNodeKind::CONDITION),
				new PipelineNode('c1', 'core.auth.complete_session', PipelineNodeKind::ACTION),
			],
			edges: [
				new PipelineEdge('e_bypass', 't1', 'session', 'c1', 'in'),
			],
		);

		$errors = $validator->validate($bypassGraph, PipelineExecutionMode::INTERACTIVE, MfaPipelineProofValidator::POLICY_KEY);
		self::assertNotEmpty($errors);
		self::assertSame('mfa_proof_bypass_detected', $errors[0]->code);
	}

	public function testCoreBuiltInDefinitionsCompileCleanly(): void
	{
		$socketRegistry = new PipelineSocketTypeRegistry([new CoreSocketTypeProvider(), new FirstPartyPluginPipelineProvider()]);
		$compiler = new PipelineGraphCompiler(
			new PipelineTriggerRegistry([new CorePipelineTriggerProvider(), new FirstPartyPluginPipelineProvider()]),
			new PipelineActionRegistry([
				new CoreSystemActionProvider(),
				new CoreFrontendActionProvider(),
				new FirstPartyPluginPipelineProvider(),
				new CorePipelineActionProvider(
					new StringUtilNodeHandler(),
					new NumberUtilNodeHandler(),
					new ArrayUtilNodeHandler(),
					new ConditionNodeHandler(),
					new FlowControlNodeHandler(),
					new TransformNodeHandler(),
					new CoreActionNodeHandler(
						$this->createStub(EmailSenderInterface::class),
						$this->createStub(AuditRecorder::class),
						$this->createStub(ConsentGateInterface::class),
						$this->createStub(HttpClientInterface::class),
						new RequestStack(),
					),
				),
			]),
			new SocketCompatibilityChecker($socketRegistry),
			new PipelineLockEnforcer(),
			new PipelineGraphValidatorRegistry([new MfaPipelineProofValidator()]),
		);

		foreach ((new CorePipelineDefinitionProvider())->getDefinitions() as $def) {
			$res = $compiler->compile($def->graph, $def->executionMode, null, $def->lockPolicy, $def->policyKey);
			self::assertTrue($res->valid, sprintf('Definition "%s" failed to compile: %s', $def->definitionKey, json_encode(array_map(static fn ($e) => $e->toArray(), $res->errors))));
		}
	}
}
