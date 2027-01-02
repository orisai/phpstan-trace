<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Support;

use OriPhpstan\Trace\Hierarchy\ClassHierarchy;
use OriPhpstan\Trace\Support\ProcessTimeout;
use OriPhpstan\Trace\Support\SpawnedContainer;
use OriPhpstan\Trace\Support\SpawnedRunner;
use OriPhpstan\Trace\Support\WorkerTimedOut;
use PHPStan\Process\CpuCoreCounter;
use PHPStan\Testing\PHPStanTestCase;
use Tests\OriPhpstan\Trace\Toolkit\FileSystem;
use Tests\OriPhpstan\Trace\Toolkit\TempDirectory;
use Tests\OriPhpstan\Trace\Unit\Support\Spawned\EchoJob;
use function array_keys;
use function array_map;
use function array_search;
use function array_slice;
use function array_unique;
use function array_values;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function getenv;
use function getmypid;
use function ini_get;
use function is_dir;
use function mkdir;
use function posix_kill;
use function proc_close;
use function proc_open;
use function range;
use function scandir;
use function stream_get_contents;
use const PHP_BINARY;

/**
 * @group windows
 */
final class SpawnedRunnerTest extends PHPStanTestCase
{

	private const DisabledProcess = <<<'PHP'
<?php
[, $autoload, $directory] = $argv;
require $autoload;
$new = static fn (string $class): object => (new ReflectionClass($class))->newInstanceWithoutConstructor();
echo (new \OriPhpstan\Trace\Support\SpawnedRunner(
	4,
	'auto',
	$new(\PHPStan\Process\CpuCoreCounter::class),
	$directory,
	'test',
	[__FILE__],
	$new(\OriPhpstan\Trace\Support\SpawnedContainer::class),
))->getWorkers();
PHP;

	private string $directory;

	/** @var list<string> */
	private array $notices = [];

	protected function setUp(): void
	{
		parent::setUp();
		$this->directory = TempDirectory::path('spawned-runner');
		mkdir($this->directory . '/tmp', 0777, true);
		file_put_contents(
			$this->config(),
			"includes:\n\t- " . __DIR__ . "/Spawned/spawned-runner.neon\n\nparameters:\n\ttmpDir: " . $this->directory . "/tmp\n",
		);
	}

	protected function tearDown(): void
	{
		FileSystem::delete($this->directory);
		parent::tearDown();
	}

	/**
	 * @return list<string>
	 */
	public static function getAdditionalConfigFiles(): array
	{
		return [__DIR__ . '/Spawned/spawned-runner.neon'];
	}

	public function testSubprocessesBootTheContainerOfThisProcessAndAnswerInTheOrderOfTheJobs(): void
	{
		$runner = $this->runner(3);
		$jobs = self::jobs('job', 10);

		/** @var array<string, array{string, int, string, string, int}> $results */
		$results = $runner->run($jobs, $this->job(), 3);

		self::assertSame($jobs, array_keys($results));
		$pids = [];
		foreach ($results as $job => [$echoed, $pid, $tmpDir, $memoryLimit, $workers]) {
			self::assertSame($job, $echoed);
			// The diagnose command builds the container of the configuration its options name, which is not this
			// process's: the subprocess builds this one.
			self::assertSame(self::getContainer()->getParameter('tmpDir'), $tmpDir, 'the container of this process');
			self::assertSame(ini_get('memory_limit'), $memoryLimit);
			self::assertSame(1, $workers, 'a subprocess spawns none');
			$pids[$pid] = true;
		}

		self::assertCount(3, $pids);
		self::assertNotContains(getmypid(), array_keys($pids));
		self::assertSame(3, $runner->getSpawns());
		self::assertSame(0, $runner->getRedone());
		self::assertSame([], $runner->getWorkerFailures());
		self::assertSame(['.', '..'], scandir($this->directory . '/workers'), 'no file of a share is left');
	}

	public function testTheJobsOfASubprocessThatDiesOrFailsRunInThisProcess(): void
	{
		$runner = $this->runner(2);
		$jobs = ['exit', 'throw', 'job-1', 'job-2'];

		/** @var array<string, array{string, int, string, string, int}> $results */
		$results = $runner->run($jobs, $this->job(), 2);

		self::assertSame($jobs, array_keys($results));
		self::assertSame([getmypid()], array_values(array_unique(array_map(
			static fn (array $result): int => $result[1],
			$results,
		))), 'every job of both shares ran here');
		self::assertSame(4, $runner->getRedone());
		self::assertCount(2, $runner->getWorkerFailures());
		self::assertStringContainsString('exited with status 3 without a result', $runner->getWorkerFailures()[0]);
		self::assertStringContainsString('RuntimeException: a failing job', $runner->getWorkerFailures()[1]);
		self::assertCount(1, $this->notices);
		self::assertStringContainsString('the main process redid the 4 job(s)', $this->notices[0]);
	}

