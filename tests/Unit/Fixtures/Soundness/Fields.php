<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness;

use SplObjectStorage;

final class Fields
{

	use FillsValue;

	/** @var mixed */
	public $value;

	/** @var mixed */
	public $other;

	/** @var mixed */
	public $named;

	/** @var mixed */
	private static $shared;

	/** @var list<mixed> */
	public array $list = [];

	public bool $flag = false;

	public function replacedOnOneObject(): void
	{
		$box = new Box(new Traced());
		$box->value = new First(new Traced());
		$box->value = new Second(new Traced());
		mark('value', $box->value);
	}

	public function twoNamesForOneObject(): void
	{
		$a = new Box(new Traced());
		$b = $a;
		$a->value = new First(new Traced());
		$b->value = new Second(new Traced());
		mark('a', $a->value);
	}

	public function mayBeEitherObject(): void
	{
		$a = new Box(new Traced());
		$c = new Box(new Traced());
		$b = $this->flag ? $a : $c;
		$a->value = new First(new Traced());
		$b->value = new Second(new Traced());
		mark('a', $a->value);
	}

	public function aLoopCreatesManyObjects(): void
	{
		$keep = null;
		foreach ($this->list as $_) {
			$o = new Box(new Traced());
			if ($keep === null) {
				$keep = $o;
				$o->value = new First(new Traced());
			} else {
				$o->value = new Second(new Traced());
			}
		}

		mark('kept', $keep->value);
	}

	public function aLoopWritesEachObject(): void
	{
		$a = new Box(new Traced());
		$b = new Box(new Traced());
		$a->value = new First(new Traced());
		$b->value = new First(new Traced());
		foreach ([$a, $b] as $o) {
			$o->value = new Second(new Traced());
		}

		mark('a', $a->value);
		mark('b', $b->value);
	}

	public function writtenByAnUnreadCallee(): void
	{
		$box = new Box(new Traced());
		$box->value = new First(new Traced());
		$storage = new SplObjectStorage();
		$storage->attach($box);
		mark('value', $box->value);
		$box->value = new Second(new Traced());
		mark('later', $box->value);
	}

	public function thisWrittenByAnUnreadMethod(): void
	{
		$this->value = new First(new Traced());
		$this->unreadable();
		$this->value = new Second(new Traced());
		mark('value', $this->value);
	}

	public function readBeforeAnyWrite(): void
	{
		mark('value', $this->value);
	}

	public function aFieldTheDomainNames(): void
	{
		$this->named = new First(new Traced());
		mark('named', $this->named);
	}

	public function storedIntoAFieldTheDomainNames(): void
	{
		$box = new Box(new Traced());
		$this->named = $box;
		$box->value = new First(new Traced());
		$box->value = new Second(new Traced());
		mark('value', $box->value);
	}

	public function thisReplaced(): void
	{
		$this->value = new First(new Traced());
		$this->value = new Second(new Traced());
		mark('value', $this->value);
	}

	public function writtenInOneMethodReadInAnother(): void
	{
		$this->init();
		$this->render();
	}

	public function render(): void
	{
		mark('rendered', $this->value);
	}

	public function writtenByATraitMethod(): void
	{
		$this->value = new First(new Traced());
		$this->fill();
		mark('value', $this->value);
	}

	public function writtenByAClosureThatRuns(): void
	{
		$write = function (): void {
			$this->value = new Second(new Traced());
		};
		$this->value = new First(new Traced());
		$write();
		mark('value', $this->value);
	}

	public function writtenByAClosureThatMayRun(): void
	{
		$this->value = new First(new Traced());
		\array_map(function ($item): void {
			$this->value = new Second(new Traced());
		}, $this->list);
		mark('value', $this->value);
	}

	public function aCloneIsAnotherObject(): void
	{
		$box = new Box(new Traced());
		$box->value = new First(new Traced());
		$copy = clone $box;
		$copy->value = new Second(new Traced());
		mark('original', $box->value);
		mark('copy', $copy->value);
	}

	public function aMagicSetter(): void
	{
		$box = new MagicBox(new Traced());
		$box->value = new First(new Traced());
		$box->value = new Second(new Traced());
		mark('value', $box->value);
	}

	public function unsetKeepsWhatItHeld(): void
	{
		$box = new Box(new Traced());
		$box->value = new First(new Traced());
		unset($box->value);
		mark('value', $box->value);
	}

	public function aReferenceToTheProperty(): void
	{
		$box = new Box(new Traced());
		$box->value = new First(new Traced());
		$reference = &$box->value;
		$box->value = new Second(new Traced());
		mark('value', $box->value);
	}

	public function aStaticProperty(): void
	{
		self::$shared = new First(new Traced());
		self::$shared = new Second(new Traced());
		mark('shared', self::$shared);
	}

	public function aCertainReference(): void
	{
		$b = null;
		$a = &$b;
		$b = new First(new Traced());
		$b = new Second(new Traced());
		mark('a', $a);
	}

	public function aPossibleReference(): void
	{
		$a = new First(new Traced());
		$b = null;
		if ($this->flag) {
			$a = &$b;
		}

		$b = new Second(new Traced());
		mark('a', $a);
	}

	public function aReferenceInALoop(): void
	{
		$a = new First(new Traced());
		$b = null;
		foreach ($this->list as $_) {
			$b = new Second(new Traced());
			$a = &$b;
		}

		$b = new Second(new Traced());
		mark('a', $a);
	}

	public function storedWhereTheTraceKeepsNothing(): void
	{
		$box = new Box(new Traced());
		self::$shared = $box;
		$box->value = new First(new Traced());
		$box->value = new Second(new Traced());
		mark('value', $box->value);
	}

	public function writtenOnOneBranch(): void
	{
		$this->value = new First(new Traced());
		if ($this->flag) {
			$this->value = new Second(new Traced());
		}

		mark('value', $this->value);
	}

	public function anotherNameForThis(): void
	{
		$self = $this;
		$this->value = new First(new Traced());
		$self->value = new Second(new Traced());
		mark('value', $this->value);
	}

	public function aLoopSwapsTwoFields(): void
	{
		$this->value = new First(new Traced());
		$this->other = new Second(new Traced());
		foreach ($this->list as $_) {
			$swap = $this->value;
			$this->value = $this->other;
			$this->other = $swap;
		}

		mark('value', $this->value);
		mark('other', $this->other);
	}

	private function init(): void
	{
		$this->value = new First(new Traced());
	}

	private function unreadable(): void
	{
		goto end;
		end:
	}

}
