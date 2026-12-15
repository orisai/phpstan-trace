<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Includes;

use OriPhpstan\Trace\Compose\Frame;
use OriPhpstan\Trace\Facts\PlaceStep;
use OriPhpstan\Trace\Facts\Reason;
use OriPhpstan\Trace\Facts\Tier;
use OriPhpstan\Trace\Facts\VariableEffect;
use OriPhpstan\Trace\Facts\VariableEffects;
use OriPhpstan\Trace\Summary\MethodSummaries;
use OriPhpstan\Trace\Summary\ScopeAccess;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Function_;
use function array_keys;
use function in_array;

/**
 * What the includes of one statement reach of the scope of the body it runs in: the union of their answers' variables
 * (null: every local and `$this`), those of them the included files may write and the files the answers depend on.
 */
final class IncludeReach
{

	/** @var array<string, true>|null */
	private ?array $variables;

	/** @var array<string, true>|null */
	private ?array $written;

	/** @var list<string> */
	private array $dependencies;

	/**
	 * @param array<string, true>|null $variables
	 * @param array<string, true>|null $written
	 * @param list<string> $dependencies
	 */
	private function __construct(?array $variables, ?array $written, array $dependencies)
	{
		$this->variables = $variables;
		$this->written = $written;
		$this->dependencies = $dependencies;
	}

	/**
	 * @param (callable(CallLike, int, VariableEffects): bool)|null $byReference whether a call of an included file may
	 *     take its argument at the position by reference; null: every call may
	 */
	public static function of(
		Stmt $stmt,
		Frame $frame,
		MethodSummaries $summaries,
		?callable $byReference = null
	): self
	{
		$node = $frame->getNode();
		$topLevel = $node instanceof Function_ && $node->name->toString() === MethodSummaries::SCRIPT_NAME;
		$variables = [];
		$written = [];
		$dependencies = [];
		foreach (ScopeAccess::includes($stmt) as $include) {
			$answer = $summaries->includeAnswer(new IncludeSite(
				$frame->getFile(),
				$include->getStartLine(),
				$include->getStartFilePos(),
				$include->type,
				$topLevel,
			));
			foreach ($answer->getDependencies() as $file) {
				$dependencies[] = $file;
			}

			$names = $answer->getVariables();
			if ($names === null) {
				$variables = null;
			} elseif ($variables !== null) {
				foreach ($names as $name) {
					$variables[$name] = true;
				}
			}

			$writes = self::writtenBy($answer, $summaries, $byReference);
			if ($writes === null && $names === null) {
				$written = null;
			} elseif ($written !== null) {
				foreach ($writes ?? $names as $name) {
					if ($names === null || in_array($name, $names, true)) {
						$written[$name] = true;
					}
				}
			}
		}

		return new self($variables, $written, $dependencies);
	}

	/**
	 * The locals the files an answer names may write; null: any it reaches, as for an answer naming no files.
	 *
	 * @param (callable(CallLike, int, VariableEffects): bool)|null $byReference
	 * @return list<string>|null
	 */
	private static function writtenBy(IncludeAnswer $answer, MethodSummaries $summaries, ?callable $byReference): ?array
	{
		$targets = $answer->getTargets();
		if ($targets === null) {
			return null;
		}

		$written = [];
		foreach ($targets as $target) {
			$script = $summaries->scriptNode($target);
			if ($script === null) {
				continue;
			}

			$effects = VariableEffects::of($script);
			$arguments = $effects->argumentEffects();
			foreach ($effects->effects() as $index => $effect) {
				if ($effect->getTier() === Tier::NEVER || !self::rebinds($effect)) {
					continue;
				}

				$argument = $arguments[$index] ?? null;
				if (
					$byReference !== null
					&& $argument !== null
					&& $effect->getKind() === VariableEffect::MAY_WRITE
					&& $effect->getReason()->is(Reason::BY_REFERENCE)
					&& !$byReference($argument[0], $argument[1], $effects)
				) {
					continue;
				}

				$name = $effect->isGlobal() ? null : $effect->getName();
				if ($name === null) {
					return null;
				}

				$written[$name] = true;
			}
		}

		return array_keys($written);
	}

	/**
	 * Whether the effect may leave its variable holding another value: a write, a reference made, or a write through
	 * an offset of an array; a write through a property keeps the object.
	 */
	private static function rebinds(VariableEffect $effect): bool
	{
		$kind = $effect->getKind();
		if ($kind === VariableEffect::WRITE_THROUGH) {
			$first = $effect->getPlace() === null ? null : ($effect->getPlace()->getSteps()[0] ?? null);

			return $first === null
				|| ($first->getKind() !== PlaceStep::PROPERTY && $first->getKind() !== PlaceStep::NULLSAFE_PROPERTY);
		}

		if ($kind === VariableEffect::EXPOSED) {
			$reason = $effect->getReason();

			return $reason->is(Reason::GLOBAL)
				|| $reason->is(Reason::STATIC)
				|| $reason->getDetail() === 'byReference';
		}

		return in_array(
			$kind,
			[
				VariableEffect::WRITE,
				VariableEffect::UPDATE,
				VariableEffect::UNSET,
				VariableEffect::BIND,
				VariableEffect::MAY_WRITE,
			],
			true,
		);
	}

	/** Whether the statement may read or write the local, `this` naming `$this`. */
	public function reaches(string $variable): bool
	{
		return $this->variables === null || isset($this->variables[$variable]);
	}

	/** Whether the statement may leave the local holding another value. */
	public function writes(string $variable): bool
	{
		return $this->written === null || isset($this->written[$variable]);
	}

	public function reachesEverything(): bool
	{
		return $this->variables === null;
	}

	/**
	 * @return list<string>
	 */
	public function getVariables(): array
	{
		return $this->variables === null ? [] : array_keys($this->variables);
	}

	/**
	 * @return list<string>
	 */
	public function getDependencies(): array
	{
		return $this->dependencies;
	}

}
