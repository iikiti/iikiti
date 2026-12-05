<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Ensures plugins calling cookie APIs (`setcookie`, `Cookie::create`,
 * `$headers->setCookie`) declare cookies in `plugin.json` (`privacy.cookies`)
 * or implement `ConsentDeclarationProviderInterface`.
 *
 * @implements Rule<Node\Expr>
 */
final class NoUndeclaredPluginCookieRule implements Rule
{
	/** @var array<string, bool> */
	private array $pluginHasCookieDeclaration = [];

	public function getNodeType(): string
	{
		return Node\Expr::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		$file = str_replace('\\', '/', $scope->getFile());
		if (1 !== preg_match('#/plugins/([^/]+)/src/#', $file, $matches)) {
			return [];
		}

		$isCookieCall = false;
		if ($node instanceof FuncCall && $node->name instanceof Name && 'setcookie' === strtolower($node->name->toString())) {
			$isCookieCall = true;
		} elseif (
			$node instanceof StaticCall &&
			$node->class instanceof Name &&
			Cookie::class === $scope->resolveName($node->class) &&
			$node->name instanceof Identifier &&
			'create' === $node->name->toString()
		) {
			$isCookieCall = true;
		} elseif (
			$node instanceof MethodCall &&
			$node->name instanceof Identifier &&
			'setCookie' === $node->name->toString()
		) {
			$isCookieCall = true;
		}

		if (!$isCookieCall) {
			return [];
		}

		$pluginSlug = $matches[1];
		$pluginRoot = substr($file, 0, (int) strpos($file, '/plugins/'.$pluginSlug.'/src/')).'/plugins/'.$pluginSlug;
		if ($this->hasCookieDeclaration($pluginRoot)) {
			return [];
		}

		return [
			RuleErrorBuilder::message(sprintf(
				'Plugin "%s" sets a cookie without declaring it in plugin.json ("privacy.cookies") or implementing iikiti\\CMS\\Consent\\ConsentDeclarationProviderInterface.',
				$pluginSlug,
			))->identifier('iikiti.consent.noUndeclaredPluginCookie')->build(),
		];
	}

	private function hasCookieDeclaration(string $pluginRoot): bool
	{
		if (isset($this->pluginHasCookieDeclaration[$pluginRoot])) {
			return $this->pluginHasCookieDeclaration[$pluginRoot];
		}

		$manifestPath = $pluginRoot.'/plugin.json';
		if (is_file($manifestPath)) {
			$decoded = json_decode((string) file_get_contents($manifestPath), true);
			if (is_array($decoded) && is_array($decoded['privacy']['cookies'] ?? null) && [] !== $decoded['privacy']['cookies']) {
				return $this->pluginHasCookieDeclaration[$pluginRoot] = true;
			}
		}

		$srcDir = $pluginRoot.'/src';
		if (is_dir($srcDir)) {
			$iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($srcDir, \FilesystemIterator::SKIP_DOTS));
			foreach ($iterator as $fileInfo) {
				if (!$fileInfo instanceof \SplFileInfo || 'php' !== $fileInfo->getExtension()) {
					continue;
				}
				$contents = (string) file_get_contents($fileInfo->getPathname());
				if (str_contains($contents, 'ConsentDeclarationProviderInterface')) {
					return $this->pluginHasCookieDeclaration[$pluginRoot] = true;
				}
			}
		}

		return $this->pluginHasCookieDeclaration[$pluginRoot] = false;
	}
}
