<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Support;

use OriPhpstan\Trace\Support\AbsentSymbols;
use OriPhpstan\Trace\Support\InstalledPackages;
use PHPStan\Analyser\ResultCache\ClassResultCacheValueExtension;
use PHPStan\Analyser\ResultCache\ConstantResultCacheValueExtension;
use PHPStan\Analyser\ResultCache\FunctionResultCacheValueExtension;
use PHPStan\Analyser\ValueDependencyCollector;
use PHPStan\Testing\PHPStanTestCase;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\OriPhpstan\Trace\Toolkit\FileSystem;
use Tests\OriPhpstan\Trace\Toolkit\TempDirectory;
use function array_keys;
use function dirname;

/**
 * @group windows
 */
final class AbsentSymbolsTest extends PHPStanTestCase
{

	public function testAbsentSymbolsAreGivenAsValuesOfTheResultCache(): void
	{
		self::assertSame(
			[
				'class Absent' => [ClassResultCacheValueExtension::class, 'Absent', ValueDependencyCollector::MISSING],
				'function app\absent' => [FunctionResultCacheValueExtension::class, 'app\absent', ValueDependencyCollector::MISSING],
				'constant app\ABSENT' => [ConstantResultCacheValueExtension::class, 'app\ABSENT', ValueDependencyCollector::MISSING],
			],
			$this->absent()->among([
				'class ' . self::class,
				'class Absent',
				'function strlen',
				'function app\absent',
				'constant PHP_EOL',
				'constant app\ABSENT',
			]),
		);
	}

	public function testAnAbsentAncestorIsOfEveryClassExtendingIt(): void
	{
		$parent = 'class ' . __NAMESPACE__ . '\Fixtures\AbsentParent';

		self::assertSame([$parent], array_keys($this->absent()->among(['class ' . Fixtures\Heir::class])));
	}

	public function testTheSymbolsOfAFileAreThoseItNames(): void
	{
		$namespace = __NAMESPACE__ . '\Fixtures\\';

		self::assertSame(
			[
				'class ' . $namespace . 'AbsentParent',
				'class ' . $namespace . 'AbsentHeld',
				'constant ABSENT_CONSTANT',
				'constant tests\oriphpstan\trace\unit\support\fixtures\ABSENT_CONSTANT',
			],
			array_keys($this->absent()->namedIn([__DIR__ . '/Fixtures/Holder.php', __DIR__ . '/Fixtures/Held.php'])),
		);
	}

	public function testAFileOfAnInstalledPackageIsNotRead(): void
	{
		$file = (new ReflectionClass(TestCase::class))->getFileName();
		self::assertNotFalse($file);

		self::assertSame([], $this->absent()->namedIn([$file]));
		self::assertSame(
			[],
			$this->absent()->namedIn([dirname($file, 5) . '/composer/../phpunit/phpunit/src/Framework/TestCase.php']),
		);
	}

	public function testTheBodiesAreLeftOutWhereOnlyTheDeclarationsWereRead(): void
	{
		$directory = TempDirectory::path('absent-symbols-bodies');
		FileSystem::write($directory . '/bodies.php', '<?php function f(AbsentTyped $a) { new AbsentUsed(); }');

		self::assertSame(
			['class AbsentTyped', 'class AbsentUsed'],
			array_keys($this->absent()->namedIn([$directory . '/bodies.php'])),
		);
		self::assertSame(
			['class AbsentTyped'],
			array_keys($this->absent()->namedInDeclarationsOf([$directory . '/bodies.php'])),
		);
		FileSystem::delete($directory);
	}

	public function testAFileThatDoesNotParseNamesNothing(): void
	{
		$directory = TempDirectory::path('absent-symbols');
		FileSystem::write($directory . '/broken.php', '<?php new Absent(');

		self::assertSame([], $this->absent()->namedIn([$directory . '/broken.php']));
		FileSystem::delete($directory);
	}

	private function absent(): AbsentSymbols
	{
		return new AbsentSymbols(self::createReflectionProvider(), self::getParser(), new InstalledPackages());
	}

}
