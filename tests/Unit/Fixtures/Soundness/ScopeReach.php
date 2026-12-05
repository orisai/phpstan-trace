<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness;

use function compact;
use function extract;
use function func_get_args;

final class ScopeReach
{

	public function included(): void
	{
		$traced = new Traced();
		include __DIR__ . '/included.php';
	}

	public function evaluated(): void
	{
		$traced = new Traced();
		eval('');
	}

	public function extracted(): void
	{
		extract(['traced' => new Traced()]);
	}

	public function compacted(): void
	{
		$traced = new Traced();
		$all = compact('traced');
	}

	public function variableVariable(string $name): void
	{
		$traced = new Traced();
		$$name->value = 1;
	}

	public function clonedHolder(): void
	{
		$holder = new Holder(new Traced());
		$clone = clone $holder;
		mark('cloneHolds', $clone->held);
	}

	public function clonedIsItsOwnObject(): void
	{
		$holder = new Holder(new Traced());
		$clone = clone $holder;
		$clone->held = $this;
		mark('originalHolds', $holder->held);
		mark('cloneHolds', $clone->held);
	}

	public function clonedThrows(): void
	{
		$holder = new Holder(new Traced());
		try {
			$unclonable = $holder;
			$clone = clone $unclonable;
			mark('afterClone', $clone->held);
		} catch (\LogicException $e) {
			mark('caught', $holder->held);
		}
	}

	public function clonedThrowsPastTheCatch(): void
	{
		$holder = new Holder(new Traced());
		try {
			$unclonable = $holder;
			$clone = clone $unclonable;
			mark('afterClone', $clone->held);
		} catch (\RuntimeException $e) {
			mark('caught', $holder->held);
		}

		mark('after', $holder->held);
	}

	public function clonedThrowsEitherClass(): void
	{
		$holder = new Holder(new Traced());
		try {
			$twoWays = $holder;
			$clone = clone $twoWays;
			mark('afterClone', $clone->held);
		} catch (\LogicException $e) {
			mark('caught', $holder->held);
		}
	}

	public function clonedThrowsEitherClassBothCaught(): void
	{
		$holder = new Holder(new Traced());
		try {
			$twoWays = $holder;
			$clone = clone $twoWays;
			mark('afterClone', $clone->held);
		} catch (\RuntimeException $e) {
			mark('caughtRuntime', $holder->held);
		} catch (\LogicException $e) {
			mark('caughtLogic', $holder->held);
		}
	}

	public function clonedThrowsExactlyPastANarrowerCatch(): void
	{
		$holder = new Holder(new Traced());
		try {
			$unclonable = $holder;
			$thrown = new Traced();
			$clone = clone $unclonable;
		} catch (\DomainException $e) {
			mark('caughtDomain', $thrown);
		} catch (\LogicException $e) {
			mark('caughtLogic', $thrown);
		}
	}

	public function clonedThrowsASubclassIntoANarrowerCatch(): void
	{
		$holder = new Holder(new Traced());
		try {
			$logicOrSubclass = $holder;
			$thrown = new Traced();
			$clone = clone $logicOrSubclass;
		} catch (\DomainException $e) {
			mark('caughtDomain', $thrown);
		} catch (\LogicException $e) {
			mark('caughtLogic', $thrown);
		}
	}

	public function destructuredLiteral(): void
	{
		foreach ([[new Traced(), 1]] as [$traced, $other]) {
			mark('destructured', $traced);
		}
	}

	public function extraArgument(): void
	{
		$this->noParameters(new Traced());
	}

	private function noParameters(): void
	{
		$arguments = func_get_args();
	}

}
