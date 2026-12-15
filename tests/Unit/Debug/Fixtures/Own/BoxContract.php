<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Debug\Fixtures\Own;

use Tests\OriPhpstan\Trace\Unit\Debug\Fixtures\Vendor\Box;

interface BoxContract
{

	public function handle(Box $box): void;

	public function pass(Box $box): self;

}
