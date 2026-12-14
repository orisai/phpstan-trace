<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

use function implode;
use function ksort;

/**
 * What the scope tier knows of a call: whether its callee was resolved, whether it returns (NEVER: it never does, a
 * `never` return type; CERTAIN: it may), and its arguments by position (of `Call::getArguments()`). Two answers for one
 * call that disagree join: a disagreeing tier is POSSIBLE, the callee unresolved, and the reason says so.
 */
final class CallScope
{

	public const DISAGREEMENT = 'scopeDisagreement';

	private bool $resolved;

	private int $returns;

	/** @var array<int, ArgumentScope> */
	private array $arguments;

	private bool $disagreement;

	private ?CallEffect $effect;

	/**
	 * @param array<int, ArgumentScope> $arguments
	 * @param CallEffect|null $effect what PHPStan knows the call does to objects (purity, a fluent or copying result)
	 */
	public function __construct(
		bool $resolved,
		int $returns,
		array $arguments,
		bool $disagreement = false,
		?CallEffect $effect = null
	)
	{
		ksort($arguments);
		$this->effect = $effect;
		$this->resolved = $resolved;
		$this->returns = $returns;
		$this->arguments = $arguments;
		$this->disagreement = $disagreement;
	}

	public function isResolved(): bool
	{
		return $this->resolved;
	}

	public function getReturns(): int
	{
		return $this->returns;
	}

	public function neverReturns(): bool
	{
		return $this->returns === Tier::NEVER;
	}

	/**
	 * @return array<int, ArgumentScope>
	 */
	public function getArguments(): array
	{
		return $this->arguments;
	}

	public function getArgument(int $position): ?ArgumentScope
	{
		return $this->arguments[$position] ?? null;
	}

	/** What the scope tier knows the call does to objects (the identity facts' default for it), null when nothing. */
	public function getEffect(): ?CallEffect
	{
		return $this->effect;
	}

	/**
	 * @internal
	 */
	public function withWrittenBack(int $position): self
	{
		$argument = $this->arguments[$position] ?? null;
		if ($argument === null || $argument->isWrittenBack()) {
			return $this;
		}

		$copy = clone $this;
		$copy->arguments[$position] = $argument->withWrittenBack();

		return $copy;
	}

	/** Why the answer is less than one feed said: two feeds disagreed. */
	public function getReason(): ?Reason
	{
		return $this->disagreement ? new Reason(self::DISAGREEMENT) : null;
	}

	public function join(self $other): self
	{
		if ($this->key() === $other->key()) {
			return $this;
		}

		$arguments = [];
		foreach ($this->arguments + $other->arguments as $position => $_) {
			$mine = $this->arguments[$position] ?? null;
			$theirs = $other->arguments[$position] ?? null;
			if ($mine !== null && $theirs !== null) {
				$arguments[$position] = $mine->join($theirs);
			}
		}

		$effect = null;
		if ($this->effect !== null && $other->effect !== null) {
			$effect = $this->effect->join($other->effect);
		}

		return new self(
			$this->resolved && $other->resolved,
			Tier::join($this->returns, $other->returns),
			$arguments,
			true,
			$effect,
		);
	}

	public function key(): string
	{
		$arguments = [];
		foreach ($this->arguments as $position => $argument) {
			$arguments[] = $position . ':' . $argument->key();
		}

		return ($this->resolved ? 'r' : 'u') . $this->returns . ($this->disagreement ? '!' : '')
			. '(' . implode(',', $arguments) . ')' . ($this->effect !== null ? '{' . $this->effect->key() . '}' : '');
	}

}
