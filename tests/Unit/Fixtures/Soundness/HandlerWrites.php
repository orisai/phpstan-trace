<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness;

use RuntimeException;
use function iterator_to_array;

final class HandlerWrites
{

	/** @var list<callable> */
	public array $onChange = [];

	/** @var mixed */
	public $named;

	/** @var mixed */
	public $unknown;

	/** @var mixed */
	private $kept;

	/** @var mixed */
	private static $shared;

	public function throughAReference(): void
	{
		$value = new Traced();
		$reference = &$value;
		$reference = $this->named;
		$this->onChange[] = function () use ($value): void {
			mark('throughAReference', $value);
		};
	}

	public function throughAReferenceOfAReference(): void
	{
		$value = new Traced();
		$one = &$value;
		$two = &$one;
		$two = $this->named;
		$this->onChange[] = function () use (&$value): void {
			mark('throughAReferenceOfAReference', $value);
		};
	}

	public function referenceToAProperty(): void
	{
		$value = new Traced();
		$value = &$this->named;
		$this->onChange[] = function () use ($value): void {
			mark('referenceToAProperty', $value);
		};
	}

	public function storedByReference(): void
	{
		$value = new Traced();
		$this->unknown = [&$value];
		$this->onChange[] = function () use ($value): void {
			mark('storedByReference', $value);
		};
	}

	public function foreachOfALiteral(): void
	{
		foreach ([new Traced(), $this->named] as $value) {
			$this->onChange[] = function () use ($value): void {
				mark('foreachOfALiteral', $value);
			};
		}
	}

	public function foreachOfUnknownItems(): void
	{
		$value = new Traced();
		foreach ($this->unknown as $key => $value) {
			// the loop only binds
		}

		$this->onChange[] = function () use ($value, $key): void {
			mark('foreachOfUnknownItems', $value);
			mark('foreachKey', $key);
		};
	}

	public function foreachByReference(): void
	{
		$value = new Traced();
		foreach ($this->unknown as &$value) {
			// the loop only binds
		}

		$this->onChange[] = function () use ($value): void {
			mark('foreachByReference', $value);
		};
	}

	public function destructured(): void
	{
		$first = new Traced();
		[$first, 'k' => $second] = [$this->named, 'k' => new Traced()];
		[$third] = $this->unknown;
		$this->onChange[] = function () use ($first, $second, $third): void {
			mark('destructuredFirst', $first);
			mark('destructuredSecond', $second);
			mark('destructuredUnknown', $third);
		};
	}

	public function caught(): void
	{
		$value = new Traced();
		try {
			$this->destructured();
		} catch (RuntimeException $value) {
			// the catch only binds
		}

		$this->onChange[] = function () use ($value): void {
			mark('caught', $value);
		};
	}

	public function globalVariable(): void
	{
		$value = new Traced();
		global $value;
		$this->onChange[] = function () use ($value): void {
			mark('globalVariable', $value);
		};
	}

	public function staticVariable(): void
	{
		static $value;
		$value = new Traced();
		$this->onChange[] = function () use ($value): void {
			mark('staticVariable', $value);
		};
	}

	/**
	 * @param mixed $value
	 */
	public function parameter($value, int $number): void
	{
		$this->onChange[] = function () use ($value, $number): void {
			mark('parameter', $value);
			mark('scalarParameter', $number);
		};
	}

	public function filledByACall(): void
	{
		$value = new Traced();
		$this->fill($value);
		$kept = new Traced();
		$this->read($kept);
		$this->onChange[] = function () use ($value, $kept): void {
			mark('filledByACall', $value);
			mark('readByACall', $kept);
		};
	}

	public function extracted(): void
	{
		$value = new Traced();
		extract($this->unknown);
		$this->onChange[] = function () use ($value): void {
			mark('extracted', $value);
		};
	}

	public function included(): void
	{
		$value = new Traced();
		include __DIR__ . '/included.php';
		$this->onChange[] = function () use ($value): void {
			mark('included', $value);
		};
	}

