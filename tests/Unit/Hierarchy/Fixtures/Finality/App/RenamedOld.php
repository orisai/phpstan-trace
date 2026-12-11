<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Hierarchy\Fixtures\Finality\App;

class_alias(Renamed::class, RenamedOld::class);
if (false) {
	class RenamedOld extends Renamed
	{

		public const NAME = 'old';

		public function helper(): void
		{
		}

	}
}
