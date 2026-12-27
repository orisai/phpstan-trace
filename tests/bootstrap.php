<?php declare(strict_types = 1);

$vendorDirectory = getenv('COMPOSER_VENDOR_DIR');
if (!is_string($vendorDirectory) || $vendorDirectory === '') {
	$vendorDirectory = 'vendor';
}

require __DIR__ . '/../' . $vendorDirectory . '/autoload.php';
require __DIR__ . '/Unit/mark.php';

// PHP 7.4's recursive mkdir() fails when a parallel worker creates a parent at the same time.
foreach ([__DIR__ . '/../var', __DIR__ . '/../var/tests'] as $directory) {
	@mkdir($directory);
}

// PHPStan changes its output inside a coding agent (PHPStan\Internal\AgentDetector::ENV_VARS, phpstan 2.2.16).
foreach ([
	'AUGMENT_AGENT',
	'AMP_CURRENT_THREAD_ID',
	'AI_AGENT',
	'CURSOR_TRACE_ID',
	'CURSOR_AGENT',
	'GEMINI_CLI',
	'CODEX_SANDBOX',
	'CODEX_THREAD_ID',
	'OPENCODE_CLIENT',
	'OPENCODE',
	'CLAUDECODE',
	'CLAUDE_CODE',
	'REPL_ID',
] as $agentVariable) {
	putenv($agentVariable);
	unset($_SERVER[$agentVariable], $_ENV[$agentVariable]);
}
