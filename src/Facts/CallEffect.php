<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

use LogicException;
use function array_values;
use function count;
use function implode;
use function ksort;
use function sprintf;
use function strtolower;

/**
 * What a call (or a clone) does to the objects it is handed and what it returns, for the identity facts: how surely it
 * modifies its receiver and each argument, what its result is, what it does with the callables it is handed, whether it
 * may run code the body cannot see (an escaped object may be modified, a variable bound outside rebound), whether it
 * ends the path. Immutable; unknown() is the core's default for a call nothing is known of.
 */
final class CallEffect
{

	/** The result. */
	public const RETURNS_UNKNOWN = 'unknown';

	public const RETURNS_RECEIVER = 'receiver';

	public const RETURNS_ARGUMENT = 'argument';

	public const RETURNS_FRESH = 'fresh';

	public const RETURNS_COPY = 'copy';

	public const RETURNS_COPY_OR_RECEIVER = 'copyOrReceiver';

	public const RETURNS_CHILD = 'child';

	public const RETURNS_NO_OBJECT = 'none';

	/** A callable argument. */
	public const RUNS_NOW = 'now';

	public const RUNS_LATER = 'later';

	public const RUNS_NEVER = 'never';

	private int $receiver = Tier::POSSIBLE;

	/** @var array<int, int> */
	private array $arguments = [];

	private int $otherArguments = Tier::POSSIBLE;

	private string $returns = self::RETURNS_UNKNOWN;

	private ?int $returnedArgument = null;

	private ?CallPayload $child = null;

	/** @var array<int, string> */
	private array $callables = [];

	private string $otherCallables = self::RUNS_NOW;

	private bool $runsUnknownCode = true;

	private bool $terminates = false;

	private bool $mayExit = false;

	private bool $mayThrow = false;

	/** @var list<ThrownClass>|null null: any class */
	private ?array $thrown = null;

	private bool $decidesCatches = false;

	/** @var list<string>|null */
	private ?array $deepClonedFields = null;

	private string $reason = 'unknown';

	private function __construct()
	{
	}

	/**
	 * Nothing known: may modify the receiver and every argument, keep and run the callables, run any code; the result is
	 * an object of unknown identity.
	 */
	public static function unknown(): self
	{
		return new self();
	}

	/** Modifies nothing, keeps nothing, runs nothing the body cannot see (PHPStan's pure functions and methods). */
	public static function pure(): self
	{
		$effect = new self();
		$effect->receiver = Tier::NEVER;
		$effect->otherArguments = Tier::NEVER;
		$effect->otherCallables = self::RUNS_NEVER;
		$effect->runsUnknownCode = false;
		$effect->reason = 'pure';

		return $effect;
	}

	/**
	 * A clone whose `__clone()` replaces the listed fields of the copy by new objects (an empty list: a shallow copy,
	 * no `__clone()` or one leaving the fields; null: not known, every copied field may be replaced).
	 *
	 * @param list<string>|null $deepClonedFields
	 */
	public static function cloned(?array $deepClonedFields): self
	{
		$effect = self::pure();
		$effect->returns = self::RETURNS_COPY;
		$effect->deepClonedFields = $deepClonedFields;
		$effect->runsUnknownCode = $deepClonedFields === null;
		$effect->reason = 'clone';

		return $effect;
	}

	public function withReceiver(int $tier): self
	{
		$copy = clone $this;
		$copy->receiver = self::tier($tier);

		return $copy;
	}

	public function withArgument(int $position, int $tier): self
	{
		$copy = clone $this;
		$copy->arguments[$position] = self::tier($tier);
		ksort($copy->arguments);

		return $copy;
	}

	public function withOtherArguments(int $tier): self
	{
		$copy = clone $this;
		$copy->otherArguments = self::tier($tier);

		return $copy;
	}

	public function returning(string $returns, ?int $argument = null): self
	{
		if (($returns === self::RETURNS_ARGUMENT) !== ($argument !== null) || $returns === self::RETURNS_CHILD) {
			throw new LogicException(
				sprintf('Returning %s needs %s.', $returns, $argument !== null ? 'no argument' : 'one'),
			);
		}

		$copy = clone $this;
		$copy->returns = $returns;
		$copy->returnedArgument = $argument;

		return $copy;
	}

	/** Creates a child its receiver holds and returns it (the receiver is modified). */
	public function creatingChild(CallPayload $child): self
	{
		$copy = clone $this;
		$copy->returns = self::RETURNS_CHILD;
		$copy->returnedArgument = null;
		$copy->child = $child;
		$copy->receiver = Tier::CERTAIN;

		return $copy;
	}

	public function withCallable(int $position, string $runs): self
	{
		$copy = clone $this;
		$copy->callables[$position] = self::runs($runs);
		ksort($copy->callables);

		return $copy;
	}

	public function withOtherCallables(string $runs): self
	{
		$copy = clone $this;
		$copy->otherCallables = self::runs($runs);

		return $copy;
	}

