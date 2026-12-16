<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Socket;

interface SocketCoercerInterface
{
	public function supports(string $fromType, string $toType): bool;

	public function coerce(mixed $value, string $fromType, string $toType): mixed;
}
