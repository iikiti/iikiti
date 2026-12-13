<?php

declare(strict_types=1);

use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__).'/vendor/autoload.php';

// Register isolated plugin Composer packages (`cms/extensions/vendor/`) for unit tests that don't boot Kernel,
// without loading `cms/extensions/vendor/autoload.php` (which would overwrite root Composer\InstalledVersions).
$pluginVendorDir = dirname(__DIR__).'/cms/extensions/vendor';
$pluginComposerDir = $pluginVendorDir.'/composer';
if (is_dir($pluginComposerDir)) {
	$pluginLoader = new \Composer\Autoload\ClassLoader($pluginVendorDir);
	if (is_file($pluginComposerDir.'/autoload_namespaces.php')) {
		$map = require $pluginComposerDir.'/autoload_namespaces.php';
		if (is_array($map)) {
			foreach ($map as $ns => $paths) {
				$pluginLoader->set($ns, $paths);
			}
		}
	}
	if (is_file($pluginComposerDir.'/autoload_psr4.php')) {
		$map = require $pluginComposerDir.'/autoload_psr4.php';
		if (is_array($map)) {
			foreach ($map as $ns => $paths) {
				$pluginLoader->setPsr4($ns, $paths);
			}
		}
	}
	if (is_file($pluginComposerDir.'/autoload_classmap.php')) {
		$classMap = require $pluginComposerDir.'/autoload_classmap.php';
		if (is_array($classMap)) {
			$pluginLoader->addClassMap($classMap);
		}
	}
	$pluginLoader->register(false);
}

if (file_exists(dirname(__DIR__).'/config/bootstrap.php')) {
	require dirname(__DIR__).'/config/bootstrap.php';
} elseif (method_exists(Dotenv::class, 'bootEnv')) {
	new Dotenv()->bootEnv(dirname(__DIR__).'/.env');
}
