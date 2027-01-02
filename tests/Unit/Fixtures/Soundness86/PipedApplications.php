<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness86;

use Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness\Traced;

final class PipedApplications
{

	public function piped(): void
	{
		new Traced() |> $this->second(1, ?);
	}

	public function pipedToAStaticMethod(): void
	{
		new Traced() |> self::first(?, 1);
	}

	/**
	 * @param mixed $first
	 */
	private static function first($first, int $second): void
	{
		mark('first', $first);
	}

	/**
	 * @param mixed $second
	 */
	private function second(int $first, $second): void
	{
		mark('second', $second);
	}

}
