<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\Exception;

/**
 * Thrown when a plugin attempts to use the reserved iikiti namespace.
 */
class NamespaceViolationException extends PluginException
{
}