	public function withUnknownCode(bool $runs): self
	{
		$copy = clone $this;
		$copy->runsUnknownCode = $runs;

		return $copy;
	}

	/**
	 * The operation never completes: with a class, it always throws an exception of exactly that class, which a catch
	 * of the body may take; without one, it never returns: it exits or throws an exception of any class, which a catch of the
	 * body, even of Throwable, may take or not. Either way the exception may reach every catch around it, whatever its
	 * class (the precise statements: throwing(), exiting()).
	 */
	public function terminating(?string $throws = null): self
	{
		$copy = clone $this;
		$copy->terminates = true;
		$copy->mayExit = $throws === null;
		$copy->mayThrow = true;
		$copy->thrown = $throws !== null ? [ThrownClass::exactly($throws)] : null;
		$copy->decidesCatches = false;

		return $copy;
	}

	/**
	 * The operation always throws an exception of one of the classes (null: of any class), or, with $orExit, ends the
	 * script instead. A class given by its name is the exception's class exactly (the code throws `new X`); one it may
	 * be a subclass of is given as ThrownClass::orSubclass(). The catches around it are reached as the classes decide
	 * (Assumptions::withCatches(), at the scope tier by PHPStan's classes): a catch none of them may be of is not
	 * reached, nothing after a catch every class surely is of; a finally block on the way runs, and the path goes on
	 * from its end. An exit reaches no catch and runs no finally block.
	 *
	 * @param list<string|ThrownClass>|null $classes
	 */
	public function throwing(?array $classes = null, bool $orExit = false): self
	{
		if ($classes === []) {
			throw new LogicException('An operation throwing needs a class, or null for any.');
		}

		$copy = clone $this;
		$copy->terminates = true;
		$copy->mayExit = $orExit;
		$copy->mayThrow = true;
		$copy->thrown = $classes !== null ? self::classes($classes) : null;
		$copy->decidesCatches = true;

		return $copy;
	}

	/**
	 * The operation always ends the script (an exit, a call that always exits): no catch of the body is reached from
	 * it and no finally block runs.
	 */
	public function exiting(): self
	{
		$copy = clone $this;
		$copy->terminates = true;
		$copy->mayExit = true;
		$copy->mayThrow = false;
		$copy->thrown = [];
		$copy->decidesCatches = true;

		return $copy;
	}

	/** Why the effect is what it is, for the events' reasons (`pure`, `immutable`, `domain:<…>`). */
	public function because(string $reason): self
	{
		$copy = clone $this;
		$copy->reason = $reason;

		return $copy;
	}

	public function getReceiver(): int
	{
		return $this->receiver;
	}

	public function getArgument(int $position): int
	{
		return $this->arguments[$position] ?? $this->otherArguments;
	}

	public function getReturns(): string
	{
		return $this->returns;
	}

	public function getReturnedArgument(): ?int
	{
		return $this->returnedArgument;
	}

	public function getChild(): ?CallPayload
	{
		return $this->child;
	}

	public function getCallable(int $position): string
	{
		return $this->callables[$position] ?? $this->otherCallables;
	}

	public function runsUnknownCode(): bool
	{
		return $this->runsUnknownCode;
	}

	public function terminates(): bool
	{
		return $this->terminates;
	}

	/** The one class the operation always throws, null when it may throw another or end the script. */
	public function getThrows(): ?string
	{
		return $this->mayThrow && !$this->mayExit && $this->thrown !== null && count($this->thrown) === 1
			? $this->thrown[0]->getName()
			: null;
	}

	/**
	 * @return list<ThrownClass>|null the classes the operation may throw (an empty list: it throws nothing), null when
	 *     any
	 */
	public function getThrownClasses(): ?array
	{
		return $this->mayThrow ? $this->thrown : [];
	}

	/** Whether the operation may end the script instead of throwing. */
	public function mayExit(): bool
	{
		return $this->terminates && $this->mayExit;
	}

	/** Whether the operation always ends the script (exiting()). */
	public function exits(): bool
	{
		return $this->terminates && $this->mayExit && !$this->mayThrow;
	}

	/**
	 * Whether the catches the operation reaches are decided by the classes it throws (throwing(), exiting()); false
	 * for terminating(), whose exception may reach every catch around it.
	 */
	public function decidesCatches(): bool
	{
		return $this->terminates && $this->decidesCatches;
	}

	/**
	 * @return list<string>|null
	 */
	public function getDeepClonedFields(): ?array
	{
		return $this->deepClonedFields;
	}

	public function getReason(): string
	{
		return $this->reason;
	}

