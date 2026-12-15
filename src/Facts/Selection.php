<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

use OriPhpstan\Trace\Ir\CallableCreation;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Stmt;
use function in_array;
use function substr;

/**
 * The core's own questions about writes, each answered from the effects it takes.
 *
 * @internal
 */
final class Selection
{

	private const SCOPE_FUNCTIONS = ['extract', 'parse_str', 'get_defined_vars', 'compact'];

	private const WRITTEN = [
		Reason::ASSIGN,
		Reason::ASSIGN_OPERATOR,
		Reason::REFERENCE,
		Reason::INCREMENT,
		Reason::LIST,
		Reason::FOREACH,
		Reason::CATCH,
		Reason::REFERENCED,
	];

	private function __construct()
	{
	}

	public static function assignedOnceAsCallableComposition(VariableEffects $effects, string $name): bool
	{
		$bound = false;
		foreach ($effects->effects() as $effect) {
			if (!$effect->getPoint()->isEntry() || $effect->getName() !== $name) {
				continue;
			}

			$reason = $effect->getReason();
			if ($reason->is(Reason::PARAMETER)) {
				if ($reason->getDetail() !== '') {
					return false;
				}

				$bound = true;
			} elseif ($reason->is(Reason::CLOSURE_USE)) {
				if ($effect->getKind() === VariableEffect::BIND) {
					return false;
				}

				$bound = true;
			}
		}

		$writes = 0;
		$plain = true;
		self::callableCompositionWrites($effects, $name, $writes, $plain);

		return $plain && $writes === ($bound ? 0 : 1);
	}

	private static function callableCompositionWrites(
		VariableEffects $effects,
		string $name,
		int &$writes,
		bool &$plain
	): void
	{
		foreach ($effects->effects() as $effect) {
			if ($effect->getPoint()->isEntry()) {
				continue;
			}

			$reason = $effect->getReason();
			$kind = $effect->getKind();
			$value = $effect->getValue();
			if (
				$kind === VariableEffect::WRITE
				&& $reason->is(Reason::ASSIGN)
				&& $effect->getName() === $name
				&& $value !== null
			) {
				$writes++;
				$plain = $plain && CallableCreation::creates($value);

				continue;
			}

			if (
				$effect->isVariableVariable()
				|| $reason->is(Reason::INCLUDE)
				|| $reason->is(Reason::EVAL)
				|| ($reason->is(Reason::SCOPE_BY_NAME) && in_array($reason->getDetail(), self::SCOPE_FUNCTIONS, true))
				|| ($effect->getName() === $name && self::callableCompositionWritesOtherwise($effect))
			) {
				$plain = false;
			}
		}

		foreach ($effects->closures() as $closure) {
			self::callableCompositionWrites($closure, $name, $writes, $plain);
		}
	}

	private static function callableCompositionWritesOtherwise(VariableEffect $effect): bool
	{
		$reason = $effect->getReason();
		$kind = $effect->getKind();
		if ($kind === VariableEffect::WRITE_THROUGH) {
			return false;
		}

		return ($kind === VariableEffect::BIND && ($reason->is(Reason::REFERENCE) || $reason->is(Reason::REFERENCED)))
			|| $reason->is(Reason::ASSIGN_OPERATOR)
			|| $reason->is(Reason::INCREMENT, '++')
			|| ($kind === VariableEffect::MAY_WRITE && $reason->is(Reason::BY_REFERENCE))
			|| $reason->is(Reason::LIST)
			|| $reason->is(Reason::FOREACH)
			|| $reason->is(Reason::CATCH)
			|| $reason->is(Reason::GLOBAL)
			|| ($kind === VariableEffect::UNSET && $reason->is(Reason::UNSET))
			|| $reason->is(Reason::STATIC)
			|| $reason->is(Reason::CLOSURE_USE, 'byReference');
	}

	/**
	 * @param (callable(CallLike, int): bool)|null $byReference whether the call may take its argument at the position by
	 *     reference; null: every call may
	 * @return Expr|false|null
	 */
	public static function assignedOnceAsDeclaredClasses(
		VariableEffects $effects,
		string $name,
		?callable $byReference = null
	)
	{
		$assignments = [];
		$other = false;
		$parameter = false;
		$arguments = $effects->argumentEffects();
		foreach ($effects->effects() as $index => $effect) {
			$reason = $effect->getReason();
			if ($effect->getPoint()->isEntry()) {
				if ($effect->getName() === $name && $reason->is(Reason::CLOSURE_USE)) {
					return false;
				}

				$parameter = $parameter || ($effect->getName() === $name && $reason->is(Reason::PARAMETER));

				continue;
			}

			$value = $effect->getValue();
			$argument = $arguments[$index] ?? null;
			if (
				$effect->getKind() === VariableEffect::WRITE
				&& $reason->is(Reason::ASSIGN)
				&& $effect->getName() === $name
				&& $value !== null
			) {
				$assignments[] = $value;
			} elseif (
				$effect->getKind() === VariableEffect::MAY_WRITE
				&& $reason->is(Reason::BY_REFERENCE)
				&& $byReference !== null
				&& $argument !== null
				&& !$byReference($argument[0], $argument[1])
			) {
				continue;
			} elseif (self::declaredClassesWrites($effect, $name)) {
				$other = true;
			}
		}

		if (
			($parameter && $assignments !== [])
			|| $other
			|| isset($assignments[1])
			|| self::capturedByReference($effects, $name)
		) {
			return false;
		}

		return $assignments[0] ?? null;
	}

