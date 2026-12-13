<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

use OriPhpstan\Trace\Hierarchy\ClassHierarchy;
use PHPStan\DependencyInjection\Container;
use PHPStan\Process\CpuCoreCounter;
use PHPStan\Process\ProcessHelper;
use PHPStan\Process\Restart\OpcacheSettings;
use PHPStan\Process\Restart\RestartExtensionRegistry;
use PHPStan\Turbo\TurboExtensionSelector;
use RuntimeException;
use Throwable;
use function array_key_exists;
use function array_map;
use function array_slice;
use function count;
use function defined;
use function explode;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function function_exists;
use function fwrite;
use function get_cfg_var;
use function get_class;
use function getcwd;
use function getenv;
use function getmypid;
use function implode;
use function in_array;
use function ini_get;
use function is_a;
use function is_array;
use function is_dir;
use function is_file;
use function is_resource;
use function is_string;
use function min;
use function mkdir;
use function php_ini_loaded_file;
use function proc_close;
use function proc_open;
use function putenv;
use function rename;
use function serialize;
use function sha1;
use function sprintf;
use function strlen;
use function strncmp;
use function substr;
use function sys_get_temp_dir;
use function trim;
use function unlink;
use function unserialize;
use const PHP_BINARY;
use const PHP_OS_FAMILY;
use const STDERR;

// Runs jobs in subprocesses booting the container of this PHPStan process, where it cannot fork (ForkedRunner): each
// takes its share of the jobs, every n-th of them, and runs it with the job service of that container. A subprocess is
// PHPStan's main script with the diagnose command and the options of this process's command line a container depends
// on, started with the PHP binary and settings PHPStan's own spawned workers get (ProcessHelper::getWorkerCommand()) and
// the environment this process built its container in, and SpawnedJobs runs its jobs. Where
// the container of the diagnose command is not this process's (paths of the command line, a baseline generated, editor
// mode), the subprocess builds this one again (SpawnedContainer). Jobs and results travel through files named by a
// digest of the share; a job of a subprocess that failed is run again in this process. A job's result travels as a
// serialized scalar or array.
final class SpawnedRunner
{

	// Names the file of a subprocess's share, as a setting of its PHP command line (`-d`); no other process has it.
	public const SHARE = 'orisai_trace.spawned_jobs';

	// The options of `analyse` a subprocess's container depends on, which `diagnose` takes too: [long, short].
	private const FORWARDED_OPTIONS = [['configuration', 'c'], ['level', 'l'], ['autoload-file', 'a']];

	private ?int $workers;

	/** @var int|string */
	private $maximumProcesses;

	private CpuCoreCounter $cpuCoreCounter;

	private string $directory;

	private string $label;

	/** @var list<string>|null */
	private ?array $command;

	private SpawnedContainer $container;

	private ?ClassHierarchy $hierarchy;

	private ?int $resolvedWorkers = null;

	private int $spawns = 0;

	/** @var list<string> */
	private array $workerFailures = [];

	private int $redone = 0;

	/** @var (callable(string): void)|null */
	private $notify = null;

	// $command: the command line of the PHPStan process whose container ($container) the subprocesses boot, as
	// $_SERVER['argv'] holds it; null where it is none.

	/**
	 * @param int|string $maximumProcesses
	 * @param list<string>|null $command
	 */
	public function __construct(
		?int $workers,
		$maximumProcesses,
		CpuCoreCounter $cpuCoreCounter,
		string $directory,
		string $label,
		?array $command,
		SpawnedContainer $container,
		?ClassHierarchy $hierarchy = null
	)
	{
		$this->workers = $workers;
		$this->maximumProcesses = $maximumProcesses;
		$this->cpuCoreCounter = $cpuCoreCounter;
		$this->directory = $directory;
		$this->label = $label;
		$this->command = $command;
		$this->container = $container;
		$this->hierarchy = $hierarchy;
	}

	// Of the PHPStan command this process runs; none where it runs another program (a test), which has no main script a
	// subprocess could start.

	/**
	 * @param int|string $maximumProcesses
	 */
	public static function create(
		?int $workers,
		$maximumProcesses,
		CpuCoreCounter $cpuCoreCounter,
		string $directory,
		string $label,
		Container $container,
		?ClassHierarchy $hierarchy = null
	): self
	{
		/** @var list<string>|null $command */
		$command = defined('__PHPSTAN_RUNNING__') ? $_SERVER['argv'] ?? null : null;

		return new self(
			$workers,
			$maximumProcesses,
			$cpuCoreCounter,
			$directory,
			$label,
			$command,
			SpawnedContainer::of($container),
			$hierarchy,
		);
	}

