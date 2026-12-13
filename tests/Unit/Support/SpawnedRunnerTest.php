<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Support;

use OriPhpstan\Trace\Hierarchy\ClassHierarchy;
use OriPhpstan\Trace\Support\SpawnedContainer;
use OriPhpstan\Trace\Support\SpawnedRunner;
use PHPStan\Process\CpuCoreCounter;
use PHPStan\Testing\PHPStanTestCase;
use Tests\OriPhpstan\Trace\Toolkit\FileSystem;
use Tests\OriPhpstan\Trace\Unit\Support\Spawned\EchoJob;
use function array_keys;
use function array_map;
use function array_search;
use function array_slice;
use function array_unique;
use function array_values;
use function dirname;
use function file_put_contents;
use function getenv;
use function getmypid;
use function ini_get;
use function is_dir;
use function mkdir;
use function range;
use function scandir;
use function sys_get_temp_dir;
use function uniqid;

final class SpawnedRunnerTest extends PHPStanTestCase
{

	private string $directory;

	/** @var list<string> */
	private array $notices = [];

	protected function setUp(): void
	{
		parent::setUp();
		$this->directory = sys_get_temp_dir() . '/spawned-runner-' . getmypid() . '-' . uniqid();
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

	private function runner(int $workers): SpawnedRunner
	{
		$runner = new SpawnedRunner($workers, 'auto', self::cores(), $this->directory . '/workers', 'test', [
			dirname(__DIR__, 3) . '/' . self::vendorDirectory() . '/bin/phpstan',
			'analyse',
			'-c',
			$this->config(),
		], self::spawnedContainer());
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
