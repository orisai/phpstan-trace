<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Support;

use OriPhpstan\Trace\Support\BuildProcesses;
use OriPhpstan\Trace\Support\ForkedRunner;
use OriPhpstan\Trace\Support\ProcessTimeout;
use OriPhpstan\Trace\Support\WorkerTimedOut;
use PHPStan\Process\CpuCoreCounter;
use PHPStan\Testing\PHPStanTestCase;
use RuntimeException;
use Tests\OriPhpstan\Trace\Toolkit\FileSystem;
use Tests\OriPhpstan\Trace\Toolkit\TempDirectory;
use function array_keys;
use function array_map;
use function array_unique;
use function array_values;
use function count;
use function dirname;
use function explode;
use function file_get_contents;
use function file_put_contents;
use function function_exists;
use function getmypid;
use function glob;
use function in_array;
use function ini_get;
use function is_dir;
use function min;
use function mkdir;
use function posix_kill;
use function preg_quote;
use function preg_replace;
use function proc_close;
use function proc_open;
use function range;
use function scandir;
use function sleep;
use function stream_get_contents;
use function trim;
use function unlink;
use function usleep;
use function var_export;
use const FILE_APPEND;
use const LOCK_EX;
use const PHP_BINARY;
use const SIGKILL;

final class ForkedRunnerTest extends PHPStanTestCase
{

	private const HookedProcess = <<<'PHP'
<?php
[, $autoload, $directory] = $argv;
require $autoload;
$cores = (new ReflectionClass(\PHPStan\Process\CpuCoreCounter::class))->newInstanceWithoutConstructor();
$runner = new \OriPhpstan\Trace\Support\ForkedRunner(3, 'auto', $cores, $directory, 'test');
$runner->run(['job1', 'job2', 'job3', 'job4', 'job5', 'job6'], static fn (string $job): string => $job, 3);
echo getmypid(), ' ', $runner->getForks(), "\n";
PHP;

	private string $directory;

	/** @var list<string> */
	private array $notices = [];

	protected function setUp(): void
	{
		parent::setUp();
		if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
			self::markTestSkipped('Forking needs the pcntl and posix extensions.');
		}

