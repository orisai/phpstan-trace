<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

use PhpParser\Node;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PHPStan\Analyser\Scope;
use function array_values;
use function spl_object_id;

/**
 * The two-phase scope tier as a service: a whole walk of a body feeds its ScopeFacts and those of the closures it
 * declares through the one ScopeFeed, then completes them.
 */
final class ScopePass
{

	private ScopeFeed $feed;

	private static int $passes = 0;

	private static int $fed = 0;

	public function __construct(ScopeFeed $feed)
	{
		$this->feed = $feed;
	}

	public static function passes(): int
	{
		return self::$passes;
	}

	/** The nodes the passes of the process fed. */
	public static function fed(): int
	{
		return self::$fed;
	}

	/**
	 * Feeds the body's scope tier from the walk and completes it in the context.
	 *
	 * @param string|null $context the class using the trait of a trait method; null: the body's own
	 * @return list<string>|null the files the walks completing the body depended on; null (nothing completed) when the
	 *     walk did not cover the body
	 */
	public function run(VariableEffects $facts, ScopeWalk $walk, ?string $context = null): ?array
	{
		$stage = $this->stage($facts, $walk, $context);

		return $stage !== null ? $stage->keep() : null;
	}

	/**
	 * The walk run once for the caller's own use of it too: what it feeds is staged and enters the facts only when the
	 * caller keeps it (ScopeStage::keep()).
	 *
	 * @param (callable(Node, Scope): void)|null $observe sees every node first; a body complete in the context is
	 *     walked only for it, feeding nothing, and without it not at all
	 * @return ScopeStage|null null when the walk did not cover the body
	 */
	public function stage(
		VariableEffects $facts,
		ScopeWalk $walk,
		?string $context = null,
		?callable $observe = null
	): ?ScopeStage
	{
		$context ??= '';
		if ($facts->scope()->isComplete($context)) {
			if ($observe === null) {
				return new ScopeStage([], $context, $facts->scope()->dependencies(), $facts);
			}

			$dependencies = $walk->walk($observe);

			return $dependencies !== null ? new ScopeStage([], $context, $dependencies, $facts) : null;
		}

		self::$passes++;
		$staged = [];
		$dependencies = $walk->walk(function (Node $node, Scope $scope) use ($facts, $observe, &$staged): void {
			if ($observe !== null) {
				$observe($node, $scope);
			}

			self::$fed++;
			$owner = self::owner($facts, $node);
			$staged[spl_object_id($owner)] ??= [$owner, new ScopeFacts($owner)];
			$this->feed->feed($node, $scope, $owner, $staged[spl_object_id($owner)][1]);
		});
		if ($dependencies === null) {
			return null;
		}

		$staged[spl_object_id($facts)] ??= [$facts, new ScopeFacts($facts)];

		return new ScopeStage(array_values($staged), $context, $dependencies, $facts);
	}

	/** The facts of the innermost function-like of the body holding the node: the body's own, or a declared closure's. */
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
