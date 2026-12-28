<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Hierarchy;

use OriPhpstan\Trace\Support\FileReplacement;
use OriPhpstan\Trace\Support\OpenQuestions;
use OriPhpstan\Trace\Support\StoreDirectory;
use OriPhpstan\Trace\Support\TestCode;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_shift;
use function bin2hex;
use function count;
use function explode;
use function fgets;
use function file_get_contents;
use function file_put_contents;
use function filemtime;
use function fopen;
use function ftell;
use function function_exists;
use function get_cfg_var;
use function getenv;
use function getmypid;
use function glob;
use function implode;
use function is_array;
use function is_file;
use function is_string;
use function ksort;
use function posix_getppid;
use function preg_match;
use function putenv;
use function random_bytes;
use function realpath;
use function register_shutdown_function;
use function rename;
use function rmdir;
use function serialize;
use function sha1;
use function sort;
use function stream_get_contents;
use function strlen;
use function strpos;
use function strtolower;
use function substr;
use function time;
use function unlink;
use function unserialize;
use const GLOB_ONLYDIR;
use const PATH_SEPARATOR;
use const SORT_STRING;

/**
 * The class hierarchy of the scanned files (ScannedFiles), built once per run in the main process and read by the
 * workers from a snapshot it names to them: for a class, its subclasses with what they declare, and its test doubles.
 *
 * @phpstan-type Declaration array{int, bool, int, int}
 * @phpstan-type Index array{declarations: list<Declaration>, byName: array<string, list<int>>, byFile: array<string, array{int, int}>, children: array<string, list<int>>, aliases: array<string, string>, aliasNames: array<string, string>, doubles: array<string, list<array{string, string, int, bool}>>, unknownDoubles: list<array{string, string, int}>, files: int}
 * @phpstan-type TraitMembers array{methods: array<string, Method>, constants: array<string, Constant>, writes: list<string>, accesses: list<string>, foreign: list<string>}
 * @phpstan-import-type ClassLike from DeclarationScanner
 * @phpstan-import-type Method from DeclarationScanner
 * @phpstan-import-type Constant from DeclarationScanner
 * @phpstan-import-type Subclass from HierarchyAnswer
 */
final class ClassHierarchy
{

	/** The snapshot `<pid>:<path>` on the PHP command line (`-d`) of a SpawnedRunner's subprocess. */
	public const SETTING = 'orisai_trace.class_hierarchy';

	/** The snapshot `<pid>:<path>` in the ini file a PHPStan worker scans, read only in a worker. */
	public const WORKER_SETTING = 'orisai_trace.worker_class_hierarchy';

	private const INI_DIRECTORY = 'orisai-trace-ini-';

	private const INI_FILE = 'orisai-trace.ini';

	/**
	 * How long another snapshot stays after a new one is written: a run started on the same tmpDir meanwhile still reads
	 * its own.
	 */
	private const SNAPSHOT_KEPT_SECONDS = 3_600;

	private ScannedFiles $files;

	private HierarchyFactsStore $store;

	private TestCode $testCode;

	private ?OpenQuestions $questions;

	private ?string $snapshotDirectory;

	private ?ScannedFacts $facts;

	private FileReplacement $replacement;

	/**
	 * A declaration is its file's position, whether that is test code, and where its class-like starts in the bodies and
	 * its length; a file has its first declaration and their number.
	 *
	 * @var Index|null
	 */
	private ?array $index = null;

	/** The class-likes, each serialized, one after another; empty where they are read from the snapshot. */
	private string $bodies = '';

	/** @var resource|null */
	private $snapshotBodies = null;

	private int $snapshotOffset = 0;

	/** @var list<string>|null */
	private ?array $paths = null;

	private bool $fromSnapshot = false;

	private ?string $inputs = null;

	private bool $snapshotWritten = false;

	private ?string $reference = null;

	/** @var array<string, HierarchyAnswer> */
	private array $answers = [];

	/** @var array<string, TraitMembers|null> */
	private array $traitMembers = [];

	/** @var array<string, list<string>>|null */
	private ?array $aliasesOf = null;

