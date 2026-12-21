<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness;

final class Handlers
{

	/** @var list<callable> */
	public array $onChange = [];

	/** @var mixed */
	public $named;

	public function appendingByValue(): void
	{
		$traced = new Traced();
		$this->onChange[] = function () use ($traced): void {
			mark('byValue', $traced);
		};
		$traced = $this->named;
	}

	public function appendingByReference(): void
	{
		$traced = new Traced();
		$this->onChange[] = function () use (&$traced): void {
			mark('byReference', $traced);
		};
		$traced = $this->named;
	}

}
