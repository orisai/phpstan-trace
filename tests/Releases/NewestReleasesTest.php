<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Releases;

use OriPhpstan\Trace\Support\ProjectInstalledVersions;
use Tests\OriPhpstan\Trace\Toolkit\BaseTestCase;
use Tests\OriPhpstan\Trace\Toolkit\SupportedVersionsTable;
use function array_keys;
use function ltrim;
use function sprintf;
use function strpos;
use function version_compare;

/**
 * The installed release of every package of the supported-versions table was checked; fails when a new release is
 * installed, so it runs apart from the suite (make tests-releases).
 */
final class NewestReleasesTest extends BaseTestCase
{

	/**
	 * @dataProvider providePackages
	 */
	public function testInstalledReleaseWasChecked(string $package): void
	{
		$installed = ProjectInstalledVersions::get('orisai/phpstan-trace')->getPrettyVersion($package);
		self::assertNotNull($installed, sprintf('%s is not installed.', $package));
		$installed = ltrim($installed, 'v');

		$row = null;
		foreach (SupportedVersionsTable::rows()[$package] as $candidate) {
			if (strpos($installed . '.', $candidate['line'] . '.') === 0) {
				$row = $candidate;
			}
		}

		self::assertNotNull($row, sprintf(
			'%s %s belongs to no line of the table in %s. Check it, then add its line.',
			$package,
			$installed,
			SupportedVersionsTable::DOC,
		));
		self::assertTrue(version_compare($installed, $row['newest']) <= 0, sprintf(
			'%s %s is newer than %s, the newest release of its %s line the package was checked against. Check the'
			. ' releases in between as %s describes, then raise the newest checked release.',
			$package,
			$installed,
			$row['newest'],
			$row['line'],
			SupportedVersionsTable::DOC,
		));
	}

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function providePackages(): iterable
	{
		foreach (array_keys(SupportedVersionsTable::rows()) as $package) {
			yield $package => [$package];
		}
	}

}
