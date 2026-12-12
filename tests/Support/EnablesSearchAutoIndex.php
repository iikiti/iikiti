<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Support;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;

/**
 * Opts an integration test class into synchronous FTS auto-indexing
 * (`FTS_AUTO_INDEX=1`) before `setUp()` boots the Symfony kernel, and restores
 * the previous environment state after each test.
 */
trait EnablesSearchAutoIndex
{
	private bool $hadEnvFtsAutoIndex = false;
	private mixed $prevEnvFtsAutoIndex = null;
	private bool $hadServerFtsAutoIndex = false;
	private mixed $prevServerFtsAutoIndex = null;

	#[Before(100)]
	protected function enableSearchAutoIndex(): void
	{
		$this->hadEnvFtsAutoIndex = array_key_exists('FTS_AUTO_INDEX', $_ENV);
		$this->prevEnvFtsAutoIndex = $_ENV['FTS_AUTO_INDEX'] ?? null;
		$this->hadServerFtsAutoIndex = array_key_exists('FTS_AUTO_INDEX', $_SERVER);
		$this->prevServerFtsAutoIndex = $_SERVER['FTS_AUTO_INDEX'] ?? null;

		$_ENV['FTS_AUTO_INDEX'] = '1';
		$_SERVER['FTS_AUTO_INDEX'] = '1';
	}

	#[After]
	protected function restoreSearchAutoIndex(): void
	{
		if ($this->hadEnvFtsAutoIndex) {
			$_ENV['FTS_AUTO_INDEX'] = $this->prevEnvFtsAutoIndex;
		} else {
			unset($_ENV['FTS_AUTO_INDEX']);
		}

		if ($this->hadServerFtsAutoIndex) {
			$_SERVER['FTS_AUTO_INDEX'] = $this->prevServerFtsAutoIndex;
		} else {
			unset($_SERVER['FTS_AUTO_INDEX']);
		}
	}
}