	public function __construct(
		ScannedFiles $files,
		HierarchyFactsStore $store,
		TestCode $testCode,
		?OpenQuestions $questions = null,
		?string $snapshotDirectory = null,
		?ScannedFacts $facts = null,
		?FileReplacement $replacement = null
	)
	{
		$this->replacement = $replacement ?? new FileReplacement();
		$this->files = $files;
		$this->store = $store;
		$this->testCode = $testCode;
		$this->questions = $questions;
		$this->snapshotDirectory = $snapshotDirectory;
		$this->facts = $facts;
	}

	/** Builds the index in this process, so the processes forked from it have it and share no open file. */
	public function build(): void
	{
		$this->index();
		if ($this->snapshotBodies !== null) {
			$this->bodies = (string) stream_get_contents($this->snapshotBodies, -1, $this->snapshotOffset);
			$this->snapshotBodies = null;
		}
	}

	/**
	 * Builds the index in this process and names its snapshot, named by the digest of what the build read, in the
	 * environment of the processes it starts.
	 */
	public function prepare(): void
	{
		$index = $this->index();
		if ($this->fromSnapshot) {
			return;
		}

		putenv(self::scanDirectories(getenv('PHP_INI_SCAN_DIR'), null));
		$path = $this->snapshotPath();
		if (
			$this->snapshotDirectory === null
			|| $path === null
			|| !StoreDirectory::create($this->snapshotDirectory)
		) {
			return; // @codeCoverageIgnore IO: the snapshot directory cannot be created
		}

		if (!is_file($path)) {
			$temporary = $path . '.' . bin2hex(random_bytes(8)) . '.tmp';
			$header = serialize($index);
			$contents = strlen($header) . "\n" . $header . $this->bodies;
			if (@file_put_contents($temporary, $contents) === false || !@rename($temporary, $path)) {
				// @codeCoverageIgnoreStart IO: the snapshot cannot be written
				@unlink($temporary);

				return;
				// @codeCoverageIgnoreEnd
			}

			$this->snapshotWritten = true;
			$snapshots = glob($this->snapshotDirectory . '/snapshot-*.ser');
			foreach ($snapshots === false ? [] : $snapshots as $other) {
				$modified = @filemtime($other);
				if ($other !== $path && $modified !== false && $modified < time() - self::SNAPSHOT_KEPT_SECONDS) {
					@unlink($other);
				}
			}
		}

		$this->reference = getmypid() . ':' . $path;
		$this->nameToWorkers($this->snapshotDirectory, $this->reference);
	}

	/**
	 * @return string|null the snapshot this process prepared, `<pid>:<path>`
	 */
	public function reference(): ?string
	{
		return $this->reference;
	}

	/**
	 * The `putenv()` argument of PHP_INI_SCAN_DIR with other processes' snapshot directories replaced by this one's.
	 *
	 * @param string|false $current false keeps PHP's compiled-in directory as a blank entry, an empty one stays empty
	 * @param string|null $own null adds none
	 */
	public static function scanDirectories($current, ?string $own): string
	{
		$kept = $current === false ? [''] : [];
		foreach ($current === false || $current === '' ? [] : explode(PATH_SEPARATOR, $current) as $directory) {
			if (preg_match('~(?:^|[/\\\\])' . self::INI_DIRECTORY . '\\d+$~', $directory) !== 1) {
				$kept[] = $directory;
			}
		}

		if ($own !== null) {
			$kept[] = $own;
		}

		return $kept === [''] ? 'PHP_INI_SCAN_DIR' : 'PHP_INI_SCAN_DIR=' . implode(PATH_SEPARATOR, $kept);
	}

