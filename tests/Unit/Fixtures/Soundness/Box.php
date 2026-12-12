<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness;

final class Box
{

	/** @var mixed */
	public $value;

	public function __construct(Traced $seed)
	{
	}

}