	/** Two answers for one call (two feeds, two contexts): what both say, POSSIBLE where they disagree. */
	public function join(self $other): self
	{
		if ($this->key() === $other->key()) {
			return $this;
		}

		$joined = new self();
		$joined->receiver = Tier::join($this->receiver, $other->receiver);
		foreach ($this->arguments + $other->arguments as $position => $_) {
			$joined->arguments[$position] = Tier::join($this->getArgument($position), $other->getArgument($position));
		}

		ksort($joined->arguments);
		$joined->otherArguments = Tier::join($this->otherArguments, $other->otherArguments);
		if ($this->returns === $other->returns && $this->returnedArgument === $other->returnedArgument) {
			$joined->returns = $this->returns;
			$joined->returnedArgument = $this->returnedArgument;
			$joined->child = $this->child;
		} elseif (
			[$this->returns, $other->returns] === [self::RETURNS_COPY, self::RETURNS_RECEIVER]
			|| [$this->returns, $other->returns] === [self::RETURNS_RECEIVER, self::RETURNS_COPY]
		) {
			$joined->returns = self::RETURNS_COPY_OR_RECEIVER;
		}

		foreach ($this->callables + $other->callables as $position => $_) {
			$mine = $this->getCallable($position);
			$joined->callables[$position] = $mine === $other->getCallable($position) ? $mine : self::RUNS_NOW;
		}

		ksort($joined->callables);
		$joined->otherCallables = $this->otherCallables === $other->otherCallables
			? $this->otherCallables
			: self::RUNS_NOW;
		$joined->runsUnknownCode = $this->runsUnknownCode || $other->runsUnknownCode;
		$joined->terminates = $this->terminates && $other->terminates;
		if ($joined->terminates && $this->decidesCatches && $other->decidesCatches) {
			$joined->decidesCatches = true;
			$joined->mayExit = $this->mayExit || $other->mayExit;
			$joined->mayThrow = $this->mayThrow || $other->mayThrow;
			$joined->thrown = $this->getThrownClasses() !== null && $other->getThrownClasses() !== null
				? self::classes([...$this->getThrownClasses(), ...$other->getThrownClasses()])
				: null;
		} elseif ($joined->terminates) {
			$throws = $this->getThrows() === $other->getThrows() ? $this->getThrows() : null;
			$joined->mayExit = $throws === null;
			$joined->mayThrow = true;
			$joined->thrown = $throws !== null ? [ThrownClass::exactly($throws)] : null;
		}

		$joined->deepClonedFields = $this->deepClonedFields === $other->deepClonedFields
			? $this->deepClonedFields
			: null;
		$joined->reason = CallScope::DISAGREEMENT;

		return $joined;
	}

	public function key(): string
	{
		$arguments = [];
		foreach ($this->arguments as $position => $tier) {
			$arguments[] = $position . '=' . $tier;
		}

		$callables = [];
		foreach ($this->callables as $position => $runs) {
			$callables[] = $position . '=' . $runs;
		}

		return sprintf(
			'r%d a(%s)%d %s%s%s c(%s)%s %s%s%s %s',
			$this->receiver,
			implode(',', $arguments),
			$this->otherArguments,
			$this->returns,
			$this->returnedArgument !== null ? ':' . $this->returnedArgument : '',
			$this->child !== null ? '[' . $this->child->key() . ']' : '',
			implode(',', $callables),
			$this->otherCallables,
			$this->runsUnknownCode ? 'u' : '-',
			$this->terminationKey(),
			$this->deepClonedFields === null ? '?' : '(' . implode(',', $this->deepClonedFields) . ')',
			$this->reason,
		);
	}

	private function terminationKey(): string
	{
		if (!$this->terminates) {
			return '-';
		}

		if (!$this->decidesCatches) {
			return 't' . ($this->getThrows() !== null ? '(' . $this->getThrows() . ')' : '');
		}

		$thrown = $this->getThrownClasses();

		$keys = [];
		foreach ($thrown ?? [] as $class) {
			$keys[] = $class->key();
		}

		return 't' . ($this->mayExit ? 'x' : '')
			. ($this->mayThrow ? '[' . ($thrown !== null ? implode('|', $keys) : '*') . ']' : '');
	}

	/**
	 * @param list<string|ThrownClass> $classes
	 * @return list<ThrownClass> once each (case-insensitively; with its subclasses when either is), sorted
	 */
	private static function classes(array $classes): array
	{
		$unique = [];
		foreach ($classes as $class) {
			$class = ThrownClass::of($class);
			$key = strtolower($class->getName());
			$known = $unique[$key] ?? null;
			if ($known === null) {
				$unique[$key] = $class;
			} elseif (!$class->isExact()) {
				$unique[$key] = $known->withoutExactness();
			}
		}

		ksort($unique);

		return array_values($unique);
	}

	private static function tier(int $tier): int
	{
		if ($tier !== Tier::CERTAIN && $tier !== Tier::POSSIBLE && $tier !== Tier::NEVER) {
			throw new LogicException(sprintf('Unknown tier %d.', $tier));
		}

		return $tier;
	}

	private static function runs(string $runs): string
	{
		if ($runs !== self::RUNS_NOW && $runs !== self::RUNS_LATER && $runs !== self::RUNS_NEVER) {
			throw new LogicException(sprintf('Unknown way to run a callable %s.', $runs));
		}

		return $runs;
	}

}
