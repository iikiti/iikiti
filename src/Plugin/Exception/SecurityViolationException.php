<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\Exception;

/**
 * Thrown when a plugin fails a supply-chain or path safety check.
 */
class SecurityViolationException extends PluginException
{
}