	/**
	 * Writes the ini file naming the snapshot into a directory of this process added to PHP_INI_SCAN_DIR.
	 */
	private function nameToWorkers(string $snapshotDirectory, string $reference): void
	{
		$pid = getmypid();
		$directory = $snapshotDirectory . '/' . self::INI_DIRECTORY . $pid;
		// PHP_INI_SCAN_DIR splits the directory at the separator: the workers build the hierarchy of their own.
		if (
			strpos($directory, PATH_SEPARATOR) !== false
			|| strpos($reference, "'") !== false
			|| !StoreDirectory::create($directory)
			|| @file_put_contents(
				$directory . '/' . self::INI_FILE,
				self::WORKER_SETTING . " = '" . $reference . "'\n",
			) === false
		) {
			return;
		}

		putenv(self::scanDirectories(getenv('PHP_INI_SCAN_DIR'), $directory));
		$others = glob($snapshotDirectory . '/' . self::INI_DIRECTORY . '*', GLOB_ONLYDIR);
		foreach ($others === false ? [] : $others as $other) {
			$modified = @filemtime($other);
			if ($other !== $directory && $modified !== false && $modified < time() - self::SNAPSHOT_KEPT_SECONDS) {
				@unlink($other . '/' . self::INI_FILE);
				@rmdir($other);
			}
		}

		// A forked worker runs the shutdown functions too.
		register_shutdown_function(static function () use ($directory, $pid): void {
			// @codeCoverageIgnoreStart runs in a shutdown function after the coverage recorder's
			if (getmypid() === $pid) {
				@unlink($directory . '/' . self::INI_FILE);
				@rmdir($directory);
			}
			// @codeCoverageIgnoreEnd
		});
	}

	public function answer(string $class, bool $withTests): HierarchyAnswer
	{
		$key = strtolower($class) . ($withTests ? "\0tests" : '');

		return $this->answers[$key] ??= $this->compute(strtolower($class), $withTests);
	}

	/**
	 * The class a name stands for: the original of a literal class_alias() (followed through aliases of aliases), as its
	 * class_alias() spells it; the name itself otherwise.
	 */
	public function canonicalName(string $class): string
	{
		$index = $this->index();
		$name = $class;
		$lower = strtolower($class);
		$seen = [];
		while (isset($index['aliasNames'][$lower]) && !isset($seen[$lower])) {
			$seen[$lower] = true;
			$name = $index['aliasNames'][$lower];
			$lower = strtolower($name);
		}

		return $name;
	}

	/**
	 * What resolving the name reads: the names it resolves through to its original, as spelled, and the aliases of that
	 * original; it moves when an alias for or of the name appears or goes.
	 */
	public function aliasDigest(string $class): string
	{
		$index = $this->index();
		$lower = strtolower($class);
		$chain = [$lower];
		$seen = [];
		while (isset($index['aliasNames'][$lower]) && !isset($seen[$lower])) {
			$seen[$lower] = true;
			$chain[] = $index['aliasNames'][$lower];
			$lower = strtolower($index['aliasNames'][$lower]);
		}

		if ($this->aliasesOf === null) {
			$aliasesOf = [];
			foreach ($index['aliases'] as $alias => $_) {
				$aliasesOf[self::canonicalOf($alias, $index['aliases'])][] = $alias;
			}

			foreach ($aliasesOf as $original => $aliases) {
				sort($aliases, SORT_STRING);
				$aliasesOf[$original] = $aliases;
			}

			$this->aliasesOf = $aliasesOf;
		}

		return sha1(serialize([$chain, $this->aliasesOf[$lower] ?? []]));
	}

	/**
	 * The named class-likes the file declares in code that may run (lowercase): a declaration under `if (false)` or after
	 * a top-level `return` is none.
	 *
	 * @return list<string>|null null where the index did not read the file (not scanned, unreadable)
	 */
	public function declaredIn(string $file): ?array
	{
		$index = $this->index();
		$real = realpath($file);
		$names = $index['byFile'][$real === false ? $file : $real] ?? null;

		if ($names === null) {
			return null;
		}

		$declared = [];
		for ($id = $names[0]; $id < $names[0] + $names[1]; $id++) {
			$name = $this->classLike($id)['name'];
			if ($name !== null) {
				$declared[strtolower($name)] = true;
			}
		}

		return self::keys($declared);
	}

