<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Hierarchy;

use OriPhpstan\Trace\Hierarchy\ClassHierarchy;
use PHPUnit\Framework\TestCase;
use Tests\OriPhpstan\Trace\Toolkit\FileSystem;
use function array_map;
use function fclose;
use function getenv;
use function getmypid;
use function implode;
use function is_array;
use function is_dir;
use function is_resource;
use function json_decode;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function realpath;
use function serialize;
use function stream_get_contents;
use function strlen;
use function uniqid;
use const PHP_BINARY;

/**
 * A worker reads the snapshot an ini file names only where the process naming it spawned the worker.
 */
final class WorkerSnapshotBindingSpawnTest extends TestCase
{

	private const Root = __DIR__ . '/../../..';

	private const SnapshotFiles = 7;

	private const Worker = ['worker', '--configuration', 'phpstan.neon', '--port', '1', '--identifier', 'a', '--'];

	private string $directory;

	private string $snapshot;

	protected function setUp(): void
	{
		$this->directory = self::Root . '/var/tests/worker-snapshot-binding-' . uniqid();
		FileSystem::createDir($this->directory);
		$this->directory = (string) realpath($this->directory);
		FileSystem::write($this->directory . '/src/A.php', "<?php\n\nclass A\n{\n\n}\n");
		$this->snapshot = $this->directory . '/snapshot.ser';
		$header = serialize([
			'declarations' => [],
			'byName' => [],
			'byFile' => [],
			'children' => [],
			'aliases' => [],
			'aliasNames' => [],
			'doubles' => [],
			'unknownDoubles' => [],
			'files' => self::SnapshotFiles,
		]);
		FileSystem::write($this->snapshot, strlen($header) . "\n" . $header);
	}

	protected function tearDown(): void
	{
		FileSystem::delete($this->directory);
	}

	public function testAWorkerOfTheNamingProcessReadsTheSnapshot(): void
	{
		$pid = (int) getmypid();

		self::assertSame(1, $this->reads($pid, self::Worker, false));
		self::assertSame(1, $this->reads($pid, self::Worker, true), 'a shell between them');
		self::assertSame(1, $this->reads($pid, ['worker', '--port=1', '--identifier=a'], false));
	}

	public function testAProcessTheNamingProcessDidNotSpawnReadsNoSnapshot(): void
	{
		self::assertSame(0, $this->reads($this->finishedPid(), self::Worker, false), 'a finished run');
		self::assertSame(0, $this->reads($this->finishedPid(), self::Worker, true), 'a finished run, through a shell');
	}

	public function testAProcessThatIsNoWorkerReadsNoSnapshot(): void
	{
		$pid = (int) getmypid();

		self::assertSame(
			0,
			$this->reads($pid, ['analyse', '--port', '1', '--identifier', 'a'], false),
			'a nested main',
		);
		self::assertSame(0, $this->reads($pid, ['worker', '--identifier', 'a'], false));
		self::assertSame(0, $this->reads($pid, ['worker', '--port', '1'], false));
		self::assertSame(0, $this->reads($pid, ['worker', '--', '--port', '--identifier'], false));
	}

	/**
	 * @param list<string> $arguments
	 * @return int<0, 1> the times the process read the snapshot
	 */
	private function reads(int $pid, array $arguments, bool $shell): int
	{
		$command = [
			PHP_BINARY,
			'-d',
			'auto_prepend_file=' . self::Root . '/' . self::vendorDirectory() . '/autoload.php',
			'-d',
			ClassHierarchy::WORKER_SETTING . '=' . $pid . ':' . $this->snapshot,
			__DIR__ . '/Workers/snapshot-reader.php',
			...$arguments,
		];
		$environment = getenv();
		$environment['ORISAI_TRACE_READER_DIRECTORY'] = $this->directory;
		$output = $this->output($shell ? implode(' ', array_map('escapeshellarg', $command)) : $command, $environment);
		$stats = json_decode($output, true);
		self::assertTrue(is_array($stats), $output);

		if ($stats['snapshot'] === true) {
			self::assertSame(self::SnapshotFiles, $stats['files'], $output);

			return 1;
		}

		self::assertSame(1, $stats['files'], $output);

		return 0;
	}

	private function finishedPid(): int
	{
		$process = proc_open([PHP_BINARY, '-r', ''], [], $pipes);
		self::assertTrue(is_resource($process));
		$pid = proc_get_status($process)['pid'];
		proc_close($process);

		return $pid;
	}

	/**
	 * @param list<string>|string $command
	 * @param array<string, string> $environment
	 */
	private function output($command, array $environment): string
	{
		$process = proc_open(
			$command,
			[1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
			$pipes,
			$this->directory,
			$environment,
		);
		self::assertTrue(is_resource($process));
		$output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		proc_close($process);

		return $output;
	}

	private static function vendorDirectory(): string
	{
		$vendorDirectory = getenv('COMPOSER_VENDOR_DIR');

		return $vendorDirectory === false || $vendorDirectory === '' || !is_dir(self::Root . '/' . $vendorDirectory)
			? 'vendor'
			: $vendorDirectory;
	}

}
