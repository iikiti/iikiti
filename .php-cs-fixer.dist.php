<?php

$finder = (new PhpCsFixer\Finder())->
	in(__DIR__)->
	exclude('var')->
	notPath('config/reference.php')
;

return (new PhpCsFixer\Config())->
	setRiskyAllowed(true)->
	setRules([
		'@Symfony' => true,
		'@PHP8x5Migration' => true,
		'no_unused_imports' => true,
		'operator_linebreak' => ['position' => 'end'],
		'phpdoc_to_comment' => false,
		'class_definition' => [
			'single_line' => false,
		],
		'declare_strict_types' => true,
	])->
	setFinder($finder)->
	setIndent("\t")
;
