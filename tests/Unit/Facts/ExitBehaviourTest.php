<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts;

use PHPUnit\Framework\TestCase;
use function escapeshellarg;
use function exec;
use const PHP_BINARY;

/**
 * What the core takes for CallEffect::exiting(), pinned on the PHP running the tests: an exit inside a try reaches no
 * catch, even of Throwable, and runs no finally block; only the shutdown functions run.
 */
final class ExitBehaviourTest extends TestCase
{

	/**
	 * @dataProvider provideWays
	 */
	public function testAnExitRunsNoCatchAndNoFinally(string $how): void
	{
		$output = [];
		exec(
			escapeshellarg(PHP_BINARY) . ' -n ' . escapeshellarg(__DIR__ . '/Fixtures/Exit/exit.php') . ' '
				. escapeshellarg($how) . ' 2>&1',
			$output,
			$code,
		);

		self::assertSame(['try', 'shutdown'], $output);
		self::assertSame(0, $code);
	}

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function provideWays(): iterable
	{
		yield 'exit' => ['exit'];
		yield 'die' => ['die'];
		yield 'a function that exits' => ['call'];
		yield 'a closure that exits' => ['closure'];
	}

}
