<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Hierarchy\Fixtures\Finality\App;

abstract class AbstractBase
{

	public const NAME = 'base';

	public const KEPT = 'kept';

	public function helper(): void
	{
	}

	public function kept(): void
	{
	}

	abstract public function run(): void;

}