	// The file of this process's share where it is a subprocess of a SpawnedRunner.
	public static function share(): ?string
	{
		$share = get_cfg_var(self::SHARE);

		return is_string($share) && $share !== '' ? $share : null;
	}

	public function getWorkers(): int
	{
		if (
			$this->command === null
			|| !isset($this->command[0])
			|| !is_file($this->command[0])
			|| self::share() !== null
			|| !self::canSpawn()
		) {
			return 1;
		}

		return $this->resolvedWorkers ??= BuildProcesses::count(
			$this->workers,
			$this->maximumProcesses,
			$this->cpuCoreCounter,
		);
	}

	// The workers worth spawning for a number of jobs: none below two, so the caller keeps its own serial path.
	public function workersFor(int $jobs, int $jobsPerWorker = 1): int
	{
		return BuildProcesses::worthFor($this->getWorkers(), $jobs, $jobsPerWorker);
	}

	public function getSpawns(): int
	{
		return $this->spawns;
	}

	/**
	 * @return list<string>
	 */
	public function getWorkerFailures(): array
	{
		return $this->workerFailures;
	}

	public function getRedone(): int
	{
		return $this->redone;
	}

	/**
	 * @param callable(string): void $notify
	 */
	public function notifyWith(callable $notify): void
	{
		$this->notify = $notify;
	}

	// Runs the jobs in that many subprocesses, and $meanwhile in this process while they run; the results are in the
	// order of $jobs. With fewer than two workers everything runs here, $meanwhile first.

	/**
	 * @param list<string> $jobs
	 * @param (callable(): void)|null $meanwhile
	 * @return array<string, mixed>
	 */
	public function run(array $jobs, SpawnedJob $job, int $workers, ?callable $meanwhile = null): array
	{
		$workers = min($workers, $this->getWorkers(), count($jobs));
		if ($workers < 2) {
			if ($meanwhile !== null) {
				$meanwhile();
			}

			$results = [];
			foreach ($jobs as $name) {
				$results[$name] = $job->run($name);
			}

			return $results;
		}

		if (!is_dir($this->directory)) {
			@mkdir($this->directory, 0777, true);
		}

		// Names the snapshot of the class hierarchy in the environment of the processes this one starts, PHPStan's spawned
		// workers, and on the command line of the subprocesses, so none of them builds it.
		if ($this->hierarchy !== null) {
			$this->hierarchy->prepare();
		}

		$hierarchy = getenv(ClassHierarchy::ENVIRONMENT);

		$shares = [];
		foreach ($jobs as $index => $name) {
			$shares[$index % $workers][] = $name;
		}

		$started = [];
		$found = [];
		$failures = [];
		try {
			// The subprocesses inherit the environment this process built its container in, which names the compiled class
			// of the container, so none of them compiles it again.
			$restored = self::putEnvironment($this->container->environmentChanges());
			try {
				foreach ($shares as $index => $share) {
					$digest = sha1(serialize([getmypid(), $this->label, get_class($job), $index, $share]));
					$base = $this->directory . '/' . $digest;
					file_put_contents($base . '.jobs', serialize([
						'class' => get_class($job),
						'jobs' => $share,
						'result' => $base . '.result',
						'container' => $this->container->toArray(),
					]));
					$process = $this->spawn($base, $index + 1, is_string($hierarchy) ? $hierarchy : null);
					if ($process === null) {
						@unlink($base . '.jobs');

						continue;
					}

					$started[$index] = [$process, $base];
					$this->spawns++;
				}
			} finally {
				self::putEnvironment($restored);
			}

			if ($meanwhile !== null) {
				$meanwhile();
			}
		} finally {
			foreach ($started as $index => [$process, $base]) {
				$failure = self::collect($process, $base, $found, $index + 1);
				if ($failure !== null) {
					$failures[] = $failure;
				}
			}
		}

		$missing = [];
		foreach ($jobs as $name) {
			if (!array_key_exists($name, $found)) {
				$missing[] = $name;
			}
		}

		if ($failures !== []) {
			$this->reportFailures($failures, count($missing));
		}

		foreach ($missing as $name) {
			$found[$name] = $job->run($name);
			$this->redone++;
		}

		$results = [];
		foreach ($jobs as $name) {
			$results[$name] = $found[$name];
		}

		return $results;
	}

