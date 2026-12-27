<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Observed;

use Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness\Traced;

/** Callables handed to code the trace does not read. */
class LaterRuns
{

	public int $changed = 0;

	public function onlyWhatItIsHanded(object $unknown): void
	{
		$unknown->later(static function (object $row): void {
			$row->add('name');
			$row->add('nested', static fn (object $inner): object => $inner->add('name'));
		});
	}

	public function callingACapture(object $unknown): void
	{
		$held = new Traced();
		$unknown->later(static function () use ($held): void {
			$held->run();
		});
	}

	public function writingACapture(object $unknown): void
	{
		$held = null;
		$unknown->later(static function () use (&$held): void {
			$held = new Traced();
		});
		$held = null;
	}

	public function ownObject(object $unknown): void
	{
		$unknown->later(function (): void {
			$this->changed = 1;
		});
	}

	public function creating(object $unknown): void
	{
		$unknown->later(static function (): void {
			new Traced();
		});
	}

	public function callingAFunction(object $unknown): void
	{
		$unknown->later(static function (): void {
			phpversion();
		});
	}

	public function variableVariable(object $unknown): void
	{
		$unknown->later(static function (string $name): void {
			unset($$name);
		});
	}

	public function finalMethod(object $unknown): void
	{
		$unknown->later([$this, 'row']);
	}

	public function firstClassMethod(object $unknown): void
	{
		$unknown->later($this->row(...));
	}

	public function overridableMethod(object $unknown): void
	{
		$unknown->later([$this, 'overridable']);
	}

	public function finalMethodUsingTheObject(object $unknown): void
	{
		$unknown->later([$this, 'usingTheObject']);
	}

	final public function row(object $row): void
	{
		$row->add('name');
		$row->add('rows', [$this, 'row']);
	}

	public function overridable(object $row): void
	{
		$row->add('name');
	}

	final public function usingTheObject(object $row): void
	{
		$row->add('rows', [$this, 'row']);
		$row->add($this->changed);
	}

}