	/**
	 * The parent, interfaces and traits a class-like declared in the scanned files names.
	 *
	 * @return list<string>|null null when it is not declared exactly once, or in test code, which PHPStan may not scan
	 *
	 * @internal
	 */
	public function ancestorsOf(string $class): ?array
	{
		$index = $this->index();
		$declarations = $index['byName'][strtolower($class)] ?? [];
		if (count($declarations) !== 1 || $index['declarations'][$declarations[0]][1]) {
			return null;
		}

		return DeclarationScanner::ancestorsOf($this->classLike($declarations[0]));
	}

	/**
	 * The members a trait declared in the scanned files provides (its own methods, aliases and constants, the properties
	 * its body writes, and those of the traits it uses), and the traits it uses the index does not know.
	 *
	 * @return TraitMembers|null null when the trait is not declared exactly once
	 */
	public function traitMembers(string $trait): ?array
	{
		$lower = strtolower($trait);
		if (array_key_exists($lower, $this->traitMembers)) {
			return $this->traitMembers[$lower];
		}

		$this->traitMembers[$lower] = null;
		$index = $this->index();
		$declarations = $index['byName'][$lower] ?? [];
		if (count($declarations) !== 1) {
			return null;
		}

		return $this->traitMembers[$lower] = $this->members($this->classLike($declarations[0]));
	}

	/**
	 * The members of a class-like with those of the traits it uses.
	 *
	 * @param ClassLike $class
	 * @return TraitMembers
	 */
	private function members(array $class): array
	{
		$methods = [];
		$constants = [];
		$writes = [];
		$accesses = [];
		$foreign = [];
		foreach ($class['traits'] as $used) {
			$usedMembers = $this->traitMembers($used);
			if ($usedMembers === null) {
				$foreign[strtolower($used)] = true;

				continue;
			}

			$methods = $usedMembers['methods'] + $methods;
			$constants = $usedMembers['constants'] + $constants;
			foreach ($usedMembers['writes'] as $property) {
				$writes[$property] = true;
			}

			foreach ($usedMembers['accesses'] as $property) {
				$accesses[$property] = true;
			}

			foreach ($usedMembers['foreign'] as $name) {
				$foreign[$name] = true;
			}
		}

		$fromTraits = $methods;
		foreach ($class['adaptations'] as [$method, $alias, $visibility, $final]) {
			$adapted = $fromTraits[strtolower($method)] ?? null;
			if ($alias !== null) {
				$methods[strtolower($alias)] = $adapted === null
					? [$alias, $visibility ?? 'public', $final, false, false]
					: [$alias, $visibility ?? $adapted[1], $final || $adapted[2], $adapted[3], $adapted[4]];
			} elseif ($adapted !== null) {
				$methods[strtolower($method)] = [
					$adapted[0],
					$visibility ?? $adapted[1],
					$final || $adapted[2],
					$adapted[3],
					$adapted[4],
				];
			}
		}

		foreach ($class['methods'] as $method => $declaration) {
			$methods[$method] = $declaration;
		}

		foreach ($class['constants'] as $constant => $declaration) {
			$constants[$constant] = $declaration;
		}

		foreach ($class['writes'] as $property) {
			$writes[$property] = true;
		}

		foreach ($class['accesses'] as $property) {
			$accesses[$property] = true;
		}

		ksort($methods, SORT_STRING);
		ksort($constants, SORT_STRING);

		return [
			'methods' => $methods,
			'constants' => $constants,
			'writes' => self::keys($writes),
			'accesses' => self::keys($accesses),
			'foreign' => self::keys($foreign),
		];
	}

	/**
	 * @param array<array-key, true> $set
	 * @return list<string>
	 */
	private static function keys(array $set): array
	{
		$keys = [];
		foreach ($set as $key => $_) {
			$keys[] = (string) $key;
		}

		sort($keys, SORT_STRING);

		return $keys;
	}

	/**
	 * What the build read: the scanned files, the directories listed, the files hashed and the files tokenised.
	 *
	 * @return array{files: int, directories: int, hashed: int, tokenised: int, snapshot: bool, snapshotWritten: bool}
	 */
	public function stats(): array
	{
		$index = $this->index();

		return [
			'files' => $index['files'],
			'directories' => $this->files->listedDirectories(),
			'hashed' => $this->store->hashedFiles(),
			'tokenised' => $this->store->tokenisedFiles(),
			'snapshot' => $this->fromSnapshot,
			'snapshotWritten' => $this->snapshotWritten,
		];
	}

