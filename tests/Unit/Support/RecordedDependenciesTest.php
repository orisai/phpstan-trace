<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Support;

use OriPhpstan\Trace\Support\AbsentSymbols;
use OriPhpstan\Trace\Support\ExtensionReads;
use OriPhpstan\Trace\Support\FileReplacement;
use OriPhpstan\Trace\Support\InstalledPackages;
use OriPhpstan\Trace\Support\RecordedDependencies;
use OriPhpstan\Trace\Support\RerunValueExtension;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\ParserFactory;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\NodeScopeResolver;
use PHPStan\Analyser\ResultCache\DirectoryResultCacheValueExtension;
use PHPStan\Analyser\ResultCache\FileResultCacheValueExtension;
use PHPStan\Analyser\ResultCache\ResultCacheValueExtension;
use PHPStan\Analyser\Scope;
use PHPStan\Analyser\ScopeContext;
use PHPStan\Analyser\ScopeFactory;
use PHPStan\Analyser\ValueDependencyCollector;
use PHPStan\Dependency\DependencyResolver;
use PHPStan\Testing\PHPStanTestCase;
use Tests\OriPhpstan\Trace\Toolkit\FileSystem;
use Tests\OriPhpstan\Trace\Toolkit\TempDirectory;
use function array_keys;
use function assert;
use function bin2hex;
use function random_bytes;
use function sha1_file;
use function sprintf;
use function strpos;

/** What a walk depended on is recorded as PHPStan's result cache resolves it and stays current while nothing of it changes. */
final class RecordedDependenciesTest extends PHPStanTestCase
{

	private string $directory;

	/** A function of a file cannot be declared again by the file of another test. */
	private string $function;

	/**
	 * @return list<string>
	 */
	public static function getAdditionalConfigFiles(): array
	{
		return [__DIR__ . '/Fixtures/lookups.neon'];
	}

	protected function setUp(): void
	{
		parent::setUp();

		$this->directory = TempDirectory::path('recorded-dependencies');
		$this->function = 'made_' . bin2hex(random_bytes(8));
	}

	protected function tearDown(): void
	{
		FileSystem::delete($this->directory);

		parent::tearDown();
	}

	public function testTheFilesDeclaringWhatTheWalkReflectedAreRecordedWithTheTraitsTheyUse(): void
	{
		$recorded = $this->walkOf(__DIR__ . '/Recorded/script.php');

		self::assertSame(
			[__DIR__ . '/Recorded/Lib.php', __DIR__ . '/Recorded/Makes.php'],
			array_keys($recorded['files']),
		);
		self::assertSame([], $recorded['packages']);
		self::assertSame([__DIR__ . '/Recorded/Lib.php'], self::declared($recorded), 'a trait is compared whole');
	}

	public function testTheTraitsOfAWalkedClassAreRecorded(): void
	{
		self::assertArrayHasKey(__DIR__ . '/Recorded/Makes.php', $this->walkOf(__DIR__ . '/Recorded/Lib.php')['files']);
	}

	public function testARecordIsCurrentWhileItsFilesDeclareTheSameAndItsPackagesAreAsRecorded(): void
	{
		$file = $this->file("<?php\nfunction %s(): int\n{\n\treturn 1;\n}\n");
		$dependencies = $this->dependencies();
		$packages = new InstalledPackages();
		$record = $this->walkOf($this->directory . '/script.php', '<?php ' . $this->function . '();', $dependencies);
		$record['packages'] = ['phpunit/phpunit' => $packages->versionOf('phpunit/phpunit')];
		self::assertSame([$file], self::declared($record));
		$whole = ['files' => [$file => sha1_file($file)]] + $record;
		self::assertTrue($dependencies->unchanged($record));
		self::assertTrue($dependencies->unchanged($whole));
		self::assertFalse($dependencies->unchanged(['packages' => ['phpunit/phpunit' => 'old']] + $record));

		$this->write("<?php\nfunction %s(): string\n{\n\treturn 1;\n}\n");
		self::assertTrue($dependencies->unchanged($record), 'a file is hashed once per build');
		$dependencies->reset([$file]);
		self::assertFalse($dependencies->unchanged($record), 'its facts are of another content');
		self::assertFalse($this->dependencies()->unchanged($record), 'a declaration');

		$this->write("<?php\n// a body\nfunction %s(): int\n{\n\treturn 2;\n}\n");
		self::assertTrue($this->dependencies()->unchanged($record), 'a body');
		self::assertFalse($this->dependencies()->unchanged($whole), 'a file compared whole');

		FileSystem::delete($file);
		self::assertFalse($this->dependencies()->unchanged($record), 'a deleted file');
	}

