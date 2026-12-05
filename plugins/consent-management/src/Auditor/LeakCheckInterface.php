<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Auditor;

use iikiti\CMS\Entity\Object\Site;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pluggable check executed by {@see ConsentLeakAuditorService}.
 */
interface LeakCheckInterface
{
	/**
	 * @return list<array{
	 *   layer:string,
	 *   severity:string,
	 *   resourceType:string,
	 *   identifier:string,
	 *   offendingPlugin:?string,
	 *   message:string,
	 *   remediation:string
	 * }>
	 */
	public function check(Response $response, string $url, string $profile, Site $site): array;
}