	public function assignedWhereNull(): void
	{
		$value = null;
		$value ??= new Traced();
		$this->onChange[] = fn () => mark('assignedWhereNull', $value);
	}

	public function foreachOfNestedItems(): void
	{
		foreach ([[new Traced()], [$this->named]] as [$value]) {
			$this->onChange[] = function () use ($value): void {
				mark('foreachOfNestedItems', $value);
			};
		}
	}

	public function foreachOfAProperty(): void
	{
		foreach ($this->named as $value) {
			$this->onChange[] = function () use ($value): void {
				mark('foreachOfAProperty', $value);
			};
		}
	}

	public function foreachOfACall(): void
	{
		foreach (iterator_to_array($this->named) as $value) {
			$this->onChange[] = function () use ($value): void {
				mark('foreachOfACall', $value);
			};
		}
	}

	public function inAnArrowFunction(): void
	{
		$value = new Traced();
		$append = fn (array $list): array => $this->onChange = [function () use ($value): void {
			mark('inAnArrowFunction', $value);
		}];
		$value = $this->named;
	}

	public function takenByReference(int &$value): void
	{
		$this->onChange[] = function () use (&$value): void {
			mark('takenByReference', $value);
		};
	}

	public function variableVariable(string $name): void
	{
		$value = new Traced();
		$$name = $this->named;
		$this->onChange[] = function () use ($value): void {
			mark('variableVariable', $value);
		};
	}

	public function assignedACallResult(): void
	{
		$value = new Traced();
		if ($this->unknown) {
			$value = $this->unknown->get();
		}

		$this->onChange[] = function () use ($value): void {
			mark('assignedACallResult', $value);
		};
	}

	public function assignedByAClosure(): void
	{
		$value = new Traced();
		$assign = function () use (&$value): void {
			$other = $this->named;
			$value = $other;
		};
		$assign();
		$this->onChange[] = function () use ($value): void {
			mark('assignedByAClosure', $value);
		};
	}

	public function writtenInAClosure(): void
	{
		$value = new Traced();
		$append = function () use ($value): void {
			$own = $value;
			$other = $this->named;
			$this->onChange[] = function () use ($own, $other): void {
				mark('ownOfAClosure', $own);
				mark('otherOfAClosure', $other);
			};
		};
		$append();
	}

	public function anotherLocalOfAClosure(): void
	{
		$value = new Traced();
		$other = static function (): void {
			$value = self::$shared;
		};
		$other();
		$this->onChange[] = function () use ($value): void {
			mark('anotherLocalOfAClosure', $value);
		};
	}

	public function replaced(): void
	{
		$value = $this->named;
		$value = new Traced();
		$this->onChange[] = function () use ($value): void {
			mark('replaced', $value);
		};
	}

	public function unsetAndCounted(): void
	{
		$value = new Traced();
		unset($value);
		$count = new Traced();
		$count = 1;
		$count++;
		$this->onChange[] = function () use ($value, $count): void {
			mark('unset', $value);
			mark('counted', $count);
		};
	}

	public function methodOfALocal(): void
	{
		$object = new Traced();
		$object = $this->named;
		$this->onChange[] = [$object, 'unread'];
	}

	public function readFromAField(): void
	{
		$value = $this->kept;
		$this->onChange[] = function () use ($value): void {
			mark('readFromAField', $value);
		};
	}

	public function assignedFromAKnownVariable(): void
	{
		$known = $this->kept;
		$value = $known;
		$this->onChange[] = function () use ($value): void {
			mark('assignedFromAKnownVariable', $value);
		};
	}

	public function firesTwice(): void
	{
		$this->kept = new Traced();
		$this->onChange();
		mark('between');
		$this->kept = $this->named;
		$this->onChange();
	}

	/**
	 * @param mixed $value
	 */
	private function fill(&$value): void
	{
		$value = $this->named;
	}

	private function read(Traced $value): void
	{
	}

}
