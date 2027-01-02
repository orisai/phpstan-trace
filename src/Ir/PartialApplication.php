<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Ir;

use PhpParser\Node\Arg;
use PhpParser\Node\ArgPlaceholder;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\VariadicPlaceholder;
use function array_slice;
use function count;

/**
 * The arguments a call of a partial application (`f(1, ?)`, `f(?, ...)`) hands the function it applies.
 */
final class PartialApplication
{

	private function __construct()
	{
	}

	/** Whether the call creates a closure fixing or reordering arguments, which a first-class callable does not. */
	public static function applies(Expr $expr): bool
	{
		return $expr instanceof CallLike && $expr->isPartialFunctionApplication() && !$expr->isFirstClassCallable();
	}

	/**
	 * @param array<Arg> $args the arguments the created closure is called with
	 * @param Expr $unknown stands for a placeholder no argument is known to fill
	 * @return list<Arg>
	 */
	public static function arguments(CallLike $partial, array $args, Expr $unknown): array
	{
		$positional = [];
		$unmatched = [];
		foreach ($args as $arg) {
			if ($unmatched === [] && !$arg->unpack && $arg->name === null) {
				$positional[] = $arg;
			} else {
				$unmatched[] = new Arg($arg->value, false, true, $arg->getAttributes());
			}
		}

		$applied = [];
		$named = [];
		$next = 0;
		$open = false;
		foreach ($partial->getRawArgs() as $raw) {
			if ($raw instanceof VariadicPlaceholder) {
				$open = true;

				continue;
			}

			if ($raw instanceof ArgPlaceholder) {
				$filled = $positional[$next++] ?? null;
				$raw = new Arg(
					$filled === null ? $unknown : $filled->value,
					false,
					false,
					$filled === null ? $partial->getAttributes() : $filled->getAttributes(),
					$raw->name,
				);
			}

			if ($raw->name === null) {
				$applied[] = $raw;
			} else {
				$named[] = $raw;
			}
		}

		if ($open && $next < count($positional)) {
			$rest = array_slice($positional, $next);
			if ($named === []) {
				return [...$applied, ...$rest, ...$unmatched];
			}

			// Which parameters are left for them depends on the function's own.
			foreach ($rest as $arg) {
				$unmatched[] = new Arg($arg->value, false, true, $arg->getAttributes());
			}
		}

		return [...$applied, ...$unmatched, ...$named];
	}

}
