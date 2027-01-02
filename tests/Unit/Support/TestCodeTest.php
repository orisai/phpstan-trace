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

	public function testAdditionalPathsAreAddedToTheDetectedAndTheGivenOnes(): void
	{
		$root = dirname(__DIR__, 3);
		$installed = ProjectInstalledVersions::fromRawData(
			[['root' => ['install_path' => $root], 'versions' => ['app' => []]]],
			'app',
		);
		$paths = static fn (?array $testPaths, array $additional): array => (new TestCode(
			null,
			$testPaths,
			new PackageType('closed'),
			$installed,
			$root,
			null,
			$additional,
		))->paths();

		$detected = $paths(null, []);
		self::assertContains(realpath($root . '/tests'), $detected);
		self::assertEqualsCanonicalizing([...$detected, realpath($root . '/tools')], $paths(null, ['tools']));
		self::assertEqualsCanonicalizing(
			[realpath($root . '/src'), realpath($root . '/tools')],
			$paths(['src'], ['tools']),
		);
	}

}
