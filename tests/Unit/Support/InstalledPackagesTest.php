<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Support;

use Composer\InstalledVersions;
use OriPhpstan\Trace\Support\InstalledPackages;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use function phpversion;

/**
 * @group windows
 */
final class InstalledPackagesTest extends TestCase
{

	public function testAFileBelongsToThePackageInstalledAroundIt(): void
	{
		$packages = new InstalledPackages();

		self::assertSame(
			'phpunit/phpunit',
			$packages->packageOf((string) (new ReflectionClass(TestCase::class))->getFileName()),
		);
		self::assertNull($packages->packageOf(__FILE__), 'a file of the root package');
	}

	public function testTheVersionIsTheInstalledReference(): void
	{
		$packages = new InstalledPackages();

		self::assertSame(InstalledVersions::getReference('phpunit/phpunit'), $packages->versionOf('phpunit/phpunit'));
		self::assertSame(phpversion('json'), $packages->versionOf('ext-json'));
		self::assertSame('', $packages->versionOf('acme/missing'));
	}

}
