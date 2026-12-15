<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Hierarchy;

use OriPhpstan\Trace\Hierarchy\ClassHierarchy;
use PHPUnit\Framework\TestCase;
use Tests\OriPhpstan\Trace\Toolkit\FileSystem;
use Tests\OriPhpstan\Trace\Toolkit\TempDirectory;
use Tests\OriPhpstan\Trace\Unit\Hierarchy\Workers\HierarchyProbeRule;
use Tests\OriPhpstan\Trace\Unit\Hierarchy\Workers\HierarchyStatsMetaExtension;
use function array_search;
use function array_slice;
use function fclose;
use function file;
use function file_get_contents;
use function getenv;
use function glob;
use function implode;
use function is_dir;
use function is_file;
use function is_resource;
use function json_decode;
use function json_encode;
use function proc_close;
use function proc_open;
use function putenv;
use function realpath;
use function serialize;
use function stream_get_contents;
use const FILE_IGNORE_NEW_LINES;
use const PATH_SEPARATOR;
use const PHP_BINARY;

/**
 * PHPStan's workers read their main process's class hierarchy, never one an inherited ini file names.
 *
 * @phpstan-type Stats array{files: int, directories: int, hashed: int, tokenised: int, snapshot: bool, snapshotWritten: bool}
 * @phpstan-type Main array{pid: int, stats: Stats, reference: string|null, scanDirectories: string|false}
 * @phpstan-type Probe array{pid: int, command: string|null, arguments: list<string>, stats: Stats, setting: string|false}
 */
final class WorkerSnapshotSpawnTest extends TestCase
{

	private const Root = __DIR__ . '/../../..';

	private const Classes = 4;

	private string $directory;

	protected function setUp(): void
	{
		$this->directory = TempDirectory::inProject('worker-snapshot');
		FileSystem::createDir($this->directory);
		$this->directory = (string) realpath($this->directory);
		FileSystem::write($this->directory . '/src/A.php', "<?php\n\nclass A\n{\n\n}\n");
		FileSystem::write($this->directory . '/src/B.php', "<?php\n\nclass B extends A\n{\n\n}\n");
		FileSystem::write($this->directory . '/src/C.php', "<?php\n\nclass C extends A\n{\n\n}\n");
		FileSystem::write($this->directory . '/src/D.php', "<?php\n\nclass D extends B\n{\n\n}\n");

		$stale = $this->directory . '/stale.ser';
		FileSystem::write($stale, serialize([
			'declarations' => [],
			'byName' => [],
			'byFile' => [],
			'children' => [],
			'aliases' => [],
			'aliasNames' => [],
			'doubles' => [],
			'unknownDoubles' => [],
			'files' => 999,
		]));
		FileSystem::write(
			$this->directory . '/inherited/orisai-trace-ini-1/orisai-trace.ini',
			ClassHierarchy::WORKER_SETTING . " = '1:" . $stale . "'\n",
		);
	}

	protected function tearDown(): void
	{
		FileSystem::delete($this->directory);
	}

	/**
	 * @return iterable<string, array{bool}>
	 */
	public static function provideWorkers(): iterable
	{
		yield 'forked workers' => [false];
		yield 'spawned workers' => [true];
	}

	/**
	 * @dataProvider provideWorkers
	 */
	public function testTheWorkersReadTheirMainProcessesHierarchyAndASecondRunCompilesNoContainer(bool $spawned): void
	{
		$first = $this->analyse($spawned);
		$containers = $this->containers();
		self::assertCount(1, $containers, 'a worker compiles no container of its own');

		FileSystem::delete($this->directory . '/tmp/resultCache.php');
		$second = $this->analyse($spawned);
		self::assertSame($containers, $this->containers(), 'the second run compiles no container');

		foreach ([$first, $second] as [$main, $probes]) {
			$dump = (string) json_encode([$main, $probes]);
			self::assertFalse($main['stats']['snapshot'], $dump);
			self::assertNotSame(999, $main['stats']['files'], $dump);
			self::assertIsString($main['reference'], $dump);
			self::assertStringStartsWith($main['pid'] . ':', $main['reference'], $dump);
			self::assertIsString($main['scanDirectories'], $dump);
			self::assertStringNotContainsString('/inherited/', $main['scanDirectories'], $dump);

			foreach ($probes as $probe) {
				self::assertNotSame($main['pid'], $probe['pid'], $dump);
				self::assertSame($main['stats']['files'], $probe['stats']['files'], $dump);
				// PHPStan spawns its workers where it cannot fork, also when the PHP binary has pcntl_fork().
				$forked = $probe['command'] !== 'worker';
				self::assertFalse($spawned && $forked, $dump);
				self::assertSame(!$forked, $probe['stats']['snapshot'], $dump);
				if (!$forked) {
					$options = array_slice(
						$probe['arguments'],
						2,
						(int) array_search('--', $probe['arguments'], true) - 2,
					);
					self::assertContains('--port', $options, $dump);
					self::assertContains('--identifier', $options, $dump);
					self::assertSame($main['reference'], $probe['setting'], $dump);
					self::assertSame(0, $probe['stats']['tokenised'], $dump);
				}
			}

			self::assertCount(self::Classes, $probes, $dump);
		}
	}

