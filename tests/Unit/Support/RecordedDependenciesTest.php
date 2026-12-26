<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Support;

use OriPhpstan\Trace\Support\FileHashes;
use OriPhpstan\Trace\Support\FileReplacement;
use OriPhpstan\Trace\Support\InstalledPackages;
use OriPhpstan\Trace\Support\RecordedDependencies;
use PHPStan\Analyser\NodeScopeResolver;
use PHPStan\Analyser\ScopeContext;
use PHPStan\Analyser\ScopeFactory;
use PHPStan\Dependency\DependencyResolver;
use PHPStan\Testing\PHPStanTestCase;
use Tests\OriPhpstan\Trace\Toolkit\FileSystem;
use Tests\OriPhpstan\Trace\Toolkit\TempDirectory;
use function sha1_file;

/** What a walk depended on is recorded as PHPStan's result cache resolves it and stays current while nothing of it changes. */
final class RecordedDependenciesTest extends PHPStanTestCase
{

	public function testTheFilesDeclaringWhatTheWalkReflectedAreRecordedWithTheTraitsTheyUse(): void
	{
		$recorded = $this->walkOf(__DIR__ . '/Recorded/script.php');

		self::assertSame(
			[
				'files' => [
					__DIR__ . '/Recorded/Lib.php' => sha1_file(__DIR__ . '/Recorded/Lib.php'),
					__DIR__ . '/Recorded/Makes.php' => sha1_file(__DIR__ . '/Recorded/Makes.php'),
				],
				'packages' => [],
			],
			$recorded,
		);
	}

	public function testTheTraitsOfAWalkedClassAreRecorded(): void
	{
		self::assertArrayHasKey(__DIR__ . '/Recorded/Makes.php', $this->walkOf(__DIR__ . '/Recorded/Lib.php')['files']);
	}

	public function testARecordIsCurrentWhileItsFilesAndPackagesAreAsRecorded(): void
	{
		$file = TempDirectory::path('recorded-dependencies') . '/Lib.php';
		FileSystem::write($file, '<?php // one');
		try {
			$dependencies = $this->dependencies();
			$packages = new InstalledPackages();
			$record = [
				'files' => [$file => (string) sha1_file($file)],
				'packages' => ['phpunit/phpunit' => $packages->versionOf('phpunit/phpunit')],
			];
			self::assertTrue($dependencies->unchanged($record));
			self::assertFalse($dependencies->unchanged(['packages' => ['phpunit/phpunit' => 'old']] + $record));

			FileSystem::write($file, '<?php // two');
			self::assertTrue($dependencies->unchanged($record), 'a file is hashed once per build');
			$dependencies->reset([$file]);
			self::assertFalse($dependencies->unchanged($record));
		} finally {
			FileSystem::delete(TempDirectory::path('recorded-dependencies'));
		}
	}

	public function testARecordOfTheEditedCopyIsNotCurrentForTheSavedFileNorTheOppositeWay(): void
	{
		$file = __DIR__ . '/Recorded/Lib.php';
		$saved = ['files' => [$file => (string) sha1_file($file)], 'packages' => []];
		$replacement = new FileReplacement($file, __DIR__ . '/Recorded/Makes.php');
		$edited = ['files' => [$file => (new FileHashes($replacement))->of($file)], 'packages' => []];

		self::assertTrue($this->dependencies($replacement)->unchanged($edited));
		self::assertFalse($this->dependencies($replacement)->unchanged($saved));
		self::assertTrue($this->dependencies()->unchanged($saved));
		self::assertFalse($this->dependencies()->unchanged($edited));
	}

	public function testTheUnionHoldsEveryRecord(): void
	{
		self::assertSame(
			['files' => ['/a' => '1', '/b' => '2'], 'packages' => ['acme/a' => '1']],
			RecordedDependencies::union([
				['files' => ['/b' => '2'], 'packages' => []],
				['files' => ['/a' => '1', '/b' => '2'], 'packages' => ['acme/a' => '1']],
			]),
		);
	}

	/**
	 * @return array{files: array<string, string>, packages: array<string, string>}
	 */
	private function walkOf(string $file): array
	{
		$container = self::getContainer();
		$found = $container->getByType(NodeScopeResolver::class)->processFileNodes(
			self::getParser()->parseFile($file),
			$container->getByType(ScopeFactory::class)->create(ScopeContext::create($file)),
			static function (): void {
			},
		);
		$dependencies = $this->dependencies();
		$dependencies->reset([$file]);

		return $dependencies->resolve($found);
	}

	private function dependencies(?FileReplacement $replacement = null): RecordedDependencies
	{
		return new RecordedDependencies(
			self::getContainer()->getByType(DependencyResolver::class),
			new InstalledPackages(),
			$replacement,
		);
	}

}
