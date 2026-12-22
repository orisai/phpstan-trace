<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness85;

final class AppendedCallable
{

	/** @var list<callable> */
	public array $onChange = [];

	/** @var mixed */
	public $named;

	public function methodOfALocal(): void
	{
		$object = $this->named;
		$this->onChange[] = $object->unread(...);
	}

}