	// In a subprocess: runs the jobs of the share its command line names with the job service of the main process's
	// container, and writes their results.
	public static function work(Container $container, string $share): void
	{
		$data = @unserialize((string) @file_get_contents($share), ['allowed_classes' => false]);
		if (!is_array($data) || !is_string($data['class'] ?? null) || !is_string($data['result'] ?? null)) {
			throw new RuntimeException(sprintf('No jobs in %s.', $share));
		}

		/** @var list<string> $jobs */
		$jobs = $data['jobs'] ?? [];
		$result = $data['result'];
		$class = $data['class'];
		try {
			$container = SpawnedContainer::fromArray(is_array($data['container'] ?? null) ? $data['container'] : [])
				->boot($container);
			if (!is_a($class, SpawnedJob::class, true)) {
				throw new RuntimeException(sprintf('%s is no %s.', $class, SpawnedJob::class));
			}

			$names = $container->findServiceNamesByType($class);
			if (count($names) !== 1) {
				throw new RuntimeException(sprintf('%d services of %s, not one.', count($names), $class));
			}

			$job = $container->getService($names[0]);
			if (!$job instanceof SpawnedJob) {
				throw new RuntimeException(sprintf('%s is no %s.', $class, SpawnedJob::class));
			}

			$results = [];
			foreach ($jobs as $name) {
				$results[$name] = $job->run($name);
			}

			$written = ['results' => $results];
		} catch (Throwable $e) {
			$written = ['error' => sprintf(
				'%s: %s in %s:%d',
				get_class($e),
				$e->getMessage(),
				$e->getFile(),
				$e->getLine(),
			)];
		}

		if (@file_put_contents($result . '.tmp', serialize($written)) !== false) {
			@rename($result . '.tmp', $result);
		}
	}

	/**
	 * @return list<string>
	 */
	public function subprocessCommand(int $worker, string $share, ?string $hierarchy): array
	{
		$command = [PHP_BINARY];
		$phpIni = php_ini_loaded_file();
		if ($phpIni !== false) {
			$command[] = '-c';
			$command[] = $phpIni;
		}

		// A path quoted, so PHP reads it as a string when it holds a bitwise operator like ~.
		$command[] = '-d';
		$command[] = 'sys_temp_dir=\'' . sys_get_temp_dir() . '\'';
		$command[] = '-d';
		$command[] = 'memory_limit=' . ini_get('memory_limit');
		// The extension PHPStan's spawned workers load.
		$turboExtension = TurboExtensionSelector::findExtensionForWorkers();
		if ($turboExtension !== null) {
			$command[] = '-d';
			$command[] = 'extension=\'' . $turboExtension . '\'';
			$command[] = '-d';
			$command[] = TurboExtensionSelector::EXTENSION_PATH_INI . '=\'' . $turboExtension . '\'';
		}

		$command[] = '-d';
		$command[] = self::SHARE . '=\'' . $share . '\'';
		// The snapshot of the class hierarchy PHPStan's own spawned workers find in their environment.
		if ($hierarchy !== null && $hierarchy !== '') {
			$command[] = '-d';
			$command[] = ClassHierarchy::SETTING . '=\'' . $hierarchy . '\'';
		}

		$pid = getmypid();
		// @phpstan-ignore phpstanApi.method (the settings PHPStan's spawned workers get)
		foreach (ProcessHelper::resolveWorkerIniEntries(
			OpcacheSettings::getIniEntries(), // @phpstan-ignore phpstanApi.method
			RestartExtensionRegistry::getStartupSwitches(), // @phpstan-ignore phpstanApi.method
			PHP_OS_FAMILY,
			$pid === false ? 0 : $pid,
			$worker,
		) as $iniEntry) {
			$command[] = '-d';
			$command[] = $iniEntry;
		}

		$arguments = $this->command ?? [];
		$command[] = $arguments[0] ?? '';
		$command[] = 'diagnose';
		foreach (self::forwardedOptions(array_slice($arguments, 1)) as $option) {
			$command[] = $option;
		}

		return $command;
	}

