<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

use function count;
use function implode;
use function is_array;
use function ltrim;
use function sha1;
use function strncmp;
use function strpos;
use function strtolower;
use const T_CLASS;
use const T_COMMENT;
use const T_CURLY_OPEN;
use const T_DOC_COMMENT;
use const T_DOLLAR_OPEN_CURLY_BRACES;
use const T_DOUBLE_COLON;
use const T_FN;
use const T_FUNCTION;
use const T_HALT_COMPILER;
use const T_INTERFACE;
use const T_LINE;
use const T_NEW;
use const T_TRAIT;
use const T_WHITESPACE;
use const T_YIELD;
use const T_YIELD_FROM;

/**
 * A file's tokens without the bodies of its named functions and methods, but for what PHPStan's reflection tells of a
 * body: two contents of one digest declare the same (docs/internals/declaration-dependencies.md).
 *
 * @internal
 */
final class DeclarationDigest
{

	/** No digest: what a dependent reads of the file may rest on any body in it. */
	public const NONE = '';

	private const Variadic = ['func_get_args' => true, 'func_get_arg' => true, 'func_num_args' => true];

	/** What declares a symbol in a body; before PHP 8.1 the keyword of an enum is a name. */
	private const Declaring = ['define' => true, 'enum' => true];

	private const Attribute = '#[';

	private function __construct()
	{
	}

	/**
	 * @param array<int, array{0: int, 1: string, 2: int}|string> $tokens
	 * @param string $names the lowercased names the tokens spell, without a leading backslash, each between two line ends
	 */
	public static function ofTokens(array $tokens, string $names): string
	{
		// Most files name none of them.
		$told = false;
		foreach (self::Variadic + self::Declaring as $name => $_) {
			$told = $told || strpos($names, "\n" . $name . "\n") !== false;
		}

		$parts = [];
		$bodies = [];
		$previous = 0;
		$count = count($tokens);
		for ($i = 0; $i < $count; $i++) {
			$token = $tokens[$i];
			if (!is_array($token)) {
				if (isset($bodies[$i])) {
					$i = $bodies[$i];
				}

				$parts[] = $token;
				$previous = 0;

				continue;
			}

			[$id, $text, $line] = $token;
			if ($id === T_COMMENT && self::hidesCode($text)) {
				return self::NONE;
			}

			if ($id === T_WHITESPACE || $id === T_COMMENT) {
				continue;
			}

			$parts[] = $text;
			if ($id === T_DOC_COMMENT) {
				continue;
			}

			if ($previous === T_DOUBLE_COLON) {
				$previous = $id;

				continue;
			}

			if ($id === T_HALT_COMPILER || $id === T_TRAIT || ($told && isset(self::Variadic[self::name($text)]))) {
				return self::NONE;
			}

			if (
				$id === T_LINE
				|| ($previous === T_NEW && ($id === T_CLASS || $text === self::Attribute || strtolower(
					$text,
				) === 'readonly'))
			) {
				// The value of the constant; the name of an anonymous class has the line it starts on.
				$parts[] = (string) $line;
			}

			$previous = $id;
			if ($id !== T_FUNCTION) {
				continue;
			}

			$start = self::bodyStart($tokens, $i);
			if ($start === null) {
				continue;
			}

			$body = self::body($tokens, $start, $told);
			if ($body === null) {
				return self::NONE;
			}

			[$end, $facts] = $body;
			if ($facts !== null) {
				$bodies[$start] = $end;
				$parts[] = $facts;
			}
		}

		return sha1(implode("\x1e", $parts));
	}

	/**
	 * @param array<int, array{0: int, 1: string, 2: int}|string> $tokens
	 * @return int|null the position of the body of a named function, null for a closure and without a body
	 */
	private static function bodyStart(array $tokens, int $function): ?int
	{
		$named = false;
		$depth = 0;
		$parameters = false;
		$count = count($tokens);
		for ($i = $function + 1; $i < $count; $i++) {
			$token = $tokens[$i];
			$text = is_array($token) ? $token[1] : $token;
			if (
				is_array($token)
				&& (
					$token[0] === T_WHITESPACE
					|| $token[0] === T_COMMENT
					|| $token[0] === T_DOC_COMMENT
				)
			) {
				continue;
			}

			if (!$named) {
				if ($text === '&') {
					continue;
				}

				if (!is_array($token)) {
					return null;
				}

				$named = true;
			} elseif ($text === '(') {
				$depth++;
				$parameters = true;
			} elseif (!$parameters) {
				return null;
			} elseif ($text === ')') {
				$depth--;
			} elseif ($depth === 0 && $text === '{') {
				return $i;
			} elseif ($depth === 0 && $text === ';') {
				return null;
			}
		}

		return null;
	}

	/**
	 * @param array<int, array{0: int, 1: string, 2: int}|string> $tokens
	 * @param bool $told whether the file names a function telling something of the body it is called in
	 * @return array{int, string|null}|null the position of the closing brace and what the body tells its callers, null for a
	 *     body to be kept; null where the end is not known
	 */
	private static function body(array $tokens, int $start, bool $told): ?array
	{
		$depth = 0;
		$variadic = false;
		$generator = false;
		$nested = false;
		$kept = false;
		$previous = 0;
		$count = count($tokens);
		for ($i = $start; $i < $count; $i++) {
			$token = $tokens[$i];
			if (!is_array($token)) {
				if ($token === '{') {
					$depth++;
				} elseif ($token === '}' && --$depth === 0) {
					if ($kept || ($nested && ($variadic || $generator))) {
						return [$i, null];
					}

					return [$i, ($variadic ? 'variadic' : '') . ($generator ? 'generator' : '')];
				}

				$previous = 0;

				continue;
			}

			[$id, $text] = $token;
			if ($id === T_WHITESPACE || $id === T_DOC_COMMENT) {
				continue;
			}

			if ($id === T_COMMENT) {
				if (self::hidesCode($text)) {
					return null;
				}

				continue;
			}

			if ($id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
				$depth++;
			} elseif ($previous === T_DOUBLE_COLON) {
				// A constant, a method or the name of a class.
				$previous = $id;

				continue;
			} elseif ($id === T_CLASS || $id === T_INTERFACE || $id === T_TRAIT || $id === T_HALT_COMPILER) {
				$kept = true;
			} elseif ($id === T_YIELD || $id === T_YIELD_FROM) {
				$generator = true;
			} elseif ($id === T_FN) {
				$nested = true;
			} elseif ($id === T_FUNCTION) {
				$nested = true;
				$kept = $kept || self::bodyStart($tokens, $i) !== null;
			} elseif ($told) {
				$name = self::name($text);
				$variadic = $variadic || isset(self::Variadic[$name]);
				$kept = $kept || isset(self::Declaring[$name]);
			}

			$previous = $id;
		}

		return null;
	}

	private static function name(string $text): string
	{
		return strtolower(ltrim($text, '\\'));
	}

	/**
	 * Whether the comment is an attribute to a newer PHP, with the code on the rest of its line.
	 */
	private static function hidesCode(string $text): bool
	{
		return strncmp($text, self::Attribute, 2) === 0;
	}

}
