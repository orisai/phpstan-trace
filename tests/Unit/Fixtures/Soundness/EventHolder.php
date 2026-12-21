<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness;

final class EventHolder
{

	/** @var list<callable> */
	public array $onChange = [];

}