	/**
	 * @requires extension posix
	 */
	public function testTheJobsOfAKilledSubprocessRunInThisProcess(): void
	{
		$runner = $this->runner(2);
		$jobs = ['kill', 'job-1', 'job-2', 'job-3'];

		/** @var array<string, array{string, int, string, string, int}> $results */
		$results = $runner->run($jobs, $this->job(), 2);

		self::assertSame($jobs, array_keys($results));
		self::assertSame(getmypid(), $results['kill'][1]);
		self::assertSame(getmypid(), $results['job-2'][1]);
		self::assertSame(2, $runner->getRedone());
		self::assertSame(['worker 1 was killed by signal 9 without a result'], $runner->getWorkerFailures());
		self::assertSame(
			['test: a spawned worker failed (worker 1 was killed by signal 9 without a result);'
				. ' the main process redid the 2 job(s) left without a result.'
				. ' A worker killed by signal 9 usually means the machine ran out of memory;'
				. " a lower parallel.maximumNumberOfProcesses of PHPStan needs less.\n"],
			$this->notices,
		);
	}

	/**
	 * @requires extension posix
	 */
	public function testASubprocessStuckInAJobEndsTheRun(): void
	{
		$runner = $this->runner(2, new ProcessTimeout(10.0));
		$pidFile = $this->directory . '/hanging';

		try {
			$runner->run(['job-1', 'hang:' . $pidFile, 'job-2', 'job-3'], $this->job(), 2);
			self::fail('The run of a stuck worker ends with an error.');
		} catch (WorkerTimedOut $e) {
			self::assertSame(
				'test: a spawned worker did not finish the job "hang:' . $pidFile . '" within 10.0 seconds.'
					. ' Try making it longer with PHPStan\'s parallel.processTimeout setting.',
				$e->getMessage(),
			);
		}

		self::assertSame(2, $runner->getSpawns());
		self::assertSame(0, $runner->getRedone());
		self::assertSame([], $this->notices);
		self::assertSame(['.', '..'], scandir($this->directory . '/workers'), 'no file of a share is left');
		$pid = (int) file_get_contents($pidFile);
		self::assertFalse(posix_kill($pid, 0), 'no subprocess is left');
	}

	public function testASubprocessStuckBeforeItsFirstJobEndsTheRun(): void
	{
		$runner = $this->runner(2, new ProcessTimeout(0.05));

		$this->expectException(WorkerTimedOut::class);
		$this->expectExceptionMessage('test: a spawned worker did not start its first job within 0.1 seconds.');

		$runner->run(self::jobs('job', 4), $this->job(), 2);
	}

	public function testTheMainProcessWorksMeanwhileAndAloneBelowTwoWorkers(): void
	{
		$runner = $this->runner(4);
		$meanwhile = 0;
		$count = static function () use (&$meanwhile): void {
			$meanwhile++;
		};

		$runner->run(self::jobs('job', 4), $this->job(), 2, $count);
		/** @var array<string, array{string, int, string, string, int}> $results */
		$results = $runner->run(self::jobs('job', 4), $this->job(), 1, $count);

		self::assertSame(2, $meanwhile);
		self::assertSame(2, $runner->getSpawns());
		self::assertSame([getmypid()], array_values(array_unique(array_map(
			static fn (array $result): int => $result[1],
			$results,
		))));
	}

	public function testNothingIsSpawnedOutsideAPhpstanCommand(): void
	{
		$runner = new SpawnedRunner(
			4,
			'auto',
			self::cores(),
			$this->directory . '/workers',
			'test',
			null,
			self::spawnedContainer(),
		);
		self::assertSame(1, $runner->getWorkers());
		$runner->run(self::jobs('job', 4), $this->job(), 4);
		self::assertSame(0, $runner->getSpawns());

		self::assertSame(
			1,
			SpawnedRunner::create(
				4,
				'auto',
				self::cores(),
				$this->directory,
				'test',
				self::getContainer(),
			)->getWorkers(),
		);
		self::assertSame(4, $this->runner(4)->getWorkers());
		self::assertNull(SpawnedRunner::share());
	}

