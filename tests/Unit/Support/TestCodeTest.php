<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Support;

use OriPhpstan\Trace\Support\PackageType;
use OriPhpstan\Trace\Support\ProjectInstalledVersions;
use OriPhpstan\Trace\Support\TestCode;
use Tests\OriPhpstan\Trace\Toolkit\BaseTestCase;
use function dirname;
use function realpath;

/**
 * @group windows
 */
final class TestCodeTest extends BaseTestCase
{

	public function testPathsAreAbsoluteOrStartInTheWorkingDirectory(): void
	{
		$root = dirname(__DIR__, 3);
		foreach ([__DIR__, 'tests/Unit/Support', './tests/Unit/Support/'] as $path) {
			$tests = new TestCode(
				null,
				[$path],
				new PackageType('closed'),
				ProjectInstalledVersions::fromRawData([], 'none'),
				$root,
			);

			self::assertSame([realpath(__DIR__)], $tests->paths(), $path);
			self::assertTrue($tests->isTest(__FILE__), $path);
			self::assertFalse($tests->isTest($root . '/src/Support/TestCode.php'), $path);
		}
	}

}
