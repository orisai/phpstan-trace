<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Hierarchy;

use OriPhpstan\Trace\Support\FileHashes;
use OriPhpstan\Trace\Support\SourceTreeDigest;
use OriPhpstan\Trace\Support\StoreDirectory;
use function assert;
use function bin2hex;
use function count;
use function file_get_contents;
use function file_put_contents;
use function glob;
use function is_array;
use function is_file;
use function is_string;
use function random_bytes;
use function rename;
use function serialize;
use function sha1;
use function substr;
use function token_get_all;
use function unlink;
use function unserialize;
use const PHP_VERSION_ID;

/**
 * What DeclarationScanner reads of each file, kept across runs under the hash of the content it was read from; each PHP
 * version keeps its own store, as the token ids differ between versions.
 *
 * @phpstan-type Declared array{string|null, string|null, list<string>, string}
 * @phpstan-type Entry array{string, list<Declared>, list<array{string, string}>, list<array{string, string, int}>, list<array{string, int}>}
 * @phpstan-import-type ClassLike from DeclarationScanner
 *
 * @internal
 */
final class HierarchyFactsStore
{

	/** Bumped whenever DeclarationScanner answers differently for the same tokens. */
	public const FORMAT_VERSION = 8;

	private ?string $directory;

	private FileHashes $fileHashes;

	private ?string $codeVersion;

	/** @var array<string, Entry>|null */
	private ?array $stored = null;

	/** @var array<string, Entry> */
	private array $computed = [];

	private int $hashedFiles = 0;

	private int $tokenisedFiles = 0;

	public function __construct(?string $directory = null, ?FileHashes $fileHashes = null, ?string $codeVersion = null)
	{
		$this->directory = $directory;
		$this->fileHashes = $fileHashes ?? new FileHashes();
		$this->codeVersion = $codeVersion;
	}

	/**
	 * @return Entry|null null for a file that does not exist
	 */
	public function factsOf(string $file): ?array
	{
		if ($this->fileHashes->ofContent($file) === '') {
			return null; // @codeCoverageIgnore IO: a listed file vanished before it was hashed
		}

		if ($this->holds($file)) {
			return $this->computed[$file] ?? $this->stored[$file] ?? null;
		}

		$source = @file_get_contents($file);
		if ($source === false) {
			return null; // @codeCoverageIgnore IO: a hashed file cannot be read
		}

		// Silenced: a file written for a newer PHP than the one running the analysis must not print tokeniser notices.
		$this->keep($file, self::entryOf(sha1($source), @token_get_all($source)));

		return $this->computed[$file];
	}

	/** Whether the facts of the file's content are known without tokenising it. */
	public function holds(string $file): bool
	{
		$this->stored ??= $this->read();

		return ($this->computed[$file] ?? $this->stored[$file] ?? [''])[0] === $this->fileHashes->ofContent($file);
	}

	/**
	 * Takes the facts tokenised from the file's content.
	 *
	 * @param Entry $entry
	 */
	public function keep(string $file, array $entry): void
	{
		$this->tokenisedFiles++;
		$this->computed[$file] = $entry;
	}

	/**
	 * The facts of a content under its hash: its class-likes, each with its name, parent and supertypes and the rest
	 * serialized (declaration()), its literal aliases and its test doubles.
	 *
	 * @param array<int, array{0: int, 1: string, 2: int}|string> $tokens
	 * @return Entry
	 */
	public static function entryOf(string $hash, array $tokens): array
	{
		$facts = DeclarationScanner::ofTokens($tokens);
		$classes = [];
		foreach ($facts['classes'] as $class) {
			$classes[] = [$class['name'], $class['parent'], $class['supertypes'], serialize($class)];
		}

		return [$hash, $classes, $facts['aliases'], $facts['doubles'], $facts['unknownDoubles']];
	}

	/**
	 * @return ClassLike
	 */
	public static function declaration(string $serialized): array
	{
		$class = unserialize($serialized, ['allowed_classes' => false]);
		assert(is_array($class));

		// @phpstan-ignore return.type (written by entryOf() under the same format and code version)
		return $class;
	}

	/**
	 * What a build reading the file depends on: its content hash under this store's format, code and PHP version; null
	 * for a file that does not exist.
	 */
	public function versionedHash(string $file): ?string
	{
		$this->hashedFiles++;
		$hash = $this->fileHashes->ofContent($file);

		return $hash === '' ? null : $this->path() . "\0" . $hash;
	}

	public function hashedFiles(): int
	{
		return $this->hashedFiles;
	}

	public function tokenisedFiles(): int
	{
		return $this->tokenisedFiles;
	}

	/** Writes what was computed and lets go of the facts, which the index built from them holds; a later read loads them. */
	public function flush(): void
	{
		$this->stored = null;
		if ($this->computed === [] || $this->directory === null) {
			return;
		}

		$directory = $this->directory;
		StoreDirectory::change($directory, 'hierarchy-facts-' . PHP_VERSION_ID, function () use ($directory): void {
			$this->merge($directory);
		});
	}

	private function merge(string $directory): void
	{
		$entries = $this->read();
		foreach ($this->computed as $file => $entry) {
			$entries[$file] = $entry;
		}

		$this->computed = [];
		foreach ($entries as $file => $_) {
			if (!is_file($file)) {
				unset($entries[$file]);
			}
		}

		$path = $this->path();
		$temporary = $path . '.' . bin2hex(random_bytes(8)) . '.tmp';
		if (@file_put_contents($temporary, serialize($entries)) === false || !@rename($temporary, $path)) {
			// @codeCoverageIgnoreStart IO: the store cannot be written
			@unlink($temporary);

			return;
			// @codeCoverageIgnoreEnd
		}

		$stores = glob($directory . '/hierarchy-facts-' . PHP_VERSION_ID . '-*.ser');
		foreach ($stores === false ? [] : $stores as $other) {
			if ($other !== $path) {
				@unlink($other);
			}
		}
	}

	/**
	 * @return array<string, Entry>
	 */
	private function read(): array
	{
		if ($this->directory === null) {
			return [];
		}

		$contents = @file_get_contents($this->path());
		$entries = $contents === false ? false : @unserialize($contents, ['allowed_classes' => false]);
		if (!is_array($entries)) {
			return [];
		}

		$valid = [];
		foreach ($entries as $file => $entry) {
			if (is_string($file) && is_array($entry) && is_string($entry[0] ?? null) && count($entry) === 5) {
				$valid[$file] = $entry;
			}
		}

		// @phpstan-ignore return.type (written by this class under the same format and code version)
		return $valid;
	}

	private function path(): string
	{
		$this->codeVersion ??= substr(sha1(SourceTreeDigest::of(['Trace/Hierarchy' => __DIR__])), 0, 16);

		return $this->directory . '/hierarchy-facts-' . PHP_VERSION_ID . '-' . self::FORMAT_VERSION . '-'
			. $this->codeVersion . '.ser';
	}

}
