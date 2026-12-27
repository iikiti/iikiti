<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\External\Model;

enum ExternalAuthType: string
{
	case None = 'none';
	case HttpsToken = 'https_token';
	case SshKey = 'ssh_key';
}
