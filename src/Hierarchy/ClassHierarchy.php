<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Hierarchy;

use OriPhpstan\Trace\Support\OpenQuestions;
use OriPhpstan\Trace\Support\TestCode;
use function array_key_exists;
use function array_shift;
use function bin2hex;
use function count;
use function file_get_contents;
use function file_put_contents;
use function getenv;
use function getmypid;
use function is_array;
use function is_dir;
use function is_string;
use function mkdir;
use function putenv;
use function random_bytes;
use function rename;
use function serialize;
use function sha1;
use function sort;
use function strpos;
use function strtolower;
use function substr;
use function unlink;
use function unserialize;
use const SORT_STRING;

// The class hierarchy of the scanned files (ScannedFiles): for a class, the classes declared to extend it, directly or
// transitively, through a literal class_alias() too, anonymous classes included, the methods each of them declares
// (own, aliased from a trait, from the traits it uses), and the test doubles of it. Built once per run in the main
// process, before any worker starts (ClassHierarchyMetaExtension); the workers read that build from a snapshot the main
// process names in the environment it hands them.
// A subclass declared in test code (TestCode::isTest()) is a hand-written test double: kept apart from the production
// subclasses, as the generated doubles (DeclarationScanner::DOUBLES) are.
/**
 * @phpstan-type Declaration array{file: string, test: bool, class: ClassLike}
 * @phpstan-type Index array{declarations: list<Declaration>, byName: array<string, list<int>>, children: array<string, list<int>>, aliases: array<string, string>, doubles: array<string, list<array{string, string, int, bool}>>, unknownDoubles: list<array{string, string, int}>, evals: list<array{string, int}>, unknownAliases: list<array{string, int}>, files: int}
 * @phpstan-import-type ClassLike from DeclarationScanner
 */
final class ClassHierarchy
{

	public const ENVIRONMENT = 'ORISAI_TRACE_CLASS_HIERARCHY';

	private ScannedFiles $files;

	private HierarchyFactsStore $store;

	private TestCode $testCode;

	private ?OpenQuestions $questions;

	private ?string $snapshotDirectory;

	/** @var Index|null */
	private ?array $index = null;

	private bool $fromSnapshot = false;

	/** @var array<string, HierarchyAnswer> */
	private array $answers = [];

	/** @var array<string, array{list<string>, list<string>, list<string>}|null> */
	private array $traitMembers = [];

	public function __construct(
		ScannedFiles $files,
		HierarchyFactsStore $store,
		TestCode $testCode,
		?OpenQuestions $questions = null,
		?string $snapshotDirectory = null
	)
	{
		$this->files = $files;
		$this->store = $store;
		$this->testCode = $testCode;
		$this->questions = $questions;
		$this->snapshotDirectory = $snapshotDirectory;
	}

	// Builds the index in this process and names its snapshot in the environment of the processes it starts.
	public function prepare(): void
	{
		$index = $this->index();
		if ($this->fromSnapshot || $this->snapshotDirectory === null) {
			return;
		}

		if (!is_dir($this->snapshotDirectory) && !@mkdir($this->snapshotDirectory, 0777, true)) {
			return;
		}

		$path = $this->snapshotDirectory . '/snapshot-' . getmypid() . '.ser';
		$temporary = $path . '.' . bin2hex(random_bytes(8)) . '.tmp';
		if (@file_put_contents($temporary, serialize($index)) === false || !@rename($temporary, $path)) {
			@unlink($temporary);

			return;
		}

		putenv(self::ENVIRONMENT . '=' . getmypid() . ':' . $path);
	}

	public function answer(string $class, bool $withTests): HierarchyAnswer
	{
		$key = strtolower($class) . ($withTests ? "\0tests" : '');

		return $this->answers[$key] ??= $this->compute(strtolower($class), $withTests);
	}

	// The methods and constants a trait declared in the scanned files provides (its own, its aliases, those of the
	// traits it uses), and the traits it uses the index does not know; null when the trait is not declared exactly once.

