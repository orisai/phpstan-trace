<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Hierarchy\Fixtures\Finality\App;

interface Contract
{

	public const NAME = 'contract';

	public function run(): void;

}
