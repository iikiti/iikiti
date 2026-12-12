<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoScim\Dto;

use iikiti\Extension\SsoScim\Entity\ScimClient;

final readonly class ScimClientContext
{
	public const string REQUEST_ATTRIBUTE = '_iikiti_scim_client_context';

	public function __construct(
		public ScimClient $client,
		public int $clientId,
		public int $siteId,
	) {
	}

	public function isGlobal(): bool
	{
		return 0 === $this->siteId;
	}
}
