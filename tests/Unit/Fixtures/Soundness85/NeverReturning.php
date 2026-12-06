<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness85;

use Throwable;

final class NeverReturning
{

	public function inATry(): void
	{
		try {
			self::halt();
		} catch (Throwable $e) {
			mark('caught');
		} finally {
			mark('finally');
		}
	}

	private static function halt(): never
	{
		mark('halting');
		undefined_halt();
	}

}
