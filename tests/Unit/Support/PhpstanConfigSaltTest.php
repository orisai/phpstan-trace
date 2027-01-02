<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Support;

use OriPhpstan\Trace\Support\InferenceInputs;
use OriPhpstan\Trace\Support\PhpstanConfigSalt;
use OriPhpstan\Trace\Support\RuntimeOnlySymbols;
use OriPhpstan\Trace\Support\TokenFactsStore;
use PHPStan\DependencyInjection\Container;
use PHPStan\Php\PhpVersion;
use PHPStan\Reflection\BetterReflection\SourceStubber\ExtensionVersionProvider;
use PHPStan\Testing\PHPStanTestCase;
use Tests\OriPhpstan\Trace\Toolkit\FileSystem;
use Tests\OriPhpstan\Trace\Toolkit\TempDirectory;
use Tests\OriPhpstan\Trace\Unit\Support\Salted\SaltedExtension;
use function dirname;
use function function_exists;

/** A parameter parametersNotInvalidatingCache names, at any depth, is no part of the salt; any other one is. */
final class PhpstanConfigSaltTest extends PHPStanTestCase
{

	public function testParametersNotInvalidatingTheCacheAreLeftOutAtAnyDepth(): void
	{
		$base = $this->salt(['custom' => ['editor' => 'a', 'level' => 1], 'top' => 'x']);

		self::assertSame($base, $this->salt(['custom' => ['editor' => 'b', 'level' => 1], 'top' => 'x']));
		self::assertSame($base, $this->salt(['custom' => ['editor' => 'a', 'level' => 1], 'top' => 'y']));
		self::assertNotSame($base, $this->salt(['custom' => ['editor' => 'a', 'level' => 2], 'top' => 'x']));
	}

	public function testTheProjectTypeIsPartOfTheSalt(): void
	{
		$notInvalidating = self::getContainer()->getParameter('parametersNotInvalidatingCache');
		self::assertIsArray($notInvalidating);
		self::assertNotContains(['parameters', 'projectType'], $notInvalidating);
		self::assertNotSame($this->salt(['projectType' => 'open']), $this->salt(['projectType' => 'closed']));
	}

	public function testARespelledSetOfPathsIsTheSameConfiguration(): void
	{
		$base = $this->salt([
			'paths' => [__DIR__, dirname(__DIR__)],
			'orisai' => ['trace' => ['testPaths' => [__DIR__]]],
		]);

		self::assertSame($base, $this->salt([
			'paths' => [__DIR__ . '/..', __DIR__, __DIR__],
			'orisai' => ['trace' => ['testPaths' => [__DIR__, __DIR__ . '/']]],
		]));
		self::assertNotSame($base, $this->salt([
			'paths' => [__DIR__],
			'orisai' => ['trace' => ['testPaths' => [__DIR__]]],
		]));
		self::assertNotSame($base, $this->salt([
			'paths' => [__DIR__, dirname(__DIR__)],
			'orisai' => ['trace' => ['testPaths' => [dirname(__DIR__)]]],
		]));
	}

	public function testAdditionalTestPathsAreASetOfPathsOfTheConfiguration(): void
	{
		$salt = fn (array $paths): string => $this->salt(['orisai' => ['trace' => ['additionalTestPaths' => $paths]]]);

		self::assertSame($salt([__DIR__, dirname(__DIR__)]), $salt([dirname(__DIR__), __DIR__ . '/']));
		self::assertNotSame($salt([]), $salt([__DIR__]));
	}

	public function testPathsOfTheCommandLineAreTheSameConfigurationAsPathsOfTheConfiguration(): void
	{
		$configured = $this->salt(['analysedPaths' => [__DIR__], 'paths' => [__DIR__]]);

		self::assertSame($configured, $this->salt(['analysedPaths' => [__DIR__], 'paths' => []]));
		self::assertSame($configured, $this->salt(['analysedPaths' => [__FILE__], 'paths' => [__DIR__]]));
		self::assertNotSame(
			$configured,
			$this->salt(['analysedPaths' => [dirname(__DIR__)], 'paths' => [__DIR__]]),
		);
	}

	public function testASymbolMissingFromTheStubsCountsOnlyWhereThePathsOfTheProjectMentionIt(): void
	{
		$dir = TempDirectory::path('phpstan-config-salt');
		FileSystem::write(
			$dir . '/src/Profiled.php',
			"<?php\nnamespace App;\nfinal class Profiled { public function stop(): void { spx_profiler_stop(); } }\n",
		);
		FileSystem::write($dir . '/src/Plain.php', "<?php\nnamespace App;\nfinal class Plain {}\n");

		try {
			$without = $this->salt([], [$dir . '/src'], []);

			self::assertSame(
				$without,
				$this->salt([], [$dir . '/src'], ['excimer_set_timeout']),
				'an unmentioned symbol',
			);
			self::assertNotSame(
				$without,
				$this->salt([], [$dir . '/src'], ['spx_profiler_stop']),
				'a mentioned function',
			);

			FileSystem::write(
				$dir . '/src/Plain.php',
				"<?php\nnamespace App;\nfinal class Plain extends \\Dom\\Unstubbed {}\n",
			);
			self::assertNotSame(
				$this->salt([], [$dir . '/src'], ['excimer_set_timeout']),
				$this->salt([], [$dir . '/src'], ['excimer_set_timeout', 'dom\\unstubbed']),
				'a mentioned namespaced class',
			);
		} finally {
			FileSystem::delete($dir);
		}
	}