	/**
	 * @param list<string> $arguments
	 * @return list<string>
	 */
	private static function forwardedOptions(array $arguments): array
	{
		$options = [];
		for ($index = 0, $count = count($arguments); $index < $count; $index++) {
			$argument = $arguments[$index];
			if ($argument === '--') {
				break;
			}

			foreach (self::FORWARDED_OPTIONS as [$long, $short]) {
				$value = null;
				if (strncmp($argument, '--' . $long . '=', strlen($long) + 3) === 0) {
					$value = substr($argument, strlen($long) + 3);
				} elseif ($argument === '--' . $long || $argument === '-' . $short) {
					$value = $arguments[++$index] ?? null;
				} elseif (strncmp($argument, '-' . $short, 2) === 0 && strncmp($argument, '--', 2) !== 0) {
					$value = substr($argument, 2);
				}

				if ($value !== null) {
					$options[] = '--' . $long . '=' . $value;

					continue 2;
				}
			}
		}

		return $options;
	}

	/**
	 * @return resource|null
	 */
	private function spawn(string $base, int $worker, ?string $hierarchy)
	{
		$process = @proc_open(
			$this->subprocessCommand($worker, $base . '.jobs', $hierarchy),
			[0 => ['pipe', 'r'], 1 => ['file', $base . '.out', 'w'], 2 => ['file', $base . '.err', 'w']],
			$pipes,
			(string) getcwd(),
		);
		if (!is_resource($process)) {
			return null;
		}

		fclose($pipes[0]);

		return $process;
	}

	/**
	 * @param resource $process
	 * @param array<string, mixed> $found
	 */
	private static function collect($process, string $base, array &$found, int $worker): ?string
	{
		$status = proc_close($process);
		$contents = is_file($base . '.result') ? @file_get_contents($base . '.result') : false;
		$errors = is_file($base . '.err') ? trim((string) @file_get_contents($base . '.err')) : '';
		foreach (['.jobs', '.result', '.result.tmp', '.out', '.err'] as $suffix) {
			@unlink($base . $suffix);
		}

		$data = $contents !== false ? @unserialize($contents, ['allowed_classes' => false]) : false;
		if (is_array($data) && isset($data['results']) && is_array($data['results'])) {
			foreach ($data['results'] as $name => $result) {
				$found[(string) $name] = $result;
			}

			return null;
		}

		if (is_array($data) && isset($data['error']) && is_string($data['error'])) {
			return sprintf('worker %d: %s', $worker, $data['error']);
		}

		$lines = $errors === '' ? [] : explode("\n", $errors);

		return sprintf(
			'worker %d exited with status %d without a result%s',
			$worker,
			$status,
			$lines === [] ? '' : ': ' . implode(' ', array_map('trim', array_slice($lines, -3))),
		);
	}

	// Puts the variables into the environment of this process (null removes one) and returns those they replaced. A
	// process started meanwhile inherits them; proc_open() with an environment of its own would leave out the empty ones.

	/**
	 * @param array<string, string|null> $variables
	 * @return array<string, string|null>
	 */
	private static function putEnvironment(array $variables): array
	{
		$replaced = [];
		foreach ($variables as $name => $value) {
			$current = getenv($name);
			$replaced[$name] = is_string($current) ? $current : null;
			putenv($value === null ? $name : $name . '=' . $value);
		}

		return $replaced;
	}

	private static function canSpawn(): bool
	{
		if (!function_exists('proc_open') || !function_exists('proc_close')) {
			return false;
		}

		$disabled = array_map(
			static fn (string $name): string => trim($name),
			explode(',', (string) ini_get('disable_functions')),
		);

		return !in_array('proc_open', $disabled, true) && !in_array('proc_close', $disabled, true);
	}

	/**
	 * @param non-empty-list<string> $failures
	 */
	private function reportFailures(array $failures, int $redone): void
	{
		$first = $this->workerFailures === [];
		foreach ($failures as $failure) {
			$this->workerFailures[] = $failure;
		}

		if (!$first) {
			return;
		}

		$message = sprintf(
			"%s: %s (%s); the main process redid the %d job(s) left without a result.\n",
			$this->label,
			count($failures) === 1 ? 'a spawned worker failed' : count($failures) . ' spawned workers failed',
			implode('; ', $failures),
			$redone,
		);
		if ($this->notify !== null) {
			($this->notify)($message);
		} else {
			fwrite(STDERR, $message);
		}
	}

}