	/**
	 * @return Index
	 */
	private function index(): array
	{
		if ($this->index !== null) {
			return $this->index;
		}

		$snapshot = $this->snapshot();
		if ($snapshot !== null) {
			$this->fromSnapshot = true;

			return $this->index = $snapshot;
		}

		$inputs = [];
		foreach ($this->files->files() as $file) {
			$hash = $this->store->versionedHash($file);
			if ($hash !== null) {
				$inputs[$file] = [$hash, $this->testCode->isTest($file)];
			}
		}

		$this->inputs = sha1(serialize($inputs));
		$path = $this->snapshotPath();
		$kept = $inputs === [] || $path === null ? null : $this->opened($path);
		if ($kept !== null) {
			$this->index = $kept;
			$this->build();

			return $kept;
		}

		if ($this->facts !== null) {
			$this->facts->read(array_keys($inputs));
		}

		$index = [
			'declarations' => [],
			'byName' => [],
			'byFile' => [],
			'children' => [],
			'aliases' => [],
			'aliasNames' => [],
			'doubles' => [],
			'unknownDoubles' => [],
			'files' => 0,
		];
		$bodies = [];
		$offset = 0;
		$children = [];
		foreach ($inputs as $file => [, $test]) {
			$facts = $this->store->factsOf($file);
			if ($facts === null) {
				continue; // @codeCoverageIgnore IO: a hashed file cannot be read
			}

			[, $classes, $aliases, $doubles, $unknownDoubles] = $facts;
			$position = $index['files']++;
			$index['byFile'][$file] = [count($index['declarations']), count($classes)];
			foreach ($classes as [$name, $parent, $supertypes, $body]) {
				$id = count($index['declarations']);
				$length = strlen($body);
				$index['declarations'][] = [$position, $test, $offset, $length];
				$bodies[] = $body;
				$offset += $length;
				if ($name !== null) {
					$index['byName'][strtolower($name)][] = $id;
				}

				foreach ($supertypes as $supertype) {
					$children[] = [$supertype, $id];
				}

				if ($parent !== null) {
					$children[] = [$parent, $id];
				}
			}

			foreach ($aliases as [$original, $alias]) {
				$index['aliases'][strtolower($alias)] = strtolower($original);
				$index['aliasNames'][strtolower($alias)] = $original;
			}

			foreach ($doubles as [$class, $api, $line]) {
				$index['doubles'][strtolower($class)][] = [$file, $api, $line, $test];
			}

			foreach ($unknownDoubles as [$api, $line]) {
				$index['unknownDoubles'][] = [$file, $api, $line];
			}
		}

		if ($this->questions !== null && $this->store->tokenisedFiles() > 0) {
			for ($i = 0; $i < $this->store->tokenisedFiles(); $i++) {
				$this->questions->computing('hierarchy tokenise');
			}
		}

		$this->store->flush();
		foreach ($children as [$supertype, $id]) {
			$index['children'][self::canonicalOf(strtolower($supertype), $index['aliases'])][] = $id;
		}

		$this->bodies = implode('', $bodies);

		return $this->index = $index;
	}

	/**
	 * @return Index|null
	 */
	private function snapshot(): ?array
	{
		$reference = get_cfg_var(self::SETTING);
		$worker = false;
		if (!is_string($reference) || $reference === '') {
			$reference = get_cfg_var(self::WORKER_SETTING);
			$worker = true;
		}

		if (!is_string($reference) || $reference === '') {
			return null;
		}

		$separator = strpos($reference, ':');
		if ($separator === false) {
			return null; // @codeCoverageIgnore external input: a hand-written snapshot setting
		}

		$pid = substr($reference, 0, $separator);
		if ($pid === (string) getmypid() || ($worker && !self::workerOf((int) $pid))) {
			return null;
		}

		return $this->opened(substr($reference, $separator + 1));
	}