	public function testTheFilesReadForTheSaltAreReadByNoOtherProcess(): void
	{
		$dir = TempDirectory::path('phpstan-config-salt');
		FileSystem::write($dir . '/src/Plain.php', "<?php\nnamespace App;\nfinal class Plain {}\n");

		try {
			$first = new TokenFactsStore($dir . '/store');
			$salt = $this->salt([], [$dir . '/src'], ['excimer_set_timeout'], [], [], $first);
			self::assertSame(1, $first->tokenisedFiles());

			// The process keeping them still runs.
			$worker = new TokenFactsStore($dir . '/store');
			self::assertSame($salt, $this->salt([], [$dir . '/src'], ['excimer_set_timeout'], [], [], $worker));
			self::assertSame(0, $worker->tokenisedFiles());
		} finally {
			FileSystem::delete($dir);
		}
	}

	public function testAnExtensionOfEveryKindTheInferenceAsksIsPartOfTheSalt(): void
	{
		$base = $this->salt([]);
		foreach (InferenceInputs::EXTENSION_TAGS as $tag) {
			self::assertNotSame($base, $this->salt([], [], [], [$tag => [new SaltedExtension()]]), $tag);
		}
	}

	public function testTheServicesOfAConfigurationFileArePartOfTheSaltAndItsParametersAreNot(): void
	{
		$dir = TempDirectory::path('phpstan-config-salt-files');
		$write = function (string $contents) use ($dir): string {
			FileSystem::write($dir . '/project.neon', $contents);

			return $this->salt([], [], [], [], [$dir . '/project.neon']);
		};

		try {
			$base = $this->salt([]);
			self::assertSame($base, $write("parameters:\n\tignoreErrors:\n\t\t- '#^One$#'\n"));
			$one = $write("services:\n\t-\n\t\tclass: Extension\n\t\targuments: [one]\n");
			self::assertNotSame($base, $one);
			self::assertNotSame($one, $write("services:\n\t-\n\t\tclass: Extension\n\t\targuments: [two]\n"));
		} finally {
			FileSystem::delete($dir);
		}
	}

	public function testTheRunningPhpLacksStubsOnlyForFewSymbols(): void
	{
		$names = (new RuntimeOnlySymbols())->names();

		self::assertNotContains('strlen', $names);
		self::assertNotContains('arrayaccess', $names);
		self::assertNotContains('php_eol', $names);
		if (function_exists('spx_profiler_stop')) {
			self::assertContains('spx_profiler_stop', $names);
		}
	}

	/**
	 * @param array<string, mixed> $parameters
	 * @param list<string> $paths
	 * @param list<string> $runtimeOnlySymbols
	 * @param array<string, list<object>> $services by tag
	 * @param list<string> $configFiles
	 */
	private function salt(
		array $parameters,
		array $paths = [],
		array $runtimeOnlySymbols = [],
		array $services = [],
		array $configFiles = [],
		?TokenFactsStore $tokenFacts = null
	): string
	{
		$parameters['parametersNotInvalidatingCache'] = [['parameters', 'custom', 'editor'], ['parameters', 'top']];
		$container = $this->createStub(Container::class);
		$container->method('getParameters')->willReturn($parameters);
		$container->method('getParameter')->willReturnCallback(
			static fn (string $name) => $parameters[$name]
				?? ['paths' => $paths, 'allConfigFiles' => $configFiles][$name] ?? [],
		);
		$container->method('getServicesByTag')->willReturnCallback(
			static fn (string $tag): array => $services[$tag] ?? [],
		);
		$container->method('getByType')->willReturnMap([
			[PhpVersion::class, self::getContainer()->getByType(PhpVersion::class)],
			// @phpstan-ignore phpstanApi.classConstant, phpstanApi.classConstant (the salt reads it)
			[ExtensionVersionProvider::class, self::getContainer()->getByType(ExtensionVersionProvider::class)],
		]);

		return (new PhpstanConfigSalt(
			$container,
			[],
			[],
			$tokenFacts ?? new TokenFactsStore(),
			new RuntimeOnlySymbols($runtimeOnlySymbols),
		))->get();
	}

}