	/**
	 * @dataProvider provideNeededFunctions
	 */
	public function testNothingIsSpawnedWithoutAFunctionTheRunnerNeeds(string $function): void
	{
		$script = $this->directory . '/disabled.php';
		file_put_contents($script, self::DisabledProcess);

		$process = proc_open(
			[
				PHP_BINARY,
				'-d',
				'disable_functions=' . $function,
				$script,
				dirname(__DIR__, 2) . '/bootstrap.php',
				$this->directory . '/workers',
			],
			[1 => ['pipe', 'w']],
			$pipes,
		);
		self::assertNotFalse($process);
		$output = stream_get_contents($pipes[1]);
		self::assertSame(0, proc_close($process));

		self::assertSame($function === 'getmyuid' ? '4' : '1', $output);
	}

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function provideNeededFunctions(): iterable
	{
		yield 'one it does not need' => ['getmyuid'];
		yield 'proc_open' => ['proc_open'];
		yield 'proc_close' => ['proc_close'];
		yield 'proc_get_status' => ['proc_get_status'];
		yield 'proc_terminate' => ['proc_terminate'];
	}

	public function testWorkersAreWorthSpawningForEnoughJobsOnly(): void
	{
		$runner = $this->runner(8);

		self::assertSame(1, $runner->workersFor(127, 64));
		self::assertSame(2, $runner->workersFor(128, 64));
		self::assertSame(8, $runner->workersFor(5_000, 64));
		self::assertSame(1, $this->runner(1)->workersFor(5_000, 64));
	}

	public function testASubprocessGetsTheOptionsItsContainerDependsOn(): void
	{
		$runner = new SpawnedRunner(2, 'auto', self::cores(), $this->directory, 'test', [
			'bin/phpstan',
			'--ansi',
			'analyse',
			'-c',
			'phpstan.neon',
			'-l8',
			'--autoload-file=autoload.php',
			'--error-format',
			'raw',
			'--memory-limit=2G',
			'--',
			'-csrc',
		], self::spawnedContainer());

		$command = $runner->subprocessCommand(1, '/the share.jobs', '1:/the snapshot.ser');
		$script = array_search('bin/phpstan', $command, true);
		self::assertIsInt($script);
		self::assertSame(
			['bin/phpstan', 'diagnose', '--configuration=phpstan.neon', '--level=8', '--autoload-file=autoload.php'],
			array_slice($command, $script),
		);
		self::assertContains('memory_limit=' . ini_get('memory_limit'), $command);
		self::assertContains('phpstan.restarted=1', $command, 'the subprocess does not restart itself');
		self::assertContains(SpawnedRunner::SHARE . "='/the share.jobs'", $command);
		self::assertContains(ClassHierarchy::SETTING . "='1:/the snapshot.ser'", $command);
	}

	private function runner(int $workers, ?ProcessTimeout $timeout = null): SpawnedRunner
	{
		$runner = new SpawnedRunner($workers, 'auto', self::cores(), $this->directory . '/workers', 'test', [
			dirname(__DIR__, 3) . '/' . self::vendorDirectory() . '/bin/phpstan',
			'analyse',
			'-c',
			$this->config(),
		], self::spawnedContainer(), null, $timeout);
		$runner->notifyWith(function (string $message): void {
			$this->notices[] = $message;
		});

		return $runner;
	}

	private function job(): EchoJob
	{
		return new EchoJob($this->directory . '/tmp', $this->runner(1));
	}

	private static function spawnedContainer(): SpawnedContainer
	{
		return SpawnedContainer::of(self::getContainer());
	}

	private function config(): string
	{
		return $this->directory . '/phpstan.neon';
	}

	private static function vendorDirectory(): string
	{
		$vendorDirectory = getenv('COMPOSER_VENDOR_DIR');

		return $vendorDirectory === false || $vendorDirectory === '' || !is_dir(
			dirname(__DIR__, 3) . '/' . $vendorDirectory,
		)
			? 'vendor'
			: $vendorDirectory;
	}

	/**
	 * @return list<string>
	 */
	private static function jobs(string $prefix, int $count): array
	{
		$jobs = [];
		foreach (range(1, $count) as $index) {
			$jobs[] = $prefix . '-' . $index;
		}

		return $jobs;
	}

	private static function cores(): CpuCoreCounter
	{
		return self::getContainer()->getByType(CpuCoreCounter::class); // @phpstan-ignore phpstanApi.classConstant
	}

}
