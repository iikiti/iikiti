<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Core;

use iikiti\CMS\Pipeline\Contract\PipelineDefinitionDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineDefinitionProviderInterface;
use iikiti\CMS\Pipeline\Model\PipelineEdge;
use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Model\PipelineGraph;
use iikiti\CMS\Pipeline\Model\PipelineLockPolicy;
use iikiti\CMS\Pipeline\Model\PipelineNode;
use iikiti\CMS\Pipeline\Model\PipelineNodeKind;
use iikiti\CMS\Pipeline\Model\PipelineNodeLocks;

final class CorePipelineDefinitionProvider implements PipelineDefinitionProviderInterface
{
	/**
	 * @return list<PipelineDefinitionDescriptor>
	 */
	public function getDefinitions(): array
	{
		return [
			new PipelineDefinitionDescriptor(
				definitionKey: 'core.login_mfa',
				slug: 'core-login-mfa',
				name: 'Login & MFA Progression',
				category: 'authentication',
				executionMode: PipelineExecutionMode::INTERACTIVE,
				graph: new PipelineGraph(
					nodes: [
						new PipelineNode('trigger_login', 'core.login.authenticated', PipelineNodeKind::TRIGGER, 'Primary Login', position: ['x' => 40.0, 'y' => 120.0], locks: new PipelineNodeLocks(lockedDelete: true, lockedEdit: true, lockedConnections: true)),
						new PipelineNode('mfa_proof_gate', 'core.mfa.proof_gate', PipelineNodeKind::CONDITION, 'MFA Proof Gate', position: ['x' => 360.0, 'y' => 120.0], locks: new PipelineNodeLocks(lockedDelete: true, lockedEdit: true, lockedConnections: true)),
						new PipelineNode('auth_complete', 'core.auth.complete_session', PipelineNodeKind::ACTION, 'Complete Session', position: ['x' => 680.0, 'y' => 120.0], locks: new PipelineNodeLocks(lockedDelete: true)),
					],
					edges: [
						new PipelineEdge('e_login_proof', 'trigger_login', 'session', 'mfa_proof_gate', 'session', locked: true),
						new PipelineEdge('e_proof_complete', 'mfa_proof_gate', 'out', 'auth_complete', 'in', locked: true),
					],
				),
				ownerType: 'core',
				description: 'System interactive pipeline governing post-login MFA verification and session completion.',
				lockPolicy: new PipelineLockPolicy(deletable: false, editable: true, disableable: false, duplicatable: true),
				policyKey: MfaPipelineProofValidator::POLICY_KEY,
			),
			new PipelineDefinitionDescriptor(
				definitionKey: 'core.user_onboarding',
				slug: 'core-user-onboarding',
				name: 'User Onboarding Notification',
				category: 'notifications',
				executionMode: PipelineExecutionMode::ASYNC,
				graph: new PipelineGraph(
					nodes: [
						new PipelineNode('t_user', 'core.user.created', PipelineNodeKind::TRIGGER, 'User Created', position: ['x' => 40.0, 'y' => 120.0], locks: new PipelineNodeLocks(lockedDelete: true)),
						new PipelineNode('a_email', 'core.action.send_email', PipelineNodeKind::ACTION, 'Welcome Email', config: ['subject' => 'Welcome!'], position: ['x' => 360.0, 'y' => 120.0]),
					],
					edges: [
						new PipelineEdge('e1', 't_user', 'email', 'a_email', 'recipient'),
					],
				),
				ownerType: 'core',
				description: 'Sends welcome notifications when a new user account is created.',
				lockPolicy: new PipelineLockPolicy(deletable: false, editable: true, disableable: true, duplicatable: true),
			),
			new PipelineDefinitionDescriptor(
				definitionKey: 'core.user_deactivation',
				slug: 'core-user-deactivation',
				name: 'User Deactivation Cleanup',
				category: 'security',
				executionMode: PipelineExecutionMode::ASYNC,
				graph: new PipelineGraph(
					nodes: [
						new PipelineNode('t_deact', 'core.user.deactivated', PipelineNodeKind::TRIGGER, 'User Deactivated', position: ['x' => 40.0, 'y' => 120.0], locks: new PipelineNodeLocks(lockedDelete: true)),
						new PipelineNode('a_revoke', 'core.user.revoke_sessions', PipelineNodeKind::ACTION, 'Revoke Sessions', position: ['x' => 360.0, 'y' => 120.0]),
					],
					edges: [
						new PipelineEdge('e1', 't_deact', 'user', 'a_revoke', 'user'),
					],
				),
				ownerType: 'core',
				description: 'Records audit trail and triggers downstream cleanup when a user is deactivated.',
				lockPolicy: new PipelineLockPolicy(deletable: false, editable: true, disableable: true, duplicatable: true),
			),
			new PipelineDefinitionDescriptor(
				definitionKey: 'core.security_alerts',
				slug: 'core-security-alerts',
				name: 'Firewall & Security Alerts',
				category: 'security',
				executionMode: PipelineExecutionMode::ASYNC,
				graph: new PipelineGraph(
					nodes: [
						new PipelineNode('t_fw', 'core.firewall.blocked', PipelineNodeKind::TRIGGER, 'Firewall Blocked', position: ['x' => 40.0, 'y' => 120.0], locks: new PipelineNodeLocks(lockedDelete: true)),
						new PipelineNode('t_str', 'core.transform.json_stringify', PipelineNodeKind::TRANSFORM, 'Format Alert', position: ['x' => 320.0, 'y' => 120.0]),
						new PipelineNode('a_audit', 'core.action.audit_log', PipelineNodeKind::ACTION, 'Log Security Event', config: ['summary' => 'Firewall blocked request'], position: ['x' => 620.0, 'y' => 120.0]),
					],
					edges: [
						new PipelineEdge('e_fw_str', 't_fw', 'record', 't_str', 'value'),
						new PipelineEdge('e_str_audit', 't_str', 'result', 'a_audit', 'summary'),
					],
				),
				ownerType: 'core',
				description: 'Handles firewall block alerts and security notifications.',
				lockPolicy: new PipelineLockPolicy(deletable: false, editable: true, disableable: true, duplicatable: true),
			),
		];
	}
}
