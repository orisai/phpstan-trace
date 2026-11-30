<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

use PhpParser\Node;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PHPStan\Analyser\Scope;
use function spl_object_id;

// The two-phase scope tier as a service: a whole walk of a body feeds its ScopeFacts first (every node, through the
// one ScopeFeed), then marks it complete, so an answer asked afterwards never depends on what a consumer's rule happened
// to feed before. The closures and arrow functions the body declares are fed by the same walk and completed with it.
// Feeding is a join, so a pass after (or beside) a consumer's own feeding changes nothing it already knew and completes
// the rest; a second pass over a complete body is skipped.
final class ScopePass
{

	private ScopeFeed $feed;

	private static int $passes = 0;

	public function __construct(ScopeFeed $feed)
	{
		$this->feed = $feed;
	}

	public static function passes(): int
	{
		return self::$passes;
	}

	// Feeds the body's scope tier from the walk; false (nothing completed) when the walk did not cover the body.
	public function run(VariableEffects $facts, ScopeWalk $walk): bool
	{
		if ($facts->scope()->isComplete()) {
			return true;
		}

		self::$passes++;
		$bodies = [];
		$walked = $walk->walk(function (Node $node, Scope $scope) use ($facts, &$bodies): void {
			$owner = self::owner($facts, $node);
			$bodies[spl_object_id($owner)] = $owner;
			$this->feed->feed($node, $scope, $owner);
		});
		if (!$walked) {
			return false;
		}

		$bodies[spl_object_id($facts)] = $facts;
		foreach ($bodies as $body) {
			$body->scope()->complete();
		}

		return true;
	}

	// The facts of the innermost function-like of the body holding the node: the body's own, or a declared closure's.
	private static function owner(VariableEffects $facts, Node $node): VariableEffects
	{
		while (!$facts->flow()->knows($node)) {
			$declaration = $facts->structure()->closureAround($node);
			if ($declaration === null) {
				break;
			}

			$declared = $declaration->getNode();
			if (!$declared instanceof Closure && !$declared instanceof ArrowFunction) {
				break;
			}

			$facts = $declaration->effects();
		}

		return $facts;
	}

}
