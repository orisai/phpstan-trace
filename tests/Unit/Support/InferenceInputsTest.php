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
