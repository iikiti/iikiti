<?php

declare(strict_types=1);

namespace iikiti\CMS\Mail;

final class CoreEmailSenderProvider implements EmailSenderProviderInterface
{
	public const string SCHEDULED_CONTENT_ALERT = 'core.scheduled_content_alert';
	public const string ASSET_EXPIRY_ALERT = 'core.asset_expiry_alert';
	public const string WORKFLOW_STEP_ASSIGNED = 'workflow.step_assigned';
	public const string WORKFLOW_COMPLETED = 'workflow.completed';

	public function getEmailSenders(): array
	{
		return [
			new EmailSenderDescriptor(
				key: self::SCHEDULED_CONTENT_ALERT,
				label: 'Scheduled Content Alert',
				ownerPlugin: 'core',
				category: EmailCategory::System,
				critical: false,
				variables: [
					'objectType' => ['type' => 'string', 'label' => 'Object Type', 'required' => true],
					'objectId' => ['type' => 'integer', 'label' => 'Object ID', 'required' => true],
					'message' => ['type' => 'string', 'label' => 'Alert Message', 'required' => true],
				],
				defaultSubject: 'Scheduled publishing halted for {{ objectType }} #{{ objectId }}',
				defaultTextTemplate: 'mail/core/scheduled_content_alert.txt.twig',
				sampleContext: [
					'objectType' => 'page',
					'objectId' => 42,
					'message' => 'Scheduled publishing halted after 3 consecutive failures.',
				],
			),
			new EmailSenderDescriptor(
				key: self::ASSET_EXPIRY_ALERT,
				label: 'Digital Asset Expiry Alert',
				ownerPlugin: 'core',
				category: EmailCategory::System,
				critical: false,
				variables: [
					'subject' => ['type' => 'string', 'label' => 'Alert Subject', 'required' => true],
					'content' => ['type' => 'string', 'label' => 'Alert Content', 'required' => true],
					'importance' => ['type' => 'string', 'label' => 'Importance', 'required' => false],
				],
				defaultSubject: '{{ subject }}',
				defaultTextTemplate: 'mail/core/asset_expiry_alert.txt.twig',
				sampleContext: [
					'subject' => 'Digital assets expiring soon',
					'content' => '2 digital assets will expire within the next 7 days.',
					'importance' => 'medium',
				],
			),
			new EmailSenderDescriptor(
				key: self::WORKFLOW_STEP_ASSIGNED,
				label: 'Workflow Step Assigned',
				ownerPlugin: 'core',
				category: EmailCategory::Transactional,
				critical: false,
				variables: [
					'workflowName' => ['type' => 'string', 'label' => 'Workflow Name', 'required' => true],
					'stepLabel' => ['type' => 'string', 'label' => 'Step Label', 'required' => true],
					'instanceId' => ['type' => 'integer', 'label' => 'Workflow Instance ID', 'required' => true],
					'recipientName' => ['type' => 'string', 'label' => 'Recipient Name', 'required' => false],
				],
				defaultSubject: 'Action required: {{ workflowName }} — {{ stepLabel }}',
				defaultTextTemplate: 'mail/workflow/step_assigned.txt.twig',
				sampleContext: [
					'workflowName' => 'Editorial Review',
					'stepLabel' => 'Legal Approval',
					'instanceId' => 101,
					'recipientName' => 'Alex',
				],
			),
			new EmailSenderDescriptor(
				key: self::WORKFLOW_COMPLETED,
				label: 'Workflow Completed',
				ownerPlugin: 'core',
				category: EmailCategory::Transactional,
				critical: false,
				variables: [
					'workflowName' => ['type' => 'string', 'label' => 'Workflow Name', 'required' => true],
					'instanceId' => ['type' => 'integer', 'label' => 'Workflow Instance ID', 'required' => true],
					'recipientName' => ['type' => 'string', 'label' => 'Recipient Name', 'required' => false],
				],
				defaultSubject: 'Workflow completed: {{ workflowName }}',
				defaultTextTemplate: 'mail/workflow/completed.txt.twig',
				sampleContext: [
					'workflowName' => 'Editorial Review',
					'instanceId' => 101,
					'recipientName' => 'Alex',
				],
			),
		];
	}
}
