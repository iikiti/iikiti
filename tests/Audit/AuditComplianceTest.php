<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;
use iikiti\CMS\Audit\AuditActionRegistry;
use iikiti\CMS\Query\Table\TableProviderInterface;
use PHPUnit\Framework\TestCase;

/**
 * Architecture & compliance test suite enforcing audit logging rules across
 * all core features (src/) and bundled plugins (plugins/).
 */
final class AuditComplianceTest extends TestCase
{
	private const ACTION_REGEX = '/^[a-z][a-z0-9_]{1,31}$/D';

	public function testNoDirectAuditLoggerUsageOutsideAuditSubsystem(): void
	{
		$violations = [];
		foreach ($this->collectPhpFiles() as $file) {
			if (str_contains($file, '/src/Audit/')) {
				continue;
			}
			$content = file_get_contents($file);
			if (false === $content) {
				continue;
			}
			if (1 === preg_match('/use\s+iikiti\\\\CMS\\\\Audit\\\\AuditLogger\b/', $content)) {
				$violations[] = $this->relativePath($file);
			}
		}

		self::assertSame([], $violations, 'Direct AuditLogger usage is prohibited outside src/Audit/. Use AuditRecorder instead.');
	}

	public function testNoDirectAuditLogEntryInstantiationOutsideAuditSubsystem(): void
	{
		$violations = [];
		foreach ($this->collectPhpFiles() as $file) {
			if (str_contains($file, '/src/Audit/')) {
				continue;
			}
			$content = file_get_contents($file);
			if (false === $content) {
				continue;
			}
			if (1 === preg_match('/new\s+(?:\\\\?iikiti\\\\CMS\\\\Entity\\\\)?AuditLogEntry\b/', $content)) {
				$violations[] = $this->relativePath($file);
			}
		}

		self::assertSame([], $violations, 'Direct AuditLogEntry instantiation is prohibited outside src/Audit/. Use AuditRecorder instead.');
	}

	public function testAllRegisteredPluginAuditActionsMatchFormat(): void
	{
		$providers = $this->instantiateAllAuditActionProviders();
		$registry = new AuditActionRegistry($providers);

		foreach ($registry->all() as $action) {
			self::assertMatchesRegularExpression(self::ACTION_REGEX, $action, sprintf('Registered audit action "%s" must match %s.', $action, self::ACTION_REGEX));
		}
	}

	public function testAllLiteralAuditRecorderActionsAreValidAndRegistered(): void
	{
		$registry = new AuditActionRegistry($this->instantiateAllAuditActionProviders());
		$violations = [];

		foreach ($this->collectPhpFiles() as $file) {
			$content = file_get_contents($file);
			if (false === $content || !str_contains($content, 'AuditRecorder')) {
				continue;
			}

			// Match named `action: '...'` calls on AuditRecorder
			if (1 <= preg_match_all('/\baction\s*:\s*[\'"]([^\'"]+)[\'"]/', $content, $matches)) {
				foreach ($matches[1] as $action) {
					if (!$registry->isValid($action)) {
						$violations[] = sprintf('%s: unregistered/invalid action "%s"', $this->relativePath($file), $action);
					}
				}
			}
		}

		self::assertSame([], $violations, 'All AuditRecorder actions must match ^[a-z][a-z0-9_]{1,31}$ and be registered in AuditLogEntry::ACTIONS or an AuditActionProviderInterface.');
	}

	public function testAllTableProvidersConstructValidTableDefinitions(): void
	{
		$checked = 0;
		foreach ($this->collectPhpFiles() as $file) {
			$content = file_get_contents($file);
			if (false === $content || !str_contains($content, 'implements TableProviderInterface')) {
				continue;
			}
			if (1 === preg_match('/namespace\s+([^;]+);/', $content, $ns) && 1 === preg_match('/class\s+([A-Za-z0-9_]+)/', $content, $cls)) {
				$fqcn = trim($ns[1]).'\\'.trim($cls[1]);
				if (class_exists($fqcn) && is_subclass_of($fqcn, TableProviderInterface::class)) {
					$tables = $fqcn::getTables();
					self::assertNotEmpty($tables, sprintf('%s::getTables() returned no table definitions.', $fqcn));
					++$checked;
				}
			}
		}

		self::assertGreaterThan(0, $checked, 'Expected at least one TableProviderInterface implementation.');
	}

	/**
	 * @return list<AuditActionProviderInterface>
	 */
	private function instantiateAllAuditActionProviders(): array
	{
		$providers = [];
		foreach ($this->collectPhpFiles() as $file) {
			$content = file_get_contents($file);
			if (false === $content || !str_contains($content, 'implements AuditActionProviderInterface')) {
				continue;
			}
			if (1 === preg_match('/namespace\s+([^;]+);/', $content, $ns) && 1 === preg_match('/class\s+([A-Za-z0-9_]+)/', $content, $cls)) {
				$fqcn = trim($ns[1]).'\\'.trim($cls[1]);
				if (class_exists($fqcn)) {
					$instance = new $fqcn();
					if ($instance instanceof AuditActionProviderInterface) {
						$providers[] = $instance;
					}
				}
			}
		}

		return $providers;
	}

	/**
	 * @return list<string>
	 */
	private function collectPhpFiles(): array
	{
		$root = dirname(__DIR__, 2);
		$dirs = [$root.'/src', $root.'/plugins'];
		$files = [];
		foreach ($dirs as $dir) {
			if (!is_dir($dir)) {
				continue;
			}
			$iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir));
			/** @var \SplFileInfo $info */
			foreach ($iterator as $info) {
				if ($info->isFile() && 'php' === $info->getExtension()) {
					$path = str_replace('\\', '/', $info->getPathname());
					if (str_contains($path, '/tests/') || str_contains($path, '/vendor/')) {
						continue;
					}
					$files[] = $path;
				}
			}
		}

		return $files;
	}

	private function relativePath(string $path): string
	{
		$root = str_replace('\\', '/', dirname(__DIR__, 2)).'/';

		return str_starts_with($path, $root) ? substr($path, strlen($root)) : $path;
	}
}
