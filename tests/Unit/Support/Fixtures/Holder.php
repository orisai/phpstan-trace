<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Support\Fixtures;

class Holder extends AbsentParent
{

	public const Value = Held::Value;

	public const Absent = AbsentHeld::Value;

	public const Constant = ABSENT_CONSTANT;

}
