<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Pipeline;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Consent\ConsentGateInterface;
use iikiti\CMS\Mail\EmailSenderInterface;
use iikiti\CMS\Pipeline\Compiler\PipelineLockEnforcer;
use iikiti\CMS\Pipeline\Core\MfaPipelineProofValidator;
use iikiti\CMS\Pipeline\Model\PipelineEdge;
use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Model\PipelineGraph;
use iikiti\CMS\Pipeline\Model\PipelineLockPolicy;
use iikiti\CMS\Pipeline\Model\PipelineNode;
use iikiti\CMS\Pipeline\Model\PipelineNodeContext;
use iikiti\CMS\Pipeline\Model\PipelineNodeKind;
use iikiti\CMS\Pipeline\Model\PipelineNodeLocks;
use iikiti\CMS\Pipeline\Model\PipelineNodeResult;
use iikiti\CMS\Pipeline\Node\CoreActionNodeHandler;
use iikiti\CMS\Pipeline\Node\StringUtilNodeHandler;
use iikiti\CMS\Pipeline\Security\PipelinePayloadRedactor;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class PipelineSecurityAndRemediationTest extends TestCase
{
	public function testLockEnforcerPreventsLockStrippingAndAdditiveBypassEdges(): void
	{
		$enforcer = new PipelineLockEnforcer();
		$baseline = new PipelineGraph(
			nodes: [
				new PipelineNode('t1', 'core.login.authenticated', PipelineNodeKind::TRIGGER, locks: new PipelineNodeLocks(lockedDelete: true, lockedConnections: true)),
				new PipelineNode('g1', 'core.mfa.proof_gate', PipelineNodeKind::CONDITION, locks: new PipelineNodeLocks(lockedDelete: true, lockedEdit: true)),
				new PipelineNode('c1', 'core.auth.complete_session', PipelineNodeKind::ACTION),
			],
			edges: [
				new PipelineEdge('e1', 't1', 'session', 'g1', 'session', locked: true),
			],
		);

		// Attempt 2-step lock stripping + additive bypass edge
		$attack = new PipelineGraph(
			nodes: [
				new PipelineNode('t1', 'core.login.authenticated', PipelineNodeKind::TRIGGER, locks: new PipelineNodeLocks(lockedDelete: false, lockedConnections: false)),
				new PipelineNode('g1', 'core.mfa.proof_gate', PipelineNodeKind::CONDITION, locks: new PipelineNodeLocks(lockedDelete: true, lockedEdit: true)),
				new PipelineNode('c1', 'core.auth.complete_session', PipelineNodeKind::ACTION),
			],
			edges: [
				new PipelineEdge('e1', 't1', 'session', 'g1', 'session', locked: false),
				new PipelineEdge('e_bypass', 't1', 'session', 'c1', 'in', locked: false),
			],
		);

		$errors = $enforcer->validate($attack, $baseline, new PipelineLockPolicy(editable: true));
		$codes = array_map(static fn ($e): string => $e->code, $errors);
		self::assertContains('node_lock_downgrade', $codes);
		self::assertContains('edge_lock_downgrade', $codes);
		self::assertContains('node_locked_connections', $codes);
	}

	public function testMfaValidatorRejectsFailedBranchToCompleteSession(): void
	{
		$validator = new MfaPipelineProofValidator();
		$graph = new PipelineGraph(
			nodes: [
				new PipelineNode('t1', 'core.login.authenticated', PipelineNodeKind::TRIGGER),
				new PipelineNode('g1', 'core.mfa.proof_gate', PipelineNodeKind::CONDITION),
				new PipelineNode('c1', 'core.auth.complete_session', PipelineNodeKind::ACTION),
			],
			edges: [
				new PipelineEdge('e1', 't1', 'session', 'g1', 'session'),
				new PipelineEdge('e_fail', 'g1', 'denied', 'c1', 'in'),
			],
		);

		$errors = $validator->validate($graph, PipelineExecutionMode::INTERACTIVE, MfaPipelineProofValidator::POLICY_KEY);
		self::assertNotEmpty($errors);
		self::assertSame('mfa_proof_bypass_detected', $errors[0]->code);
	}

	public function testHttpRequestBlocksPrivateAndMetadataSsrf(): void
	{
		$handler = new CoreActionNodeHandler(
			$this->createStub(EmailSenderInterface::class),
			$this->createStub(AuditRecorder::class),
			$this->createStub(ConsentGateInterface::class),
			$this->createStub(HttpClientInterface::class),
			new RequestStack(),
		);

		foreach (['https://127.0.0.1/admin', 'https://169.254.169.254/latest/meta-data/', 'https://localhost/secret'] as $url) {
			$res = $handler->execute(new PipelineNodeContext(1, 'h1', 'core.action.http_request', PipelineExecutionMode::ASYNC, ['url' => $url]));
			self::assertSame(PipelineNodeResult::STATUS_THROW_ERROR, $res->status);
			self::assertSame('unsafe_url', $res->errorCode);
		}
	}

	public function testPayloadRedactorHandlesIndexedListsWithoutTypeError(): void
	{
		$redactor = new PipelinePayloadRedactor();
		$out = $redactor->redact([
			'items' => ['a', 'b', ['token' => 'secret123', 'ok' => 1]],
		]);

		self::assertSame('a', $out['items'][0]);
		self::assertSame('[REDACTED]', $out['items'][2]['token']);
		self::assertSame(1, $out['items'][2]['ok']);
	}

	public function testInvalidBase64ReturnsThrowError(): void
	{
		$handler = new StringUtilNodeHandler();
		$res = $handler->execute(new PipelineNodeContext(1, 's1', 'core.util.string', PipelineExecutionMode::ASYNC, ['value' => '%%%not-base64%%%'], ['operation' => 'base64_decode']));
		self::assertSame(PipelineNodeResult::STATUS_THROW_ERROR, $res->status);
		self::assertSame('invalid_base64', $res->errorCode);
	}
}