	private function snapshotPath(): ?string
	{
		return $this->snapshotDirectory === null
			? null
			: $this->snapshotDirectory . '/snapshot-' . $this->inputs . '.ser';
	}

	/**
	 * @return Index|null the index of the snapshot, its class-likes left in the file
	 */
	private function opened(string $path): ?array
	{
		$snapshot = @fopen($path, 'rb');
		if ($snapshot === false) {
			return null;
		}

		$length = (int) fgets($snapshot);
		$this->snapshotOffset = (int) ftell($snapshot) + $length;
		$index = $length > 0
			? @unserialize((string) stream_get_contents($snapshot, $length), ['allowed_classes' => false])
			: false;
		if (
			!is_array($index)
			|| !isset($index['declarations'], $index['byName'], $index['byFile'], $index['children'])
		) {
			return null;
		}

		$this->snapshotBodies = $snapshot;

		return self::trusted($index);
	}

	/**
	 * Whether this process is a worker the process of the pid spawned, through a shell or not; by the command alone where
	 * the system tells no parent.
	 */
	private static function workerOf(int $pid): bool
	{
		$parent = self::parentOf(null);

		return self::workerCommand($_SERVER['argv'] ?? null)
			&& ($parent === null || $parent === $pid || self::parentOf($parent) === $pid);
	}

	/**
	 * Whether the arguments are PHPStan's worker command, which requires the port and the identifier of its main process.
	 *
	 * @param mixed $arguments
	 */
	private static function workerCommand($arguments): bool
	{
		if (!is_array($arguments) || ($arguments[1] ?? null) !== 'worker') {
			return false;
		}

		$options = [];
		foreach ($arguments as $argument) {
			if ($argument === '--') {
				break;
			}

			if (is_string($argument) && preg_match('~^--(port|identifier)(?:=|$)~', $argument, $match) === 1) {
				$options[$match[1]] = true;
			}
		}

		return count($options) === 2;
	}

	/**
	 * @param int|null $pid null for this process
	 * @return int|null null where the system does not tell
	 */
	private static function parentOf(?int $pid): ?int
	{
		if ($pid === null && function_exists('posix_getppid')) {
			return posix_getppid();
		}

		$stat = @file_get_contents('/proc/' . ($pid ?? 'self') . '/stat');

		return $stat !== false && preg_match('~\) \S+ (\d+) [^)]*$~D', $stat, $match) === 1 ? (int) $match[1] : null;
	}

	/**
	 * @param array<mixed> $index
	 * @return Index
	 */
	private static function trusted(array $index): array
	{
		// @phpstan-ignore return.type (written by the main process of the same run)
		return $index;
	}

	/**
	 * @param array<string, string> $aliases
	 */
	private static function canonicalOf(string $name, array $aliases): string
	{
		$seen = [];
		while (isset($aliases[$name]) && !isset($seen[$name])) {
			$seen[$name] = true;
			$name = $aliases[$name];
		}

		return $name;
	}