	public function testARecordOfTheEditedCopyIsNotCurrentForTheSavedFileNorTheOppositeWay(): void
	{
		$file = $this->file("<?php\nfunction %s(): int\n{\n\treturn 1;\n}\n");
		$script = $this->directory . '/script.php';
		$call = '<?php ' . $this->function . '();';
		$saved = $this->walkOf($script, $call);
		$copy = $this->directory . '/copy.php';
		FileSystem::write($copy, sprintf("<?php\nfunction %s(): string\n{\n\treturn '';\n}\n", $this->function));
		$replacement = new FileReplacement($file, $copy);
		$edited = $this->walkOf($script, $call, $this->dependencies([], false, $replacement));

		self::assertSame([$file], array_keys($edited['files']));
		self::assertSame([], self::declared($edited));
		self::assertTrue($this->dependencies([], false, $replacement)->unchanged($edited));
		self::assertFalse($this->dependencies([], false, $replacement)->unchanged($saved));
		self::assertTrue($this->dependencies()->unchanged($saved));
		self::assertFalse($this->dependencies()->unchanged($edited));
	}

	public function testAFileIsComparedWholeWhereAnExtensionMayHaveReadABody(): void
	{
		$file = $this->file("<?php\nfunction %s(): int\n{\n\treturn 1;\n}\n");
		$script = $this->directory . '/script.php';
		$other = $this->directory . '/Other.php';
		$tracks = static fn (callable $track): callable => static function (Node $node, Scope $scope) use ($track): void {
			assert($scope instanceof DependencyTracker);
			if ($node instanceof FuncCall) {
				$track($scope);
			}
		};
		$declarations = function (?callable $track, array $compared = [], bool $inferred = false) use ($script, $tracks): array {
			$record = $this->walkOf(
				$script,
				'<?php ' . $this->function . '();',
				$this->dependencies($compared, $inferred),
				$track !== null ? $tracks($track) : null,
			);

			return [array_keys($record['files']), self::declared($record)];
		};

		self::assertSame([[$file], [$file]], $declarations(null));
		$held = __DIR__ . '/Fixtures/Held.php';
		self::assertSame(
			[[$held, $file], [$held, $file]],
			$declarations(static function (DependencyTracker $scope): void {
				$scope->trackClassDependency(Fixtures\Held::class);
			}),
		);
		self::assertSame([[$file], []], $declarations(static function (DependencyTracker $scope) use ($file): void {
			$scope->trackFileDependency($file);
		}));
		self::assertSame([[$other, $file], [$file]], $declarations(
			static function (DependencyTracker $scope) use ($other): void {
				$scope->trackFileDependency($other);
			},
		));
		self::assertSame([[$file], []], $declarations(static function (DependencyTracker $scope): void {
			$scope->trackDirectoryDependency(__DIR__, '*');
		}));
		$value = static function (DependencyTracker $scope): void {
			$scope->trackValueDependency(RerunValueExtension::class, 'body');
		};
		self::assertSame([[$file], []], $declarations($value));
		self::assertSame([[$file], [$file]], $declarations($value, [RerunValueExtension::class]));
		self::assertSame(
			[[$file], []],
			$declarations(null, [], true),
			'a private property may be inferred from a constructor',
		);
	}

	public function testWhatAWalkDidNotFindIsRecordedWhileAbsent(): void
	{
		$record = $this->walkOf(
			$this->directory . '/script.php',
			'<?php namespace Acme; new Absent(); absent(); echo ABSENT, \strlen(""), strlen("");',
			null,
			self::typing(),
		);
		self::assertSame([
			'class Acme\Absent',
			'constant ABSENT',
			'constant acme\ABSENT',
			'function absent',
			'function acme\absent',
			'function acme\strlen',
		], $record['absent']);

		$dependencies = $this->dependencies();
		self::assertTrue($dependencies->unchanged($record));
		foreach (['class ' . self::class, 'function strlen', 'constant PHP_EOL'] as $present) {
			self::assertFalse($dependencies->unchanged(['absent' => [$present]] + $record), $present);
		}
	}

	public function testWhatADeclarationNamesIsOfEveryWalkDependingOnIt(): void
	{
		$holder = Fixtures\Holder::class;
		$dependencies = $this->dependencies();
		$code = "<?php echo \\$holder::Value, \\$holder::Absent, \\$holder::Constant;";
		$names = 'Tests\OriPhpstan\Trace\Unit\Support\Fixtures\\';
		foreach (['first', 'second'] as $walk) {
			$record = $this->walkOf($this->directory . "/$walk.php", $code, $dependencies, self::typing());
			self::assertSame(
				[__DIR__ . '/Fixtures/Held.php', __DIR__ . '/Fixtures/Holder.php'],
				array_keys($record['files']),
				$walk,
			);
			self::assertSame([
				'class ' . $names . 'AbsentHeld',
				'class ' . $names . 'AbsentParent',
				'constant ABSENT_CONSTANT',
				'constant tests\oriphpstan\trace\unit\support\fixtures\ABSENT_CONSTANT',
			], $record['absent'], $walk);
		}
	}

