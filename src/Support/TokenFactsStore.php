<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

use function array_keys;
use function bin2hex;
use function count;
use function defined;
use function file_get_contents;
use function file_put_contents;
use function glob;
use function implode;
use function is_array;
use function is_bool;
use function is_file;
use function is_string;
use function ksort;
use function ltrim;
use function preg_match;
use function random_bytes;
use function rename;
use function serialize;
use function sha1;
use function str_replace;
use function strpos;
use function strrpos;
use function strtolower;
use function substr;
use function token_get_all;
use function unlink;
use function unserialize;
use const PHP_VERSION_ID;
use const SORT_STRING;
use const T_CONSTANT_ENCAPSED_STRING;
use const T_NAME_FULLY_QUALIFIED;
use const T_NAME_QUALIFIED;
use const T_NAME_RELATIVE;
use const T_STRING;

/**
 * What a file's tokens say (SourceTokenDigest, ClassLikeDeclarations, DeclarationDigest), kept per file under the hash
 * of the content they were read from; each PHP version keeps its own store, as the token ids differ between versions.
 *
 * @phpstan-type Entry array{string, string, list<array{string, bool}>, string, string|null}
 */
final class TokenFactsStore
{

	/** Bumped whenever one of the facts answers differently for the same tokens. */
	public const FORMAT_VERSION = 2;

	private ?string $directory;

	private FileHashes $fileHashes;

	/** @var array<string, Entry>|null */
	private ?array $stored = null;

	/** @var array<string, Entry> */
	private array $computed = [];

	/** @var array<string, Entry> */
	private array $memo = [];

	private int $tokenisedFiles = 0;

	private ?string $codeVersion;

	public function __construct(?string $directory = null, ?FileHashes $fileHashes = null, ?string $codeVersion = null)
	{
		$this->directory = $directory;
		$this->fileHashes = $fileHashes ?? new FileHashes();
		$this->codeVersion = $codeVersion;
	}

	public function digestOf(string $file): string
	{
		return $this->factsOf($file)[1];
	}

	/**
	 * @return list<array{string, bool}>
	 */
	public function declarationsIn(string $file): array
	{
		return $this->factsOf($file)[2];
	}

	/**
	 * Whether the file names the symbol (lowercased) anywhere in its code: an over-approximation, a name in a namespace or
	 * a use statement counts too.
	 */
	public function mentions(string $file, string $lowercaseName): bool
	{
		return strpos($this->factsOf($file)[3], "\n" . $lowercaseName . "\n") !== false;
	}

	/**
	 * What the file declares, of the content with the hash (DeclarationDigest); DeclarationDigest::NONE where it cannot
	 * tell a change of a body from a change of a declaration, or where the file has another content by now.
	 */
	public function declarationDigestOf(string $file, string $hash): string
	{
		$facts = $this->factsOf($file);
		if ($facts[0] !== $hash) {
			return DeclarationDigest::NONE;
		}

		if ($facts[4] === null) {
			$source = @file_get_contents($file);
			if ($source === false || sha1($source) !== $hash) {
				return DeclarationDigest::NONE; // @codeCoverageIgnore the file changed since its facts were read
			}

			$facts[4] = DeclarationDigest::ofTokens(@token_get_all($source), $facts[3]);
			$this->keep($file, $facts);
			$this->memo[$file] = $facts;
		}

		return $facts[4];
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

		$directory = $this->directory;
		StoreDirectory::change($directory, 'token-facts-' . PHP_VERSION_ID, function () use ($directory): void {
			$this->merge($directory);
		});
	}

	private function merge(string $directory): void
	{
		$entries = $this->read();
		foreach ($this->computed as $file => $entry) {
			$kept = $entries[$file] ?? null;
			if ($kept !== null && $kept[0] === $entry[0]) {
				$entry[4] ??= $kept[4];
			}

			$entries[$file] = $entry;
		}

		$this->computed = [];
		foreach ($entries as $file => $_) {
			if (!is_file($file)) {
				unset($entries[$file]);
			}
		}

		$this->stored = $entries;
		$path = $this->path();
		$temporary = $path . '.' . bin2hex(random_bytes(8)) . '.tmp';
		if (@file_put_contents($temporary, serialize($entries)) === false || !@rename($temporary, $path)) {
			// @codeCoverageIgnoreStart IO: the store cannot be written
			@unlink($temporary);

			return;
			// @codeCoverageIgnoreEnd
		}

		$stores = glob($directory . '/token-facts-' . PHP_VERSION_ID . '-*.ser');
		foreach ($stores === false ? [] : $stores as $other) {
			if ($other !== $path) {
				@unlink($other);
			}
		}
	}

	/** Whether the facts of the file's content are known without tokenising it. */
	public function holds(string $file): bool
	{
		$this->stored ??= $this->read();

		return ($this->computed[$file] ?? $this->stored[$file] ?? [''])[0] === $this->fileHashes->of($file);
	}

