<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Support;

use OriPhpstan\Trace\Support\ProcessTimeout;
use PHPUnit\Framework\TestCase;
use Tests\OriPhpstan\Trace\Toolkit\FileSystem;
use Tests\OriPhpstan\Trace\Toolkit\TempDirectory;
use Tests\OriPhpstan\Trace\Unit\Support\Spawned\ContainerJob;
use Tests\OriPhpstan\Trace\Unit\Support\Spawned\SpawningMetaExtension;
use function fclose;
use function file_get_contents;
use function getenv;
use function glob;
use function implode;
use function is_dir;
use function is_file;
use function is_resource;
use function json_decode;
use function json_encode;
use function preg_replace;
use function proc_close;
use function proc_open;
use function putenv;
use function realpath;
use function stream_get_contents;
use function uniqid;
use const PHP_BINARY;

/**
 * A run of PHPStan where PHP cannot fork spawns the same subprocesses whatever its command line names: each job runs
 * once, in a subprocess, with the main process's container compiled once, and answers as the main process alone does.
 *
 * @phpstan-type Result array{
 *     job: string,
 *     pid: int,
 *     spawned: bool,
 *     workers: int,
 *     parameters: array<string, mixed>,
 *     firstParty: list<string>,
 *     hierarchy: array{files: int, snapshot: bool},
 *     memoryLimit: string,
 *     autoloaded: bool,
 * }
 * @phpstan-type Run array{
 *     pid: int,
 *     main: Result,
 *     results: array<string, Result>,
 *     spawns: int,
 *     redone: int,
 *     failures: list<string>,
 *     containers: list<string>,
 * }
 */
final class SpawnedRunnerCommandLineTest extends TestCase
{

	private const Root = __DIR__ . '/../../..';

	private string $directory;

	protected function setUp(): void
	{
		$this->directory = TempDirectory::inProject('spawned-command-line');
		FileSystem::createDir($this->directory);
		$this->directory = (string) realpath($this->directory);
		FileSystem::write($this->directory . '/src/A.php', "<?php\n\nclass A\n{\n\n}\n");
		FileSystem::write($this->directory . '/src/B.php', "<?php\n\nclass B extends A\n{\n\n}\n");
		FileSystem::write($this->directory . '/other/Outside.php', "<?php\n\nclass Outside extends A\n{\n\n}\n");
		FileSystem::write(
			$this->directory . '/editor/A.php',
			"<?php\n\nclass A\n{\n\n\tpublic function edited(): void\n\t{\n\t}\n\n}\n",
		);
		FileSystem::write(
			$this->directory . '/autoload.php',
			"<?php\n\ndefine('ORISAI_TRACE_SPAWNED_AUTOLOAD_FILE', true);\n",
		);
		FileSystem::createDir($this->directory . '/sub');
	}

	protected function tearDown(): void
	{
		FileSystem::delete($this->directory);
	}

	/**
	 * @return iterable<string, array{list<string>, string, bool, int}>
	 */
	public static function provideCommandLines(): iterable
	{
		yield 'paths of the configuration' => [['-c', 'phpstan.neon'], '', true, 1];
		yield 'a directory of the command line, relative to another working directory' => [
			['-c', '../phpstan.neon', '../src'],
			'sub',
			true,
			1,
		];

		yield 'a single file of the configured paths' => [['-c', 'phpstan.neon', 'src/A.php'], '', true, 1];
		yield 'a file outside the configured paths' => [['-c', 'phpstan.neon', 'other/Outside.php'], '', true, 1];
		yield 'a configuration without paths' => [['-c', 'phpstan.neon', 'src', 'other'], '', false, 1];
		yield 'the configuration of the working directory' => [['src/A.php'], '', true, 1];
		yield 'the options a container depends on' => [
			['-c', 'phpstan.neon', '-l', '1', '--autoload-file=autoload.php', '--memory-limit=1234M', '--xdebug', 'src'],
			'',
			true,
			1,
		];

		yield 'editor mode' => [
			['-c', 'phpstan.neon', '--tmp-file', 'editor/A.php', '--instead-of', 'src/A.php', 'src'],
			'',
			true,
			1,
		];

		// The diagnose command of a subprocess builds the container without the baseline, which it then builds again.
		yield 'a baseline generated' => [
			['-c', 'phpstan.neon', '--generate-baseline=baseline.neon', '--allow-empty-baseline', 'src/A.php'],
			'',
			true,
			2,
		];
	}

