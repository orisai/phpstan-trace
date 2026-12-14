<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

/**
 * What the scope tier knows of one argument of a call: whether the callee reads it (a by-value parameter reads, a
 * by-reference one that creates the variable does not) and writes it (a by-reference parameter: CERTAIN where the callee
 * promises an out type, through `@param-out`, a parameter-out extension or PHPStan's own model, POSSIBLE otherwise;
 * a by-value parameter: NEVER), and the facts these tiers come from, each on its own: how the parameter is passed, where
 * its out type comes from, and whether PHPStan's walk wrote the argument back.
 */
final class ArgumentScope
{

	public const BY_VALUE = 'byValue';

	/** Passed by reference, the callee may create the variable (PHPStan's `createsNewVariable()`). */
	public const CREATES_VARIABLE = 'createsVariable';

	/** Passed by reference, the callee reads the variable it is given (PHPStan's `readsArgument`: `sort()`, `end()`). */
	public const READS_ARGUMENT = 'readsArgument';

	/** A parameter-out extension of the call's kind claims the parameter. */
	public const OUT_EXTENSION = 'extension';

	/** The callee's `@param-out` (its own PHPDoc or a stub's) of a function or method that is not built in. */
	public const OUT_PARAM_OUT = 'paramOut';

	/** The out type of a built-in function or method: PHPStan's signature map or a stub. */
	public const OUT_BUILTIN = 'builtin';

	private int $read;

	private int $write;

	private bool $outType;

	private ?string $passing;

	private ?string $outTypeSource;

	private bool $writtenBack;

	public function __construct(
		int $read,
		int $write,
		bool $outType,
		?string $passing = null,
		?string $outTypeSource = null,
		bool $writtenBack = false
	)
	{
		$this->read = $read;
		$this->write = $write;
		$this->outType = $outType;
		$this->passing = $passing ?? ($write === Tier::NEVER
			? self::BY_VALUE
			: ($read === Tier::NEVER ? self::CREATES_VARIABLE : self::READS_ARGUMENT));
		$this->outTypeSource = $outTypeSource;
		$this->writtenBack = $writtenBack;
	}

	public function getRead(): int
	{
		return $this->read;
	}

	public function getWrite(): int
	{
		return $this->write;
	}

	/** Whether the write's type is promised (an out type or an extension's), not only the parameter's declared type. */
	public function hasOutType(): bool
	{
		return $this->outType;
	}

	/** How the parameter is passed (BY_VALUE, CREATES_VARIABLE, READS_ARGUMENT); null when the feeds disagreed. */
	public function getPassing(): ?string
	{
		return $this->passing;
	}

	public function isByReference(): bool
	{
		return $this->passing === self::CREATES_VARIABLE || $this->passing === self::READS_ARGUMENT;
	}

	/**
	 * Where the out type comes from (OUT_EXTENSION, OUT_PARAM_OUT, OUT_BUILTIN); null without one or when the feeds
	 * disagreed.
	 */
	public function getOutTypeSource(): ?string
	{
		return $this->outTypeSource;
	}

	/**
	 * Whether a PHPStan walk fed wrote the argument back into its variable (a virtual assignment after the call: every
	 * parameter that creates the variable, and the built-in functions PHPStan models, `sort()`, `array_push()`,
	 * `shuffle()`; not `end()`). False until one was fed, so complete once the walk of the body was (ScopeFacts::isComplete()).
	 */
	public function isWrittenBack(): bool
	{
		return $this->writtenBack;
	}

	/**
	 * @internal
	 */
	public function withWrittenBack(): self
	{
		if ($this->writtenBack) {
			return $this;
		}

		$copy = clone $this;
		$copy->writtenBack = true;

		return $copy;
	}

	public function join(self $other): self
	{
		$joined = new self(
			Tier::join($this->read, $other->read),
			Tier::join($this->write, $other->write),
			$this->outType && $other->outType,
			$this->passing,
			$this->outTypeSource === $other->outTypeSource ? $this->outTypeSource : null,
			$this->writtenBack || $other->writtenBack,
		);
		if ($this->passing !== $other->passing) {
			$joined->passing = null;
		}

		return $joined;
	}

	public function key(): string
	{
		return $this->read . $this->write . ($this->outType ? 'o' : '-') . ($this->passing ?? '')
			. ':' . ($this->outTypeSource ?? '') . ($this->writtenBack ? 'w' : '');
	}

}
