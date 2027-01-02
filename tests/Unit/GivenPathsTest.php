<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit;

use OriPhpstan\Trace\GivenPaths;
use PHPUnit\Framework\TestCase;

final class GivenPathsTest extends TestCase
{

	/**
	 * @param list<string> $analysed
	 * @param list<string> $configured
	 * @param list<string> $expected
	 *
	 * @dataProvider providePaths
	 */
	public function testTheProjectIsThePathsGivenEitherWay(array $analysed, array $configured, array $expected): void
	{
		self::assertSame($expected, (new GivenPaths($analysed, $configured))->get());
	}

	/**
	 * @return iterable<string, array{list<string>, list<string>, list<string>}>
	 */
	public static function providePaths(): iterable
	{
		yield 'the configuration' => [['/src', '/tests'], ['/src', '/tests'], ['/src', '/tests']];
		yield 'the command line' => [['/src', '/tests'], [], ['/src', '/tests']];
		yield 'a part of the configured paths' => [['/src/Part.php'], ['/src', '/tests'], ['/src', '/tests']];
		yield 'a path outside the configured ones' => [['/other', '/src'], ['/src'], ['/src', '/other']];
		yield 'a path of a similar name' => [['/src2'], ['/src'], ['/src', '/src2']];
		yield 'nothing analysed' => [[], ['/src'], ['/src']];
	}

}
