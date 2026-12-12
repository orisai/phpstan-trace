<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness;

abstract class AbstractFields
{

	/** @var mixed */
	public $value;

	public function abstractHookMayWrite(): void
	{
		$this->value = new First(new Traced());
		$this->hook();
		$this->value = new Second(new Traced());
		mark('value', $this->value);
	}

	abstract protected function hook(): void;

}
