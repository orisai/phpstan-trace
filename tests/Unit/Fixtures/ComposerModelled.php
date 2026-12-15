<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures;

final class ComposerModelled
{

	public static function run(int $value): void
	{
		mark('modelledBody');
	}

}