	/**
	 * @param list<string> $arguments
	 *
	 * @dataProvider provideCommandLines
	 */
	public function testEachJobRunsOnceInASubprocessWithTheContainerOfTheMainProcess(
		array $arguments,
		string $workingDirectory,
		bool $configuredPaths,
		int $containers
	): void
	{
		$alone = $this->analyse($arguments, $workingDirectory, $configuredPaths, 1);
		$run = $this->analyse($arguments, $workingDirectory, $configuredPaths, null);
		$dump = (string) json_encode($run);

		self::assertSame(2, $run['spawns'], $dump);
		self::assertSame(0, $run['redone'], $dump);
		self::assertSame([], $run['failures'], $dump);
		self::assertFalse($run['main']['spawned'], $dump);
		self::assertFalse($run['main']['hierarchy']['snapshot'], $dump);
		$pids = [];
		foreach ($run['results'] as $job => $result) {
			self::assertSame($job, $result['job'], $dump);
			self::assertTrue($result['spawned'], $dump);
			self::assertNotSame($run['pid'], $result['pid'], $dump);
			self::assertSame(1, $result['workers'], 'a subprocess spawns none');
			self::assertSame($run['main']['parameters'], $result['parameters'], $dump);
			self::assertSame($run['main']['firstParty'], $result['firstParty'], $dump);
			self::assertSame($run['main']['memoryLimit'], $result['memoryLimit'], $dump);
			self::assertSame($run['main']['autoloaded'], $result['autoloaded'], $dump);
			self::assertSame(
				['files' => $run['main']['hierarchy']['files'], 'snapshot' => true],
				$result['hierarchy'],
				$dump,
			);
			$pids[$result['pid']] = true;
		}

		self::assertCount(2, $pids, $dump);
		self::assertSame(0, $alone['spawns'], (string) json_encode($alone));
		self::assertSame(self::answers($alone), self::answers($run));
		self::assertSame($alone['main']['parameters'], $run['main']['parameters']);
		self::assertCount($containers, $run['containers'], 'no subprocess compiles a container of its own');
	}

	/**
	 * @param list<string> $editorMode
	 *
	 * @dataProvider provideModes
	 */
	public function testTheProjectIsTheSameWhicheverWayItsPathsAreGiven(array $editorMode): void
	{
		$arguments = ['-c', 'phpstan.neon', ...$editorMode];
		$configured = $this->analyse($arguments, '', true, null)['main'];
		$given = $this->analyse([...$arguments, 'src'], '', false, null)['main'];

		self::assertSame($this->directory . '/src', $configured['firstParty'][0]);
		self::assertSame($configured['firstParty'], $given['firstParty']);
		self::assertSame($configured['hierarchy'], $given['hierarchy']);
	}

	/**
	 * @return iterable<string, array{list<string>}>
	 */
	public static function provideModes(): iterable
	{
		yield 'analysis' => [[]];
		yield 'editor mode' => [['--tmp-file', 'editor/A.php', '--instead-of', 'src/A.php']];
	}

	public function testTheJobsOfASubprocessWhoseContainerDiffersRunInTheMainProcess(): void
	{
		// The configuration file changes after the main process built its container: the one the subprocesses build is
		// not the main process's.
		$run = $this->analyse(['-c', 'phpstan.neon', 'src'], '', true, null, true);
		$dump = (string) json_encode($run);

		self::assertSame(2, $run['spawns'], $dump);
		self::assertSame(4, $run['redone'], $dump);
		self::assertCount(2, $run['failures'], $dump);
		self::assertStringContainsString('differs from the container of the main process', $run['failures'][0], $dump);
		foreach ($run['results'] as $result) {
			self::assertFalse($result['spawned'], $dump);
			self::assertSame($run['pid'], $result['pid'], $dump);
		}
	}

	public function testAStuckSubprocessFailsTheAnalysisWithTheSettingThatRaisesTheTimeout(): void
	{
		// Less than a subprocess takes to boot, which PHPStan's setting does not allow.
		$timeout = 0.05;
		$log = $this->directory . '/log.json';
		FileSystem::write(
			$this->directory . '/phpstan.neon',
			$this->config($this->directory . '/tmp-timeout', $log, true, null, 'A', null, $timeout),
		);

		[$exitCode, $output] = $this->phpstan(['-c', 'phpstan.neon'], '');

		self::assertSame(1, $exitCode, $output);
		$words = (string) preg_replace('~\s+~', ' ', $output);
		self::assertStringContainsString(
			'orisai/phpstan-trace: a spawned worker did not start its first job within 0.1 seconds.',
			$words,
		);
		self::assertStringContainsString('parallel.processTimeout', $words);
		self::assertFalse(is_file($log), 'the build did not go on');
	}

	/**
	 * @param Run $run
	 * @return list<array<string, mixed>>
	 */
	private static function answers(array $run): array
	{
		$answers = [];
		foreach ($run['results'] as $result) {
			unset($result['pid'], $result['spawned'], $result['workers'], $result['hierarchy']['snapshot']);
			$answers[] = $result;
		}

		return $answers;
	}

