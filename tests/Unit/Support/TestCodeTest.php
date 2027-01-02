<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Support;

use OriPhpstan\Trace\Support\PackageType;
use OriPhpstan\Trace\Support\ProjectInstalledVersions;
use OriPhpstan\Trace\Support\TestCode;
use Tests\OriPhpstan\Trace\Toolkit\BaseTestCase;
use function dirname;
use function getenv;
use function putenv;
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

	public function testThePathsAreAddedToTheOnesOfComposer(): void
	{
		$root = dirname(__DIR__, 3);
		$installed = ProjectInstalledVersions::fromRawData(
			[['root' => ['install_path' => $root], 'versions' => ['app' => []]]],
			'app',
		);
		$paths = static fn (array $additional): array => (new TestCode(
			null,
			$additional,
			new PackageType('closed'),
			$installed,
			$root,
		))->paths();

		$detected = $paths([]);
		self::assertContains(realpath($root . '/tests'), $detected);
		self::assertEqualsCanonicalizing([...$detected, realpath($root . '/tools')], $paths(['tools']));
	}

	public function testAComposerFileThatDoesNotExistIsTheUsualOne(): void
	{
		$root = dirname(__DIR__, 3);
		$installed = ProjectInstalledVersions::fromRawData(
			[['root' => ['install_path' => $root], 'versions' => ['app' => []]]],
			'app',
		);
		$given = getenv('COMPOSER');
		putenv('COMPOSER=none.json');
		try {
			$tests = new TestCode(null, [], new PackageType('closed'), $installed, $root);
		} finally {
			putenv($given === false ? 'COMPOSER' : 'COMPOSER=' . $given);
		}

		self::assertContains(realpath($root . '/tests'), $tests->paths());
	}

}
