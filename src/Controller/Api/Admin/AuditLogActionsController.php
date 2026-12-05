<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Admin;

use iikiti\CMS\Audit\AuditActionRegistry;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Exposes all registered audit log action identifiers (core + active plugins)
 * for the admin Audit Log viewer filter UI.
 */
#[AsController]
#[IsGranted('ROLE_ADMIN')]
final class AuditLogActionsController extends AbstractController
{
	public function __construct(
		private readonly AuditActionRegistry $actionRegistry,
	) {
	}

	#[Route('/api/admin/audit-logs/actions', name: 'api_admin_audit_logs_actions', methods: ['GET'])]
	public function list(): JsonResponse
	{
		$actions = $this->actionRegistry->all();
		sort($actions);

		return new JsonResponse(['actions' => $actions]);
	}
}
