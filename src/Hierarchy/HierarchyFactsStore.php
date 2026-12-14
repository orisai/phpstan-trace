<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Hierarchy;

use OriPhpstan\Trace\Support\FileHashes;
use OriPhpstan\Trace\Support\SourceTreeDigest;
use function array_key_exists;
use function bin2hex;
use function file_get_contents;
use function file_put_contents;
use function glob;
use function is_array;
use function is_dir;
use function is_file;
use function is_string;
use function mkdir;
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
 * @phpstan-import-type Facts from DeclarationScanner
 *
 * @internal
 */
final class HierarchyFactsStore
{

	/** Bumped whenever DeclarationScanner answers differently for the same tokens. */
	public const FORMAT_VERSION = 6;

	private ?string $directory;

	private FileHashes $fileHashes;

	private ?string $codeVersion;

	/** @var array<string, array{string, mixed}>|null */
	private ?array $stored = null;

	/** @var array<string, array{string, Facts}> */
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
	 * @return Facts|null null for a file that does not exist
	 */
	public function factsOf(string $file): ?array
	{
		$this->hashedFiles++;
		$hash = $this->fileHashes->of($file);
		if ($hash === '') {
			return null; // @codeCoverageIgnore IO: a listed file vanished before it was hashed
		}

		if (array_key_exists($file, $this->computed) && $this->computed[$file][0] === $hash) {
			return $this->computed[$file][1];
		}

		$this->stored ??= $this->read();
		$stored = $this->stored[$file] ?? null;
		if ($stored !== null && $stored[0] === $hash && is_array($stored[1])) {
			return self::trusted($stored[1]);
		}

		$source = @file_get_contents($file);
		if ($source === false) {
			return null; // @codeCoverageIgnore IO: a hashed file cannot be read
		}

		$this->tokenisedFiles++;
		// Silenced: a file written for a newer PHP than the one running the analysis must not print tokeniser notices.
		$facts = DeclarationScanner::ofTokens(@token_get_all($source));
		$this->computed[$file] = [sha1($source), $facts];

		return $facts;
	}

	/**
	 * @param array<mixed> $facts
	 * @return Facts
	 */
	private static function trusted(array $facts): array
	{
		// @phpstan-ignore return.type (written by this class under the same format and code version)
		return $facts;
	}

	/** What a build reading the file depends on: its content hash under this store's format, code and PHP version. */
	public function versionedHash(string $file): string
	{
		return $this->path() . "\0" . $this->fileHashes->of($file);
	}

	public function hashedFiles(): int
	{
		return $this->hashedFiles;
	}

	public function tokenisedFiles(): int
	{
		return $this->tokenisedFiles;
	}

	public function flush(): void
	{
		if ($this->computed === [] || $this->directory === null) {
			return;
		}

		$entries = $this->stored ?? $this->read();
		foreach ($this->computed as $file => $entry) {
			$entries[$file] = $entry;
		}

		$this->computed = [];
		foreach ($entries as $file => $_) {
			if (!is_file($file)) {
				unset($entries[$file]);
			}
		}

		$this->stored = $entries;
		if (!is_dir($this->directory) && !@mkdir($this->directory, 0777, true) && !is_dir($this->directory)) {
			return; // @codeCoverageIgnore IO: the store directory cannot be created
		}

		$path = $this->path();
		$temporary = $path . '.' . bin2hex(random_bytes(8)) . '.tmp';
		if (@file_put_contents($temporary, serialize($entries)) === false || !@rename($temporary, $path)) {
			@unlink($temporary); // @codeCoverageIgnore IO: the store cannot be written

			return; // @codeCoverageIgnore IO: the store cannot be written
		}

		$stores = glob($this->directory . '/hierarchy-facts-' . PHP_VERSION_ID . '-*.ser');
		foreach ($stores === false ? [] : $stores as $other) {
			if ($other !== $path) {
				@unlink($other);
			}
		}
	}

	/**
	 * @return array<string, array{string, mixed}>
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
			if (is_string($file) && is_array($entry) && is_string($entry[0] ?? null) && array_key_exists(1, $entry)) {
				$valid[$file] = [$entry[0], $entry[1]];
			}
		}

		return $valid;
	}

	private function path(): string
	{
		$this->codeVersion ??= substr(sha1(SourceTreeDigest::of(['Trace/Hierarchy' => __DIR__])), 0, 16);

		return $this->directory . '/hierarchy-facts-' . PHP_VERSION_ID . '-' . self::FORMAT_VERSION . '-'
			. $this->codeVersion . '.ser';
	}

}
