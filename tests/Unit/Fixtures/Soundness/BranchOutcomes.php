<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness;

use LogicException;

final class BranchOutcomes
{

	/** @var array<string, bool> */
	public array $known = [];

	public function thenAndElse(): void
	{
		if (known('a')) {
			throw new LogicException();
		}

		mark('after');
	}

	public function elseifAfterAFalseCondition(): void
	{
		if (known('a')) {
			mark('first');
		} elseif (known('b')) {
			throw new LogicException();
		}
	}

	public function earlyReturnGuard(): void
	{
		if (!known('a')) {
			return;
		}

		if (!known('a')) {
			mark('impossible');
		}

		mark('guarded');
	}

	public function bothOperandsOfATrueConjunction(): void
	{
		if (known('a') && known('b')) {
			throw new LogicException();
		}
	}

	public function eitherOperandOfAFalseConjunction(): void
	{
		if (known('a') && known('b')) {
			return;
		}

		if (known('a')) {
			if (known('b')) {
				mark('impossible');
			}
		}
	}

	public function bothOperandsOfAFalseDisjunction(): void
	{
		if (known('a') || known('b')) {
			return;
		}

		throw new LogicException();
	}

	public function comparedWithABool(): void
	{
		if (known('a') === true) {
			throw new LogicException();
		}

		mark('notExactlyTrue');
	}

	public function ternaryArms(): void
	{
		$value = known('a') ? $this->ifNotA() : null;
	}

	public function rightOperandOfAnd(): void
	{
		known('a') && $this->ifNotA();
	}

	public function rightOperandOfOr(): void
	{
		known('a') || $this->ifA();
	}

	public function rightOperandOfCoalesce(): void
	{
		$value = known('a') ?? $this->plain();
	}

	public function whileLoop(): void
	{
		while (known('a')) {
			if (!known('a')) {
				mark('impossible');
			}

			mark('body');
		}

		if (known('a')) {
			mark('afterLoop');
		}
	}

	public function whileLoopLeftByABreak(): void
	{
		while (known('a')) {
			break;
		}

		if (known('a')) {
			mark('afterBreak');
		}
	}

	public function asserted(): void
	{
		assert(known('a'));
		if (!known('a')) {
			mark('impossible');
		}
	}

	public function matchTrue(): void
	{
		$value = match (true) {
			known('a') => $this->ifNotA(),
			default => null,
		};
	}

	public function sideEffects(): void
	{
		if ($value = known('a')) {
			throw new LogicException();
		}
	}

	public function issetOfTwo(): void
	{
		if (isset($this->known['a'], $this->known['b'])) {
			throw new LogicException();
		}
	}

	public function tooManyAlternatives(): void
	{
		if (known('a') || known('b') || known('c') || known('d') || known('e') || known('f') || known('g') || known('h') || known('i')) {
			throw new LogicException();
		}
	}

	private function ifNotA(): void
	{
		if (!known('a')) {
			mark('impossible');
		}

		mark('ran');
	}

	private function plain(): void
	{
		mark('ran');
	}

	private function ifA(): void
	{
		if (known('a')) {
			mark('impossible');
		}

		mark('ran');
	}

}