	private function compute(string $class, bool $withTests): HierarchyAnswer
	{
		$index = $this->index();
		$canonical = self::canonicalOf($class, $index['aliases']);
		$declarations = $index['byName'][$canonical] ?? [];
		$files = [];
		foreach ($declarations as $id) {
			$files[] = $this->path($id);
		}

		$declaration = count($declarations) === 1
			? $this->subclass($this->path($declarations[0]), $this->classLike($declarations[0]), true)
			: null;
		$production = [];
		$tests = [];
		$doubled = [];
		$seen = [];
		$queue = [$canonical];
		$runs = [$canonical => true];
		while ($queue !== []) {
			$name = array_shift($queue);
			foreach ($index['doubles'][$name] ?? [] as $double) {
				$doubled[] = $double;
			}

			foreach ($index['children'][$name] ?? [] as $id) {
				if (isset($seen[$id])) {
					continue;
				}

				$seen[$id] = true;
				$child = $this->classLike($id);
				$parent = $child['parent'];
				$byParent = $parent !== null && self::canonicalOf(strtolower($parent), $index['aliases']) === $name;
				$subclass = $this->subclass($this->path($id), $child, !$byParent || $runs[$name]);
				if ($index['declarations'][$id][1]) {
					$tests[] = $subclass;
				} else {
					$production[] = $subclass;
				}

				$childName = $child['name'];
				if ($childName === null) {
					continue;
				}

				$lowerChild = self::canonicalOf(strtolower($childName), $index['aliases']);
				if (!isset($runs[$lowerChild])) {
					$runs[$lowerChild] = $subclass['runsConstructor'];
					$queue[] = $lowerChild;
				}
			}
		}

		$unknownDoubles = $index['unknownDoubles'];
		$parts = [
			array_map([$this->replacement, 'toProject'], $files),
			$this->digested($declaration === null ? [] : [$declaration]),
			$this->digested($production),
			$withTests ? $this->digested($tests) : [],
			$withTests ? $this->doublesByProject($doubled) : [],
			$withTests ? $this->doublesByProject($unknownDoubles) : [],
		];
		$writes = [];
		foreach ($withTests ? [$production, $tests] : [$production] as $subclasses) {
			foreach ($subclasses as $subclass) {
				$writes[] = [$subclass['name'], $subclass['writes'], $subclass['accesses'], $subclass['foreignTraits']];
			}
		}

		return new HierarchyAnswer(
			$files,
			$declaration,
			$production,
			$tests,
			$doubled,
			$unknownDoubles,
			$withTests,
			sha1(serialize($parts)),
			sha1(serialize([$parts, $writes])),
		);
	}

	/**
	 * The subclasses under the project's names of their files, without the properties they write.
	 *
	 * @param list<Subclass> $subclasses
	 * @return list<Subclass>
	 */
	private function digested(array $subclasses): array
	{
		$digested = [];
		foreach ($subclasses as $subclass) {
			$subclass['writes'] = [];
			$subclass['accesses'] = [];
			$subclass['file'] = $this->replacement->toProject($subclass['file']);
			$digested[] = $subclass;
		}

		return $digested;
	}

	/**
	 * @param list<array{string, 1: string, 2: int, 3?: bool}> $doubles
	 * @return list<array{string, 1: string, 2: int, 3?: bool}>
	 */
	private function doublesByProject(array $doubles): array
	{
		foreach ($doubles as $index => $double) {
			$doubles[$index][0] = $this->replacement->toProject($double[0]);
		}

		return $doubles;
	}

	/**
	 * @param ClassLike $class
	 * @param bool $runsParent whether constructing the parent runs the asked class's constructor
	 * @return Subclass
	 */
	private function subclass(string $file, array $class, bool $runsParent): array
	{
		$members = $this->members($class);
		$constructor = $class['constructor'];
		$runs = $constructor === null && (isset($members['methods']['__construct']) || $members['foreign'] !== [])
			? false
			: $constructor !== false && $runsParent;

		return [
			'name' => $class['name'] ?? 'class@anonymous',
			'kind' => $class['kind'],
			'abstract' => $class['abstract'],
			'parent' => $class['parent'],
			'file' => $file,
			'line' => $class['line'],
			'conditional' => $class['conditional'],
			'methods' => $members['methods'],
			'constants' => $members['constants'],
			'writes' => $members['writes'],
			'accesses' => $members['accesses'],
			'foreignTraits' => $members['foreign'],
			'constructor' => $constructor,
			'runsConstructor' => $runs,
		];
	}

	private function path(int $declaration): string
	{
		$index = $this->index();
		$this->paths ??= array_keys($index['byFile']);

		return $this->paths[$index['declarations'][$declaration][0]];
	}

	/**
	 * @return ClassLike
	 */
	private function classLike(int $declaration): array
	{
		[, , $offset, $length] = $this->index()['declarations'][$declaration];

		return HierarchyFactsStore::declaration($this->snapshotBodies === null
			? substr($this->bodies, $offset, $length)
			: (string) stream_get_contents($this->snapshotBodies, $length, $this->snapshotOffset + $offset));
	}

}
