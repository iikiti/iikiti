<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Privacy;

use iikiti\CMS\Privacy\DataSubjectContributorInterface;
use PHPUnit\Framework\TestCase;

/**
 * Architectural compliance test verifying that every first-party plugin declaring
 * `privacy.handles_personal_data: true` either provides a {@see DataSubjectContributorInterface}
 * implementation or is on the explicit stateless/outbound-only allowlist.
 */
final class PrivacyDsarComplianceTest extends TestCase
{
	/**
	 * Stateless, client-side, or outbound-only plugins with no local PII database tables.
	 *
	 * @var list<string>
	 */
	private const array STATELESS_ALLOWLIST = [
		'iikiti-privacy-dsar',
		'iikiti-embeds',
		'iikiti-captcha',
		'iikiti-spam-akismet',
		'iikiti-content-optimization',
		'iikiti-ai-authoring',
		'iikiti-ecommerce-stripe',
		'iikiti-ecommerce-adyen',
		'iikiti-ecommerce-paypal',
		'iikiti-ecommerce-square',
		'iikiti-ecommerce-tax-stripe',
		'iikiti-ecommerce-tax-avalara',
		'iikiti-ecommerce-tax-taxjar',
		'iikiti-ecommerce-shipping-easypost',
		'iikiti-ecommerce-shipping-shippo',
		'iikiti-ecommerce-shipping-ups',
		'iikiti-ecommerce-shipping-fedex',
		'iikiti-ecommerce-shipping-usps',
		'iikiti-ecommerce-shipping-canadapost',
		'iikiti-ecommerce-shipping-dhl',
		'iikiti-ecommerce-inventory',
		'iikiti-forms-analytics',
		'iikiti-forms-constant-contact',
		'iikiti-forms-zapier',
		'iikiti-connector-slack',
		'iikiti-connector-teams',
	];

	public function testPersonalDataPluginsProvideDataSubjectContributors(): void
	{
		$pluginsRoot = dirname(__DIR__, 2).'/plugins';
		$entries = scandir($pluginsRoot);
		self::assertIsArray($entries);

		$missing = [];
		$checked = 0;

		foreach ($entries as $slug) {
			if ('.' === $slug || '..' === $slug) {
				continue;
			}
			$manifestPath = $pluginsRoot.'/'.$slug.'/plugin.json';
			if (!is_file($manifestPath)) {
				continue;
			}

			$decoded = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
			if (!\is_array($decoded) || !(bool) ($decoded['privacy']['handles_personal_data'] ?? false)) {
				continue;
			}
			++$checked;

			if (\in_array($slug, self::STATELESS_ALLOWLIST, true)) {
				continue;
			}

			if (!$this->pluginHasContributor($pluginsRoot.'/'.$slug.'/src')) {
				$missing[] = $slug;
			}
		}

		self::assertGreaterThan(0, $checked);
		self::assertSame(
			[],
			$missing,
			'Plugins declaring privacy.handles_personal_data=true must implement DataSubjectContributorInterface: '.implode(', ', $missing),
		);
	}

	private function pluginHasContributor(string $srcDir): bool
	{
		if (!is_dir($srcDir)) {
			return false;
		}
		$iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($srcDir, \FilesystemIterator::SKIP_DOTS));
		/** @var \SplFileInfo $file */
		foreach ($iterator as $file) {
			if (!$file->isFile() || 'php' !== $file->getExtension()) {
				continue;
			}
			$content = (string) file_get_contents($file->getPathname());
			if (str_contains($content, 'implements DataSubjectContributorInterface')) {
				return true;
			}
		}

		return false;
	}
}