		$this->directory = TempDirectory::path('forked-runner');
	}

	protected function tearDown(): void
	{
		FileSystem::delete($this->directory);
		parent::tearDown();
	}

	public function testResultsComeInTheOrderOfTheJobsFromEveryWorker(): void
	{
		$runner = $this->runner(3);
		$jobs = self::jobs(20);

		$results = $runner->run($jobs, static fn (string $job): array => [$job, (int) getmypid()], 3);

		self::assertSame($jobs, array_keys($results));
		$pids = [];
		foreach ($results as $job => [$echoed, $pid]) {
			self::assertSame($job, $echoed);
			$pids[$pid] = true;
		}

		self::assertNotContains(getmypid(), array_keys($pids));
		self::assertSame(3, $runner->getForks());
		self::assertSame([['workers' => 3, 'jobs' => 20]], $runner->getRounds(), 'no second round without a failure');
		self::assertSame(0, $runner->getRedone());
		self::assertSame([], $runner->getWorkerFailures());
	}

	public function testWorkersLeaveTheSharedOpcacheAlone(): void
	{
		$results = $this->runner(2)->run(
			self::jobs(4),
			static fn (string $job): string => (string) ini_get('opcache.enable'),
			2,
		);

		self::assertSame(['0'], array_values(array_unique($results)));
	}

	public function testAWorkerForksNoWorkersOfItsOwn(): void
	{
		$runner = $this->runner(2);

		$results = $runner->run(self::jobs(4), static fn (string $job): int => $runner->getWorkers(), 2);

		self::assertSame([1, 1, 1, 1], array_values($results));
	}

	public function testTheMainProcessWorksMeanwhileAndAloneBelowTwoWorkers(): void
	{
		$runner = $this->runner(4);
		$meanwhile = 0;

		$runner->run(
			self::jobs(4),
			static fn (string $job): string => $job,
			2,
			static function () use (&$meanwhile): void {
				$meanwhile++;
			},
		);
		$results = $runner->run(
			self::jobs(4),
			static fn (string $job): int => (int) getmypid(),
			1,
			static function () use (&$meanwhile): void {
				$meanwhile++;
			},
		);

		self::assertSame(2, $meanwhile);
		self::assertSame(2, $runner->getForks());
		self::assertSame([getmypid()], array_values(array_unique($results)));
	}

	public function testWorkersAreWorthForkingForEnoughJobsOnly(): void
	{
		$runner = $this->runner(8);

		self::assertSame(1, $runner->workersFor(31, 16));
		self::assertSame(2, $runner->workersFor(32, 16));
		self::assertSame(8, $runner->workersFor(500, 16));
		self::assertSame(1, $this->runner(1)->workersFor(500, 16));
	}

	public function testWorkersDefaultToPhpStansAutomaticProcessCount(): void
	{
		$cores = self::cores()->getNumberOfCpuCores(); // @phpstan-ignore phpstanApi.method

		self::assertSame(
			BuildProcesses::count(null, 'auto', self::cores()),
			(new ForkedRunner(null, 'auto', self::cores(), $this->directory, 'test'))->getWorkers(),
		);
		self::assertSame(
			min($cores, 3),
			(new ForkedRunner(null, 3, self::cores(), $this->directory, 'test'))->getWorkers(),
		);
		self::assertSame(5, (new ForkedRunner(5, 3, self::cores(), $this->directory, 'test'))->getWorkers());
	}

	/**
	 * @return iterable<string, array{callable(string, int, string): void, string, int, int}>
	 */
	public function provideWorkerFaults(): iterable
	{
		yield 'killed by a signal' => [
			static function (string $job, int $worker): void {
				if ($job === 'job1') {
					posix_kill((int) getmypid(), SIGKILL);
				}
			},
			'~^worker \\d+ was killed by signal 9 without a result$~',
			2,
			2,
		];

		yield 'exited' => [
			static function (string $job, int $worker): void {
				if ($job === 'job1') {
					exit(3);
				}
			},
			'~^worker \\d+ exited with status 3 without a result$~',
			2,
			2,
		];

		yield 'thrown' => [
			static function (string $job, int $worker): void {
				if ($job === 'job1') {
					throw new RuntimeException('broken');
				}
			},
			'~^worker \\d+: RuntimeException: broken in ' . preg_quote(__FILE__, '~') . '~',
			1,
			1,
		];

		yield 'truncated result' => [
			static function (string $job, int $worker, string $resultFile): void {
				if ($job === 'job1') {
					file_put_contents($resultFile, 'a:1:{s:7:"results";a:9');
					posix_kill((int) getmypid(), SIGKILL);
				}
			},
			'~^worker \\d+ was killed by signal 9 without a result$~',
			2,
			2,
		];
	}

	/**
	 * @param callable(string, int, string): void $fault
	 *
	 * @dataProvider provideWorkerFaults
	 */
	public function testTheJobsOfAFailedWorkerEndInTheMainProcess(
		callable $fault,
		string $failure,
		int $failures,
		int $rounds
	): void
	{
		$runner = $this->runner(3);
		$runner->injectWorkerFault($fault);
		$jobs = self::jobs(12);

		$results = $runner->run($jobs, static fn (string $job): string => $job . '!', 3);

		self::assertSame($jobs, array_keys($results));
		foreach ($results as $job => $result) {
			self::assertSame($job . '!', $result);
		}

		self::assertSame(1, $runner->getRedone());
		self::assertCount($rounds, $runner->getRounds());
		self::assertCount($failures, $runner->getWorkerFailures());
		foreach ($runner->getWorkerFailures() as $reported) {
			self::assertMatchesRegularExpression($failure, $reported);
		}

		self::assertCount(1, $this->notices);
	}

	public function testTheJobsOfAWorkerThatDiedRunOnceMoreInAQuarterOfTheWorkers(): void
	{
		$runner = $this->runner(8);
		$runner->injectWorkerFault($this->killOnFirstAttempt(['job1', 'job2']));
		$jobs = self::jobs(16);

		$results = $runner->run($jobs, static fn (string $job): string => $job . '!', 8);

		self::assertSame($jobs, array_keys($results));
		self::assertSame([['workers' => 8, 'jobs' => 16], ['workers' => 2, 'jobs' => 2]], $runner->getRounds());
		self::assertSame(10, $runner->getForks());
		self::assertSame(0, $runner->getRedone());
		self::assertCount(2, $runner->getWorkerFailures());
		self::assertSame(
			['test: 2 forked workers failed (worker N was killed by signal 9 without a result;'
				. ' worker N was killed by signal 9 without a result);'
				. ' 2 job(s) ran again in 2 worker(s), the main process redid 0.'
				. ' A worker killed by signal 9 usually means the machine ran out of memory;'
				. " a lower parallel.maximumNumberOfProcesses of PHPStan needs less.\n"],
			self::numbered($this->notices),
		);
	}

	public function testTheSecondRoundForksOneWorkerAtLeast(): void
	{
		$runner = $this->runner(3);
		$runner->injectWorkerFault($this->killOnFirstAttempt(['job1']));

		$runner->run(self::jobs(12), static fn (string $job): string => $job, 3);

		self::assertSame([['workers' => 3, 'jobs' => 12], ['workers' => 1, 'jobs' => 1]], $runner->getRounds());
		self::assertSame(4, $runner->getForks());
		self::assertSame(0, $runner->getRedone());
	}

	public function testAJobKillingEveryWorkerEndsInTheMainProcessAfterTwoAttempts(): void
	{
		$runner = $this->runner(4);
		$log = $this->attempts();
		$runner->injectWorkerFault(static function (string $job) use ($log): void {
			file_put_contents($log, $job . "\n", FILE_APPEND | LOCK_EX);
			if ($job === 'job1') {
				posix_kill((int) getmypid(), SIGKILL);
			}
		});
		$jobs = self::jobs(12);

		$results = $runner->run($jobs, static fn (string $job): int => (int) getmypid(), 4);

		self::assertSame(getmypid(), $results['job1']);
		self::assertSame(2, self::attemptsOf($log, 'job1'));
		self::assertSame([['workers' => 4, 'jobs' => 12], ['workers' => 1, 'jobs' => 1]], $runner->getRounds());
		self::assertSame(1, $runner->getRedone());
		self::assertCount(2, $runner->getWorkerFailures());
	}

	public function testTheJobsOfAWorkerReportingAnErrorGoStraightToTheMainProcess(): void
	{
		$runner = $this->runner(3);
		$log = $this->attempts();
		$runner->injectWorkerFault(static function (string $job) use ($log): void {
			file_put_contents($log, $job . "\n", FILE_APPEND | LOCK_EX);
			if ($job === 'job1') {
				throw new RuntimeException('broken');
			}
		});

		$runner->run(self::jobs(12), static fn (string $job): string => $job, 3);

		self::assertSame(1, self::attemptsOf($log, 'job1'));
		self::assertSame([['workers' => 3, 'jobs' => 12]], $runner->getRounds());
		self::assertSame(1, $runner->getRedone());
		self::assertCount(1, $runner->getWorkerFailures());
		self::assertStringEndsWith("the main process redid the 1 job(s) left without a result.\n", $this->notices[0]);
	}

	public function testTheMainProcessRunsEverythingWhenAllWorkersDie(): void
	{
		$runner = $this->runner(2);
		$runner->injectWorkerFault(static function (): void {
			posix_kill((int) getmypid(), SIGKILL);
		});

		$results = $runner->run(self::jobs(6), static fn (string $job): int => (int) getmypid(), 2);
		$runner->run(self::jobs(6), static fn (string $job): int => (int) getmypid(), 2);

		self::assertSame([getmypid()], array_values(array_unique($results)));
		self::assertSame(
			[
				['workers' => 2, 'jobs' => 6],
				['workers' => 1, 'jobs' => 6],
				['workers' => 2, 'jobs' => 6],
				['workers' => 1, 'jobs' => 6],
			],
			$runner->getRounds(),
		);
		self::assertSame(12, $runner->getRedone());
		self::assertCount(6, $runner->getWorkerFailures());
		self::assertCount(1, $this->notices, 'a failure is reported once per runner');
	}

	public function testAWorkerStuckInAJobEndsTheRun(): void
	{
		$runner = $this->runner(3, 2.0);
		$pids = $this->attempts();
		$runner->injectWorkerFault(static function (string $job) use ($pids): void {
			file_put_contents($pids, getmypid() . "\n", FILE_APPEND | LOCK_EX);
			if ($job === 'job2') {
				sleep(600);
			}
		});

		try {
			$runner->run(
				self::jobs(12),
				static fn (string $job): string => $job,
				3,
				fn () => $this->waitForResults(2),
			);
			self::fail('The run of a stuck worker ends with an error.');
		} catch (WorkerTimedOut $e) {
			self::assertSame(
				'test: a forked worker did not finish the job "job2" within 2.0 seconds.'
					. ' Try making it longer with PHPStan\'s parallel.processTimeout setting.',
				$e->getMessage(),
			);
		}

		self::assertSame([], $this->notices);
		foreach (array_unique(explode("\n", trim((string) file_get_contents($pids)))) as $pid) {
			self::assertFalse(posix_kill((int) $pid, 0), 'no worker is left');
		}

		unlink($pids);
		self::assertSame(['.', '..'], scandir($this->directory), 'no file of the workers is left');
	}

	public function testAWorkerStuckInTheSecondRoundEndsTheRunToo(): void
	{
		$runner = $this->runner(3, 2.0);
		$log = $this->attempts();
		$runner->injectWorkerFault(static function (string $job) use ($log): void {
			if ($job !== 'job1') {
				return;
			}

			$first = self::attemptsOf($log, $job) === 0;
			file_put_contents($log, $job . "\n", FILE_APPEND | LOCK_EX);
			if ($first) {
				posix_kill((int) getmypid(), SIGKILL);
			}

			sleep(600);
		});

		$this->expectException(WorkerTimedOut::class);
		$this->expectExceptionMessage('the job "job1"');

		$runner->run(
			self::jobs(12),
			static fn (string $job): string => $job,
			3,
			fn () => $this->waitForResults(2),
		);
	}

	public function testTheHintAfterAKilledWorkerNamesTheSettingThatGaveTheirNumber(): void
	{
		$runner = new ForkedRunner(null, 2, self::cores(), $this->directory, 'test');
		if ($runner->getWorkers() < 2) {
			self::markTestSkipped('Needs two CPU cores.');
		}

		$runner->notifyWith(function (string $message): void {
			$this->notices[] = $message;
		});
		$runner->injectWorkerFault($this->killOnFirstAttempt(['job1']));

		$runner->run(self::jobs(4), static fn (string $job): string => $job, 2);

		self::assertCount(1, $this->notices);
		self::assertStringEndsWith(
			"usually means the machine ran out of memory; a lower parallel.maximumNumberOfProcesses of PHPStan needs less.\n",
			$this->notices[0],
		);
	}

	public function testEachWorkerCallsTheExitHookOnceBeforeItKillsItself(): void
	{
		mkdir($this->directory);
		$log = $this->directory . '/hook.log';
		$prepend = $this->directory . '/hook.php';
		$script = $this->directory . '/process.php';
		file_put_contents($script, self::HookedProcess);
		file_put_contents($prepend, '<?php function orisai_trace_before_forked_exit(): void { file_put_contents('
			. var_export($log, true) . ', getmypid() . "\\n", FILE_APPEND); }');

		$process = proc_open(
			[
				PHP_BINARY,
				'-d',
				'auto_prepend_file=' . $prepend,
				$script,
				dirname(__DIR__, 2) . '/bootstrap.php',
				$this->directory . '/runner',
			],
			[1 => ['pipe', 'w']],
			$pipes,
		);
		self::assertNotFalse($process);
		$output = (string) stream_get_contents($pipes[1]);
		self::assertSame(0, proc_close($process));

		[$main, $forks] = explode(' ', trim($output));
		$called = explode("\n", trim((string) file_get_contents($log)));
		self::assertSame('3', $forks);
		self::assertCount(3, $called);
		self::assertCount(3, array_unique($called));
		self::assertNotContains($main, $called);
	}

	private function runner(int $workers, ?float $timeout = null): ForkedRunner
	{
		$runner = new ForkedRunner(
			$workers,
			'auto',
			self::cores(),
			$this->directory,
			'test',
			$timeout === null ? null : new ProcessTimeout($timeout),
		);
		$runner->notifyWith(function (string $message): void {
			$this->notices[] = $message;
		});

		return $runner;
	}

	/**
	 * @param list<string> $jobs
	 * @return callable(string): void
	 */
	private function killOnFirstAttempt(array $jobs): callable
	{
		$log = $this->attempts();

		return static function (string $job) use ($jobs, $log): void {
			$first = self::attemptsOf($log, $job) === 0;
			file_put_contents($log, $job . "\n", FILE_APPEND | LOCK_EX);
			if ($first && in_array($job, $jobs, true)) {
				posix_kill((int) getmypid(), SIGKILL);
			}
		};
	}

	/** So a worker slow to start or to end on a loaded machine is not the one that times out. */
	private function waitForResults(int $workers): void
	{
		for ($pause = 0; $pause < 6_000; $pause++) {
			$results = glob($this->directory . '/*.ser');
			if ($results !== false && count($results) === $workers) {
				return;
			}

			usleep(10_000);
		}

		self::fail('The other workers did not end.');
	}

	private function attempts(): string
	{
		if (!is_dir($this->directory)) {
			mkdir($this->directory, 0777, true);
		}

		$log = $this->directory . '/attempts.log';
		file_put_contents($log, '');

		return $log;
	}

	private static function attemptsOf(string $log, string $job): int
	{
		return count(array_keys(explode("\n", (string) file_get_contents($log)), $job, true));
	}

	/**
	 * @param list<string> $notices
	 * @return list<string>
	 */
	private static function numbered(array $notices): array
	{
		return array_map(
			static fn (string $notice): string => (string) preg_replace('~worker \\d+~', 'worker N', $notice),
			$notices,
		);
	}

	private static function cores(): CpuCoreCounter
	{
		return self::getContainer()->getByType(CpuCoreCounter::class); // @phpstan-ignore phpstanApi.classConstant
	}

	/**
	 * @return list<string>
	 */
	private static function jobs(int $count): array
	{
		$jobs = [];
		foreach (range(1, $count) as $index) {
			$jobs[] = 'job' . $index;
		}

		self::assertCount($count, $jobs);

		return $jobs;
	}

}
