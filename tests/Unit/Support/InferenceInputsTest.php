<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Support;

use OriPhpstan\Trace\Support\InferenceInputs;
use PHPStan\DependencyInjection\Container;
use PHPUnit\Framework\TestCase;
use Tests\OriPhpstan\Trace\Toolkit\FileSystem;
use Tests\OriPhpstan\Trace\Toolkit\TempDirectory;
use Tests\OriPhpstan\Trace\Unit\Support\Salted\SaltedExtension;
use function array_keys;
use function sha1_file;
use function str_replace;

final class InferenceInputsTest extends TestCase
{

	private string $directory;

	protected function setUp(): void
	{
		$this->directory = TempDirectory::path('inference-inputs');
	}

	protected function tearDown(): void
	{
		FileSystem::delete($this->directory);
	}

	public function testTheParametersOfOneRunAndThoseLeftOutAreNoInput(): void
	{
		$inputs = $this->inputs([
			'tmpDir' => '/tmp',
			'level' => 'max',
			'checkUnionTypes' => true,
			'custom' => ['editor' => 'a', 'kept' => 1],
			'parametersNotInvalidatingCache' => [['parameters', 'custom', 'editor']],
		]);

		self::assertSame(
			['checkUnionTypes' => true, 'custom' => ['kept' => 1], 'level' => 'max'],
			$inputs->parameters(),
		);
		self::assertSame(['custom' => ['kept' => 1], 'level' => 'max'], $inputs->parameters(['checkUnionTypes']));
	}

	public function testTheBootstrapStubAndScannedFilesAreHashed(): void
	{
		$file = $this->write('bootstrap.php', "<?php\n");
		$inputs = $this->inputs(['bootstrapFiles' => [$file], 'scanFiles' => [$this->directory . '/missing.php']]);

		self::assertSame(
			[$file => sha1_file($file), $this->directory . '/missing.php' => null],
			$inputs->files(),
		);
	}

	public function testAConfigurationFileCountsByWhatTheContainerDoesNotAnswer(): void
	{
		$files = [
			$this->write('baseline.neon', "parameters:\n\tignoreErrors:\n\t\t- '#^One$#'\n\n# end\n"),
			$this->write('baseline.php', "<?php return ['parameters' => ['ignoreErrors' => []]];\n"),
			$this->write('includes.neon', "includes:\n\t- baseline.neon\nparametersSchema:\n\ta: int()\n"),
			$this->write('inline.neon', "{parameters: {level: 1}}\n"),
			$this->write('multiline.neon', "parameters:\n\ttext: '''\nservices:\n\t'''\n"),
			$this->write('services.neon', "parameters:\n\tlevel: 1\n\nservices:\n\t- Extension\n"),
			$this->write('extensions.neon', "extensions:\n\tone: Extension\n"),
			$this->write('services.php', "<?php return ['services' => ['Extension']];\n"),
			$this->write('other.dist', "parameters:\n"),
		];

		self::assertSame(
			[$files[6], $files[8], $files[5], $files[7]],
			array_keys($this->inputs(['allConfigFiles' => $files])->definitions()),
		);
	}

	/**
	 * @dataProvider provideEdits
	 */
	public function testADefinitionCountsWhateverSurroundsIt(string $before, string $after, bool $same): void
	{
		$digests = [];
		foreach ([$before, $after] as $contents) {
			$digests[] = $this->inputs(
				['allConfigFiles' => [$this->write('extension.neon', $contents)]],
			)->definitions();
		}

		self::assertCount(1, $digests[0]);
		self::assertSame($same, $digests[0] === $digests[1]);
	}

	/**
	 * @return iterable<string, array{string, string, bool}>
	 */
	public static function provideEdits(): iterable
	{
		$file = "includes:\n\t- a.neon\n\nparameters:\n\tlevel: 1\n\n\tpath: x\n# end\n\nservices:\n\t- One(1)\n";

		yield 'a parameter' => [$file, str_replace('level: 1', 'level: 2', $file), true];
		yield 'a parameter after an empty line' => [$file, str_replace('path: x', "path: y\n\tmore: 1", $file), true];
		yield 'an include' => [$file, str_replace('a.neon', 'b.neon', $file), true];
		yield 'a comment' => [$file, str_replace("\t- One", "\t# parameters:\n\t- One", $file), true];
		yield 'an argument' => [$file, str_replace('One(1)', 'One(2)', $file), false];
		yield 'a service beside a parameter of its name' => [$file, "$file\nparameters:\n\tz: 1\n", true];
		yield 'a section after the parameters' => [
			"services:\n\t- One\nparameters:\n\ta: 1\nextensions:\n\tx: One\n",
			"services:\n\t- One\nparameters:\n\ta: 1\nextensions:\n\tx: Two\n",
			false,
		];

		yield 'a multi-line string looking like parameters' => [
			"services:\n\ta:\n\t\targuments:\n\t\t\t- '''\nparameters:\n\tone\n'''\n",
			"services:\n\ta:\n\t\targuments:\n\t\t\t- '''\nparameters:\n\ttwo\n'''\n",
			false,
		];

		yield 'an inline file' => [
			'{services: [One], parameters: {a: 1}}',
			'{services: [One], parameters: {a: 2}}',
			true,
		];

		yield 'an open bracket over a line looking like parameters' => [
			"services: {\n\ta: One,\nparameters: Two\n\t}\n",
			"services: {\n\ta: One,\nparameters: Three\n\t}\n",
			false,
		];

		yield 'Windows line ends' => [
			"parameters:\r\n\ta: 1\r\n\r\nservices:\r\n\t- One\r\n",
			"parameters:\r\n\ta: 2\r\n\r\nservices:\r\n\t- One\r\n",
			true,
		];
	}

	public function testTheClassesOfTheExtensionsAreHashedWithTheirPackages(): void
	{
		$inputs = $this->inputs([], ['phpstan.exprHandler' => [new SaltedExtension()], 'other' => [$this]]);

		self::assertSame(
			['files' => [__DIR__ . '/Salted/SaltedExtension.php' => sha1_file(
				__DIR__ . '/Salted/SaltedExtension.php',
			)], 'packages' => []],
			$inputs->extensions(),
		);
		self::assertSame(
			[SaltedExtension::class, self::class],
			$inputs->classesTagged(['phpstan.exprHandler', 'other']),
		);
		self::assertSame(['phpunit/phpunit'], array_keys($inputs->classFiles([TestCase::class])['packages']));
	}

	/**
	 * @param array<string, mixed> $parameters
	 * @param array<string, list<object>> $services by tag
	 */
	private function inputs(array $parameters, array $services = []): InferenceInputs
	{
		$container = $this->createStub(Container::class);
		$container->method('getParameters')->willReturn($parameters);
		$container->method('getParameter')->willReturnCallback(static fn (string $name) => $parameters[$name] ?? null);
		$container->method('getServicesByTag')->willReturnCallback(
			static fn (string $tag): array => $services[$tag] ?? [],
		);

		return new InferenceInputs($container);
	}

	private function write(string $name, string $contents): string
	{
		$file = $this->directory . '/' . $name;
		FileSystem::write($file, $contents);

		return $file;
	}

}
