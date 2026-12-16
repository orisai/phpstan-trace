<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Passing;

/**
 * @param mixed $value
 */
function passingBody(&$value): void
{
	$value = 1;
}

trait PassingBodyTrait
{

	/**
	 * @param mixed $value
	 */
	public function traitBody(&$value): void
	{
		$value = 2;
	}

}

abstract class PassingBodies
{

	use PassingBodyTrait;

	/**
	 * @param mixed $value
	 */
	public function body(&$value): void
	{
		$value = 3;
	}

	/**
	 * @param mixed $value
	 */
	abstract public function bodiless(&$value): void;

}