	/**
	 * @return array{list<string>, list<string>, list<string>}|null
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

		$class = $index['declarations'][$declarations[0]]['class'];
		$methods = [];
		$constants = [];
		$foreign = [];
		foreach ($class['methods'] as $method => $_) {
			$methods[$method] = true;
		}

		foreach ($class['constants'] as $constant => $_) {
			$constants[$constant] = true;
		}

		foreach ($class['traits'] as $used) {
			$usedMembers = $this->traitMembers($used);
			if ($usedMembers === null) {
				$foreign[strtolower($used)] = true;

				continue;
			}

			foreach ($usedMembers[0] as $method) {
				$methods[$method] = true;
			}

			foreach ($usedMembers[1] as $name) {
				$foreign[$name] = true;
			}

			foreach ($usedMembers[2] as $constant) {
				$constants[$constant] = true;
			}
		}

		return $this->traitMembers[$lower] = [self::keys($methods), self::keys($foreign), self::keys($constants)];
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

	// What the build read: the scanned files, the directories listed, the files hashed and the files tokenised.

	/**
	 * @return array{files: int, directories: int, hashed: int, tokenised: int, snapshot: bool}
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

		$index = [
			'declarations' => [],
			'byName' => [],
			'children' => [],
			'aliases' => [],
			'doubles' => [],
			'unknownDoubles' => [],
			'evals' => [],
			'unknownAliases' => [],
			'files' => 0,
		];
		foreach ($this->files->files() as $file) {
			$facts = $this->store->factsOf($file);
			if ($facts === null) {
				continue;
			}

			$index['files']++;
			$test = $this->testCode->isTest($file);
			foreach ($facts['classes'] as $class) {
				$id = count($index['declarations']);
				$index['declarations'][] = ['file' => $file, 'test' => $test, 'class' => $class];
				if ($class['name'] !== null) {
					$index['byName'][strtolower($class['name'])][] = $id;
				}
			}

			foreach ($facts['aliases'] as [$original, $alias]) {
				$index['aliases'][strtolower($alias)] = strtolower($original);
			}

			foreach ($facts['doubles'] as [$class, $api, $line]) {
				$index['doubles'][strtolower($class)][] = [$file, $api, $line, $test];
			}

			foreach ($facts['unknownDoubles'] as [$api, $line]) {
				$index['unknownDoubles'][] = [$file, $api, $line];
			}

			foreach ($facts['evals'] as $line) {
				$index['evals'][] = [$file, $line];
			}

			foreach ($facts['unknownAliases'] as $line) {
				$index['unknownAliases'][] = [$file, $line];
			}
		}

		if ($this->questions !== null && $this->store->tokenisedFiles() > 0) {
			for ($i = 0; $i < $this->store->tokenisedFiles(); $i++) {
				$this->questions->computing('hierarchy tokenise');
			}
		}

		$this->store->flush();
		foreach ($index['declarations'] as $id => $declaration) {
			$class = $declaration['class'];
			$supertypes = $class['supertypes'];
			if ($class['parent'] !== null) {
				$supertypes[] = $class['parent'];
			}

			foreach ($supertypes as $supertype) {
				$index['children'][self::canonicalOf(strtolower($supertype), $index['aliases'])][] = $id;
			}
		}

		return $this->index = $index;
	}

	/**
	 * @return Index|null
	 */
	private function snapshot(): ?array
	{
		$environment = getenv(self::ENVIRONMENT);
		if (!is_string($environment) || $environment === '') {
			return null;
		}

		$separator = strpos($environment, ':');
		if ($separator === false || substr($environment, 0, $separator) === (string) getmypid()) {
			return null;
		}

		$contents = @file_get_contents(substr($environment, $separator + 1));
		$index = $contents === false ? false : @unserialize($contents, ['allowed_classes' => false]);

		return is_array($index) && isset($index['declarations'], $index['byName'], $index['children'])
			? self::trusted($index)
			: null;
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
			$files[] = $index['declarations'][$id]['file'];
		}

		$production = [];
		$tests = [];
		$doubled = [];
		$seen = [];
		$queue = [$canonical];
		$visitedNames = [$canonical => true];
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
				$declaration = $index['declarations'][$id];
				$subclass = $this->subclass($declaration);
				if ($declaration['test']) {
					$tests[] = $subclass;
				} else {
					$production[] = $subclass;
				}

				$childName = $declaration['class']['name'];
				if ($childName === null) {
					continue;
				}

				$lowerChild = self::canonicalOf(strtolower($childName), $index['aliases']);
				if (!isset($visitedNames[$lowerChild])) {
					$visitedNames[$lowerChild] = true;
					$queue[] = $lowerChild;
				}
			}
		}

		$unknownDoubles = $index['unknownDoubles'];
		$parts = [
			$files,
			$production,
			$withTests ? $tests : [],
			$withTests ? $doubled : [],
			$withTests ? $unknownDoubles : [],
			$index['evals'],
			$index['unknownAliases'],
		];

		return new HierarchyAnswer(
			$files,
			$production,
			$tests,
			$doubled,
			$unknownDoubles,
			$index['evals'],
			$index['unknownAliases'],
			$withTests,
			sha1(serialize($parts)),
		);
	}

	/**
	 * @param Declaration $declaration
	 * @return array{name: string, kind: string, abstract: bool, file: string, line: int, conditional: bool, methods: list<string>, constants: list<string>, foreignTraits: list<string>, constructor: bool|null}
	 */
	private function subclass(array $declaration): array
	{
		$class = $declaration['class'];
		$methods = [];
		foreach ($class['methods'] as $method => $_) {
			$methods[$method] = true;
		}

		$constants = [];
		foreach ($class['constants'] as $constant => $_) {
			$constants[$constant] = true;
		}

		$foreign = [];
		foreach ($class['traits'] as $trait) {
			$provided = $this->traitMembers($trait);
			if ($provided === null) {
				$foreign[strtolower($trait)] = true;

				continue;
			}

			foreach ($provided[0] as $method) {
				$methods[$method] = true;
			}

			foreach ($provided[1] as $name) {
				$foreign[$name] = true;
			}

			foreach ($provided[2] as $constant) {
				$constants[$constant] = true;
			}
		}

		return [
			'name' => $class['name'] ?? 'class@anonymous',
			'kind' => $class['kind'],
			'abstract' => $class['abstract'],
			'file' => $declaration['file'],
			'line' => $class['line'],
			'conditional' => $class['conditional'],
			'methods' => self::keys($methods),
			'constants' => self::keys($constants),
			'foreignTraits' => self::keys($foreign),
			'constructor' => $class['constructor'],
		];
	}

}
