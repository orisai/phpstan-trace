<?php declare(strict_types = 1);

// Nodes of the analysed first-party PHP files of the generated app (argv[2..]) and of their function-like bodies.

require 'phar://' . $argv[1] . '/vendor/autoload.php';

use PhpParser\Node;
use PhpParser\ParserFactory;

$parser = (new ParserFactory())->createForNewestSupportedVersion();
$files = 0;
$total = 0;
$bodies = 0;
$inBodies = 0;
$methods = 0;
$closures = 0;
$functions = 0;
$scripts = 0;
$size = static function ($node) use (&$size): int {
	if (is_array($node)) {
		$n = 0;
		foreach ($node as $item) {
			if ($item instanceof Node) {
				$n += $size($item);
			}
		}

		return $n;
	}

	$n = 1;
	foreach ($node->getSubNodeNames() as $name) {
		$sub = $node->$name;
		if ($sub instanceof Node || is_array($sub)) {
			$n += $size($sub);
		}
	}

	return $n;
};
foreach (array_slice($argv, 2) as $root) {
	foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $f) {
		if ($f->getExtension() !== 'php') {
			continue;
		}

		$ast = $parser->parse(file_get_contents($f->getPathname()));
		$files++;
		$total += $size($ast);
		$hasTop = false;
		foreach ($ast as $stmt) {
			if (!$stmt instanceof Node\Stmt\Namespace_ && !$stmt instanceof Node\Stmt\ClassLike && !$stmt instanceof Node\Stmt\Use_ && !$stmt instanceof Node\Stmt\Declare_ && !$stmt instanceof Node\Stmt\Function_) {
				$hasTop = true;
			}
		}

		$scripts += $hasTop ? 1 : 0;
		foreach ((new PhpParser\NodeFinder())->find($ast, static fn (Node $n): bool => $n instanceof Node\FunctionLike) as $fl) {
			$bodies++;
			if ($fl instanceof Node\Stmt\ClassMethod) {
				$methods++;
				$inBodies += $size($fl);
			} elseif ($fl instanceof Node\Stmt\Function_) {
				$functions++;
				$inBodies += $size($fl);
			} else {
				$closures++;
			}
		}
	}
}

echo json_encode(compact('files', 'total', 'bodies', 'methods', 'functions', 'closures', 'scripts', 'inBodies'), JSON_PRETTY_PRINT), "\n";
