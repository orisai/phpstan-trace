<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

use PhpParser\Node;
use PHPStan\Analyser\Scope;

/**
 * A PHPStan walk of one body its caller can run when asked (its own analysis replayed, a NodeScopeResolver pass): it
 * hands every node of the body, in PHPStan's order, with the scope PHPStan has there. It returns the files the walk
 * depended on besides the body's own (what PHPStan's processFileNodes() returns, resolved to paths), null when it did
 * not walk the whole body.
 */
interface ScopeWalk
{

	/**
	 * @param callable(Node, Scope): void $visit
	 * @return list<string>|null
	 */
	public function walk(callable $visit): ?array;

}