	/**
	 * Takes the facts tokenised from the file's content.
	 *
	 * @param Entry $entry
	 *
	 * @internal
	 */
	public function keep(string $file, array $entry): void
	{
		$this->tokenisedFiles++;
		$this->computed[$file] = $entry;
	}

	/**
	 * The facts of a content under its hash, without the digest of its declarations.
	 *
	 * @param array<int, array{0: int, 1: string, 2: int}|string> $tokens
	 * @return Entry
	 *
	 * @internal
	 */
	public static function entryOf(string $hash, array $tokens): array
	{
		return [$hash, SourceTokenDigest::ofTokens($tokens), ClassLikeDeclarations::ofTokens($tokens), self::names(
			$tokens,
		), null];
	}

	/**
	 * @return Entry
	 */
	private function factsOf(string $file): array
	{
		if (isset($this->memo[$file])) {
			return $this->memo[$file];
		}

		if ($this->fileHashes->of($file) === '') {
			return $this->memo[$file] = ['', SourceTokenDigest::MISSING, [], "\n", DeclarationDigest::NONE];
		}

		if ($this->holds($file)) {
			return $this->memo[$file] = $this->computed[$file] ?? $this->stored[$file];
		}

		$source = @file_get_contents($file);
		if ($source === false) {
			return $this->memo[$file] = ['', SourceTokenDigest::MISSING, [], "\n", DeclarationDigest::NONE]; // @codeCoverageIgnore IO: unreadable file
		}

		// Silenced: a file written for a newer PHP than the one running the analysis must not print tokeniser
		// notices; it is read as whatever tokens it yields.
		$this->keep($file, self::entryOf(sha1($source), @token_get_all($source)));

		return $this->memo[$file] = $this->computed[$file];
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
			if (is_string($file) && self::isEntry($entry)) {
				$valid[$file] = $entry;
			}
		}

		return $valid;
	}

	/**
	 * @param mixed $entry
	 * @phpstan-assert-if-true Entry $entry
	 */
	private static function isEntry($entry): bool
	{
		if (!is_array($entry) || count($entry) !== 5) {
			return false; // @codeCoverageIgnore external input: a corrupt store
		}

		if (!is_string($entry[0] ?? null) || !is_string($entry[1] ?? null) || !is_array($entry[2] ?? null)) {
			return false; // @codeCoverageIgnore external input: a corrupt store
		}

		if (!is_string($entry[3] ?? null) || !(($entry[4] ?? null) === null || is_string($entry[4]))) {
			return false; // @codeCoverageIgnore external input: a corrupt store
		}

		$index = 0;
		foreach ($entry[2] as $key => $declaration) {
			if ($key !== $index++ || !is_array($declaration) || count($declaration) !== 2) {
				return false; // @codeCoverageIgnore external input: a corrupt store
			}

			if (!is_string($declaration[0] ?? null) || !is_bool($declaration[1] ?? null)) {
				return false; // @codeCoverageIgnore external input: a corrupt store
			}
		}

		return true;
	}

	/**
	 * @param array<int, array{0: int, 1: string, 2: int}|string> $tokens
	 */
	private static function names(array $tokens): string
	{
		$kinds = [T_STRING => true];
		// PHP 7.4 lexes a qualified name as T_STRING pieces.
		if (defined('T_NAME_QUALIFIED')) {
			$kinds[T_NAME_QUALIFIED] = true;
		}

		if (defined('T_NAME_FULLY_QUALIFIED')) {
			$kinds[T_NAME_FULLY_QUALIFIED] = true;
		}

		if (defined('T_NAME_RELATIVE')) {
			$kinds[T_NAME_RELATIVE] = true;
		}

		$names = [];
		foreach ($tokens as $token) {
			if (!is_array($token)) {
				continue;
			}

			if (isset($kinds[$token[0]])) {
				$name = $token[1];
			} elseif (
				// A string callable or class name reaches reflection too.
				$token[0] === T_CONSTANT_ENCAPSED_STRING
				&& preg_match(
					'~^([\'"])\\\\?([a-z_\\x80-\\xff][\\w\\x80-\\xff\\\\]*)\\1$~i',
					str_replace('\\\\', '\\', $token[1]),
					$match,
				) === 1
			) {
				$name = $match[2];
			} else {
				continue;
			}

			$name = strtolower(ltrim($name, '\\'));
			$names[$name] = true;
			$separator = strrpos($name, '\\');
			if ($separator !== false) {
				$names[substr($name, $separator + 1)] = true;
			}
		}

		ksort($names, SORT_STRING);

		return "\n" . implode("\n", array_keys($names)) . "\n";
	}

	private function path(): string
	{
		$this->codeVersion ??= substr(sha1(SourceTreeDigest::of(['Tracing/Support' => __DIR__])), 0, 16);

		return $this->directory . '/token-facts-' . PHP_VERSION_ID . '-' . self::FORMAT_VERSION . '-' . $this->codeVersion
			. '.ser';
	}

	public function __destruct()
	{
		$this->flush();
	}

}