	public function testWorkersOfASnapshotDirectoryWithThePathSeparatorBuildTheirOwnHierarchy(): void
	{
		[$main, $probes] = $this->analyse(true, $this->directory . '/tmp' . PATH_SEPARATOR . 'run');
		$dump = (string) json_encode([$main, $probes]);
		self::assertStringNotContainsString('orisai-trace-ini-', (string) $main['scanDirectories'], $dump);

		$reads = 0;
		foreach ($probes as $probe) {
			self::assertSame('worker', $probe['command'], $dump);
			// A restart of PHPStan exports the ini it started with, the inherited stale setting included, through PHPRC.
			self::assertContains($probe['setting'], [false, '1:' . $this->directory . '/stale.ser'], $dump);
			self::assertSame($main['stats']['files'], $probe['stats']['files'], $dump);
			$reads += $probe['stats']['snapshot'] ? 1 : 0;
		}

		self::assertCount(self::Classes, $probes, $dump);
		self::assertSame(0, $reads, $dump);
	}

	/**
	 * @return array{Main, list<Probe>}
	 */
	private function analyse(bool $spawned, ?string $tmpDir = null): array
	{
		$mainLog = $this->directory . '/main.json';
		$probeLog = $this->directory . '/probe.jsonl';
		FileSystem::delete($mainLog);
		FileSystem::delete($probeLog);
		FileSystem::write($this->directory . '/phpstan.neon', implode("\n", [
			'includes:',
			"\t- " . realpath(self::Root) . '/extension.neon',
			'parameters:',
			"\tlevel: 0",
			"\ttmpDir: " . ($tmpDir ?? $this->directory . '/tmp'),
			"\tpaths:",
			"\t\t- " . $this->directory . '/src',
			"\tparallel:",
			"\t\tmaximumNumberOfProcesses: 2",
			"\t\tminimumNumberOfJobsPerProcess: 1",
			"\t\tjobSize: 1",
			'services:',
			"\t-",
			"\t\tclass: " . HierarchyProbeRule::class,
			"\t\targuments:",
			"\t\t\thierarchy: @orisai.trace.classHierarchy",
			"\t\t\tlog: " . $probeLog,
			"\t\ttags: [phpstan.rules.rule]",
			"\t-",
			"\t\tclass: " . HierarchyStatsMetaExtension::class,
			"\t\targuments:",
			"\t\t\thierarchy: @orisai.trace.classHierarchy",
			"\t\t\tlog: " . $mainLog,
			"\t\ttags: [phpstan.resultCacheMetaExtension]",
		]) . "\n");

		// The working directory a shell starting the process would name, as the one starting a spawned worker does.
		$workingDirectory = getenv('PWD');
		putenv('PWD=' . $this->directory);
		$scanDirectories = getenv('PHP_INI_SCAN_DIR');
		putenv(
			'PHP_INI_SCAN_DIR=' . ($scanDirectories === false ? '' : $scanDirectories) . PATH_SEPARATOR
			. $this->directory . '/inherited/orisai-trace-ini-1',
		);
		$process = proc_open(
			[
				PHP_BINARY,
				...($spawned ? ['-d', 'disable_functions=pcntl_fork'] : []),
				self::Root . '/' . self::vendorDirectory() . '/bin/phpstan',
				'analyse',
				'--no-progress',
				'--error-format=raw',
				'-c',
				$this->directory . '/phpstan.neon',
			],
			[1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
			$pipes,
			$this->directory,
		);
		putenv($scanDirectories === false ? 'PHP_INI_SCAN_DIR' : 'PHP_INI_SCAN_DIR=' . $scanDirectories);
		putenv($workingDirectory === false ? 'PWD' : 'PWD=' . $workingDirectory);
		self::assertTrue(is_resource($process));
		$output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		proc_close($process);

		self::assertTrue(is_file($mainLog), $output);
		self::assertTrue(is_file($probeLog), $output);
		$main = json_decode((string) file_get_contents($mainLog), true);
		$probes = [];
		foreach ((array) file($probeLog, FILE_IGNORE_NEW_LINES) as $line) {
			$probes[] = json_decode((string) $line, true);
		}

		/** @var array{Main, list<Probe>} $run */
		$run = [$main, $probes];

		return $run;
	}

	/**
	 * @return list<string>
	 */
	private function containers(): array
	{
		$containers = glob($this->directory . '/tmp/cache/nette.configurator/Container_*.php');

		return $containers === false ? [] : $containers;
	}

	private static function vendorDirectory(): string
	{
		$vendorDirectory = getenv('COMPOSER_VENDOR_DIR');

		return $vendorDirectory === false || $vendorDirectory === '' || !is_dir(self::Root . '/' . $vendorDirectory)
			? 'vendor'
			: $vendorDirectory;
	}

}