	/**
	 * @param list<string> $arguments
	 * @return Run
	 */
	private function analyse(
		array $arguments,
		string $workingDirectory,
		bool $configuredPaths,
		?int $workers,
		bool $changedConfiguration = false
	): array
	{
		$log = $this->directory . '/log-' . uniqid() . '.json';
		$tmpDir = $this->directory . '/tmp-' . ($workers ?? 'spawned');
		FileSystem::delete($tmpDir);
		$configuration = $this->directory . '/phpstan.neon';
		$replacement = $changedConfiguration ? [$configuration, $this->directory . '/changed.neon'] : null;
		FileSystem::write($configuration, $this->config($tmpDir, $log, $configuredPaths, $workers, 'A', $replacement));
		if ($replacement !== null) {
			FileSystem::write(
				$replacement[1],
				$this->config($tmpDir, $log, $configuredPaths, $workers, 'B', $replacement),
			);
		}

		[, $output] = $this->phpstan($arguments, $workingDirectory);

		self::assertTrue(is_file($log), $output);
		$decoded = json_decode((string) file_get_contents($log), true);
		self::assertIsArray($decoded, $output);
		$containers = glob($tmpDir . '/cache/nette.configurator/Container_*.php');
		$decoded['containers'] = $containers === false ? [] : $containers;

		/** @var Run $decoded */
		return $decoded;
	}

	/**
	 * @param list<string> $arguments
	 * @return array{int, string} the exit code and the output
	 */
	private function phpstan(array $arguments, string $workingDirectory): array
	{
		// An empty variable, which an environment given to proc_open() leaves out.
		putenv('ORISAI_TRACE_TEST_EMPTY=');
		$process = proc_open(
			[
				PHP_BINARY,
				'-d',
				'disable_functions=pcntl_fork',
				self::Root . '/' . self::vendorDirectory() . '/bin/phpstan',
				'analyse',
				'--no-progress',
				'--debug',
				'--error-format=raw',
				...$arguments,
			],
			[1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
			$pipes,
			$this->directory . ($workingDirectory === '' ? '' : '/' . $workingDirectory),
		);
		self::assertTrue(is_resource($process));
		putenv('ORISAI_TRACE_TEST_EMPTY');
		$output = (string) stream_get_contents($pipes[1]);
		$errorOutput = (string) stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		$exitCode = proc_close($process);

		return [$exitCode, $output . $errorOutput];
	}

	/**
	 * @param array{string, string}|null $replacement
	 */
	private function config(
		string $tmpDir,
		string $log,
		bool $configuredPaths,
		?int $workers,
		string $marker,
		?array $replacement,
		?float $timeout = null
	): string
	{
		$lines = [
			'includes:',
			"\t- " . realpath(self::Root) . '/extension.neon',
			'parameters:',
			"\tlevel: 0",
			"\ttmpDir: " . $tmpDir,
			"\treportUnmatchedIgnoredErrors: false",
			"\tignoreErrors: ['#^" . $marker . "$#']",
			"\tparallel:",
			"\t\tmaximumNumberOfProcesses: " . ($workers ?? 2),
		];
		if ($configuredPaths) {
			$lines[] = "\tpaths:";
			$lines[] = "\t\t- " . $this->directory . '/src';
		}

		$lines[] = 'services:';
		if ($timeout !== null) {
			$lines[] = "\torisai.trace.processTimeout: " . ProcessTimeout::class . '(' . $timeout . ')';
		}

		$lines[] = "\ttestContainerJob:";
		$lines[] = "\t\tclass: " . ContainerJob::class;
		$lines[] = "\t\targuments:";
		$lines[] = "\t\t\thierarchy: @orisai.trace.classHierarchy";
		$lines[] = "\t\t\tprojectPaths: @orisai.trace.projectPaths";
		$lines[] = "\t\t\trunner: @orisai.trace.spawnedRunner";
		$lines[] = "\t\tautowired: false";
		$lines[] = "\ttestSpawningMeta:";
		$lines[] = "\t\tclass: " . SpawningMetaExtension::class;
		$lines[] = "\t\targuments:";
		$lines[] = "\t\t\trunner: @orisai.trace.spawnedRunner";
		$lines[] = "\t\t\tjob: @testContainerJob";
		$lines[] = "\t\t\tlog: " . $log;
		if ($replacement !== null) {
			$lines[] = "\t\t\treplacement: [" . $replacement[0] . ', ' . $replacement[1] . ']';
		}

		$lines[] = "\t\ttags: [phpstan.resultCacheMetaExtension]";

		return implode("\n", $lines) . "\n";
	}

	private static function vendorDirectory(): string
	{
		$vendorDirectory = getenv('COMPOSER_VENDOR_DIR');

		return $vendorDirectory === false || $vendorDirectory === '' || !is_dir(self::Root . '/' . $vendorDirectory)
			? 'vendor'
			: $vendorDirectory;
	}

}
