<?php declare(strict_types = 1);

// Usage: tools/profile.php <name> [--php|--flags]
// Without a mode, writes composer.<name>.json: the project's composer.json resolved as the profile says.

$root = dirname(__DIR__);
$name = $argv[1] ?? '';
$mode = $argv[2] ?? null;

$profileFile = $root . '/tools/profiles/' . $name . '.json';
if (preg_match('~^[a-z0-9-]+$~', $name) !== 1 || !is_file($profileFile)) {
	fwrite(STDERR, sprintf("Unknown profile \"%s\".\n", $name));
	exit(1);
}

$profile = json_decode((string) file_get_contents($profileFile), true, 512, JSON_THROW_ON_ERROR);

if ($mode === '--php') {
	echo $profile['php'] ?? 'php', "\n";
	exit(0);
}

if ($mode === '--flags') {
	echo implode(' ', $profile['update-flags'] ?? []), "\n";
	exit(0);
}

$composer = json_decode((string) file_get_contents($root . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
// PHPStan reads the vendor directory from the composer file COMPOSER names, not from COMPOSER_VENDOR_DIR.
$composer['config']['vendor-dir'] = 'vendor-' . $name;
if (isset($profile['platform-php'])) {
	$composer['config']['platform']['php'] = $profile['platform-php'];
}

file_put_contents(
	$root . '/composer.' . $name . '.json',
	json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n",
);