	public function testAWalkWithinAWalkIsRecordedOnItsOwn(): void
	{
		$this->file("<?php\nfunction %s(): int\n{\n\treturn 1;\n}\n");
		$script = $this->directory . '/script.php';
		$inner = null;
		$outer = $this->walkOf(
			$script,
			'<?php ' . $this->function . '();',
			$this->dependencies(),
			function (Node $node) use ($script, &$inner): void {
				if ($node instanceof FuncCall) {
					$inner = $this->walkOf(
						$script,
						'<?php ' . $this->function . '();',
						$this->dependencies(),
						static function (Node $node, Scope $scope): void {
							assert($scope instanceof DependencyTracker);
							$scope->trackDirectoryDependency(__DIR__, '*');
						},
					);
				}
			},
		);
		self::assertNotNull($inner);
		self::assertSame([], self::declared($inner));
		self::assertCount(1, self::declared($outer));
	}

	public function testTheValuesOfWhatDescribesAClassAreOfEveryWalkDependingOnIt(): void
	{
		$collector = self::getContainer()->getByType(ValueDependencyCollector::class);
		$classes = [self::createReflectionProvider()->getClass(self::class)];
		$reads = new ExtensionReads($collector);
		self::assertSame([], $reads->files([], $classes));

		$collector->recordForClass(PHPStanTestCase::class, FileResultCacheValueExtension::class, __FILE__);
		self::assertSame([__FILE__], $reads->files([], $classes));

		$collector->recordForClass(PHPStanTestCase::class, DirectoryResultCacheValueExtension::class, __DIR__ . "\0*");
		self::assertNull($reads->files([], $classes));
		self::assertSame([], $reads->files([], []));
	}

	public function testTheUnionHoldsEveryRecordAndComparesWholeWhatOneOfThemDoes(): void
	{
		self::assertSame(
			[
				'files' => ['/a' => '1', '/b' => '2', '/c' => 'now c', '/d' => 'now', '/e' => 'now'],
				'packages' => ['acme/a' => '1'],
				'absent' => ['class A', 'class B'],
			],
			RecordedDependencies::union([
				[
					'files' => ['/b' => '2', '/c' => 'old c', '/d' => 'old d', '/e' => 'now'],
					'packages' => [],
					'absent' => ['class B'],
				],
				[
					'files' => ['/a' => '1', '/b' => '2', '/c' => 'now c', '/d' => 'now', '/e' => 'old e'],
					'packages' => ['acme/a' => '1'],
					'absent' => ['class A', 'class B'],
				],
			]),
		);
	}

	/**
	 * @return callable(Node, Scope): void
	 */
	private static function typing(): callable
	{
		return static function (Node $node, Scope $scope): void {
			if ($node instanceof Expr) {
				$scope->getType($node);
			}
		};
	}

	private function file(string $code): string
	{
		$file = $this->write($code);
		require_once $file;

		return $file;
	}

	private function write(string $code): string
	{
		$file = $this->directory . '/functions.php';
		FileSystem::write($file, sprintf($code, $this->function));

		return $file;
	}

	/**
	 * @param array{files: array<string, string>, packages: array<string, string>, absent: list<string>} $recorded
	 * @return list<string> the files compared by what they declare
	 */
	private static function declared(array $recorded): array
	{
		$files = [];
		foreach ($recorded['files'] as $file => $record) {
			if (strpos($record, ' ') !== false) {
				$files[] = $file;
			}
		}

		return $files;
	}

	/**
	 * @param (callable(Node, Scope): void)|null $callback
	 * @return array{files: array<string, string>, packages: array<string, string>, absent: list<string>}
	 */
	private function walkOf(
		string $file,
		?string $code = null,
		?RecordedDependencies $dependencies = null,
		?callable $callback = null
	): array
	{
		$container = self::getContainer();
		$parser = self::getParser();
		$dependencies ??= $this->dependencies();
		$dependencies->reset([$file]);

		return $dependencies->record(static fn (): array => [
			null,
			$container->getByType(NodeScopeResolver::class)->processFileNodes(
				$code === null ? $parser->parseFile($file) : $parser->parseString($code),
				$container->getByType(ScopeFactory::class)->create(ScopeContext::create($file)),
				$callback ?? static function (): void {
				},
			),
		])[1];
	}

	/**
	 * @param list<class-string<ResultCacheValueExtension>> $compared
	 */
	private function dependencies(
		array $compared = [],
		bool $constructorsInferred = false,
		?FileReplacement $replacement = null
	): RecordedDependencies
	{
		$container = self::getContainer();

		return new RecordedDependencies(
			$container->getByType(DependencyResolver::class),
			new InstalledPackages(),
			new ExtensionReads($container->getByType(ValueDependencyCollector::class), $compared),
			new AbsentSymbols(self::createReflectionProvider(), self::getParser(), new InstalledPackages()),
			(new ParserFactory())->createForHostVersion(),
			$constructorsInferred,
			$replacement,
		);
	}

}