	private static function declaredClassesWrites(VariableEffect $effect, string $name): bool
	{
		$reason = $effect->getReason();
		$kind = $effect->getKind();
		if (
			$effect->isVariableVariable()
			|| $reason->is(Reason::GLOBAL)
			|| $reason->is(Reason::STATIC)
			|| self::writesEveryVariable($effect)
		) {
			return true;
		}

		if ($effect->getName() !== $name || $kind === VariableEffect::WRITE_THROUGH) {
			return false;
		}

		return $kind === VariableEffect::BIND
			|| $reason->is(Reason::ASSIGN_OPERATOR)
			|| $reason->is(Reason::LIST)
			|| $reason->is(Reason::FOREACH)
			|| $reason->is(Reason::CATCH)
			|| ($kind === VariableEffect::MAY_WRITE && $reason->is(Reason::BY_REFERENCE))
			|| ($kind === VariableEffect::UNSET && $reason->is(Reason::UNSET));
	}

	/** An include, `eval()` or a scope function that may write any local. */
	private static function writesEveryVariable(VariableEffect $effect): bool
	{
		return $effect->getName() === null
			&& $effect->getVariable() === null
			&& $effect->getKind() === VariableEffect::MAY_WRITE
			&& $effect->getTier() !== Tier::NEVER;
	}

	private static function capturedByReference(VariableEffects $effects, string $name): bool
	{
		foreach ($effects->effects() as $effect) {
			if (
				$effect->getKind() === VariableEffect::EXPOSED
				&& $effect->getName() === $name
				&& $effect->getReason()->is(Reason::CLOSURE_USE, 'byReference')
			) {
				return true;
			}
		}

		foreach ($effects->closures() as $closure) {
			if (self::capturedByReference($closure, $name)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param array<Stmt> $stmts
	 * @param list<string> $names
	 * @param (callable(CallLike, int): bool)|null $byReference whether the call may take its argument at the position by
	 *     reference; null: every call may
	 */
	public static function writesAnyAsForeachUnrolling(
		VariableEffects $effects,
		array $stmts,
		array $names,
		?callable $byReference = null
	): bool
	{
		if (self::boundByReference($effects, $names)) {
			return true;
		}

		$all = $effects->effects();
		$arguments = [];
		foreach ($effects->argumentEffects() as $index => $argument) {
			$arguments[] = [$all[$index], $argument[0], $argument[1]];
		}

		foreach ($effects->effectsIn($stmts) as $effect) {
			$reason = $effect->getReason();
			if (
				self::writesEveryVariable($effect)
				|| $reason->is(Reason::UNSET)
				|| $reason->is(Reason::GLOBAL)
				|| $reason->is(Reason::STATIC)
				|| ($reason->is(Reason::BY_REFERENCE) && substr($reason->getDetail(), -1) === '&')
			) {
				return true;
			}

			$name = $effect->getName();
			if ($effect->getVariable() === null || ($name !== null && !in_array($name, $names, true))) {
				continue;
			}

			$argument = null;
			foreach ($arguments as [$argued, $call, $position]) {
				$argument = $argued === $effect ? [$call, $position] : $argument;
			}

			if (
				$effect->isInWrittenPlace()
				|| (
					($effect->getKind() === VariableEffect::MAY_WRITE || $effect->getKind() === VariableEffect::WRITE_THROUGH)
					&& $reason->is(Reason::BY_REFERENCE)
					&& ($byReference === null || $argument === null || $byReference($argument[0], $argument[1]))
				)
				|| (
					$effect->getKind() !== VariableEffect::READ
					&& $effect->getKind() !== VariableEffect::EXPOSED
					&& in_array($reason->getKind(), self::WRITTEN, true)
				)
			) {
				return true;
			}
		}

		foreach ($effects->closuresInWrittenPlaces($stmts) as $closure) {
			if (self::namesAnyAsForeachUnrolling($closure, $names)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a local of the names is a reference anywhere in the body, so a write of another name or a call may write it.
	 *
	 * @param list<string> $names
	 */
	private static function boundByReference(VariableEffects $effects, array $names): bool
	{
		foreach ($effects->effects() as $effect) {
			$name = $effect->getName();
			if ($name === null || !in_array($name, $names, true)) {
				continue;
			}

			$reason = $effect->getReason();
			if (
				$effect->getKind() === VariableEffect::BIND
				|| (
					$effect->getKind() === VariableEffect::EXPOSED
					&& (
						$reason->is(Reason::GLOBAL)
						|| $reason->is(Reason::STATIC)
						|| $reason->is(Reason::CLOSURE_USE, 'byReference')
					)
				)
			) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param list<string> $names
	 */
	private static function namesAnyAsForeachUnrolling(VariableEffects $effects, array $names): bool
	{
		foreach ($effects->effects() as $effect) {
			$name = $effect->getName();
			if ($effect->getVariable() !== null && ($name === null || in_array($name, $names, true))) {
				return true;
			}
		}

		foreach ($effects->closures() as $closure) {
			if (self::namesAnyAsForeachUnrolling($closure, $names)) {
				return true;
			}
		}

		return false;
	}

}
