<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness;

final class EventHolder
{

	/** @var list<callable> */
	public array $onChange = [];

	/**
	 * @param-immediately-invoked-callable $callback
	 */
	public function invokes(callable $callback): void
	{
		$callback();
	}

	public function keeps(callable $callback): void
	{
		$this->onChange[] = $callback;
	}

}
