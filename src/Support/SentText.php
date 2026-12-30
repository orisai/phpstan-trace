<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

use function base64_decode;
use function base64_encode;
use function is_array;
use function is_string;
use function ord;
use function preg_match;
use function preg_replace;
use function preg_replace_callback;
use function sprintf;
use function strlen;
use function strncmp;
use function substr;

/**
 * Text sent from PHPStan's worker processes, which lose the bytes of a string that is not valid UTF-8.
 */
final class SentText
{

	private const ENCODED = "\0base64:";

	private const VALID = '(?:[\x00-\x7F]|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|\xED[\x80-\x9F][\x80-\xBF]'
		. '|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}'
		. '|\xF4[\x80-\x8F][\x80-\xBF]{2})';

	private function __construct()
	{
	}

	/**
	 * @template T
	 * @param T $data scalars and arrays of them
	 * @return T with every string valid UTF-8, the data itself where it is already
	 */
	public static function encode($data)
	{
		return self::isAsSent($data, true)
			? $data
			: self::changed(
				$data,
				static fn (string $text): string => self::isAsSent($text, true)
					? $text
					: self::ENCODED . base64_encode($text),
			);
	}

	/**
	 * @template T
	 * @param T $data what encode() returned, or an array of it
	 * @return T
	 */
	public static function decode($data)
	{
		return self::isAsSent($data, false)
			? $data
			: self::changed(
				$data,
				static fn (string $text): string => self::isAsSent($text, false)
					? $text
					: (string) base64_decode(substr($text, strlen(self::ENCODED)), true),
			);
	}

	/**
	 * The text as a finding shows it: each byte that is not valid UTF-8 as PHP writes it in a string, `\xE8`.
	 */
	public static function readable(string $text): string
	{
		return preg_match('~~u', $text) === 1
			? $text
			: (string) preg_replace_callback(
				'~' . self::VALID . '(*SKIP)(*FAIL)|.~s',
				static fn (array $byte): string => sprintf('\x%02X', ord($byte[0])),
				$text,
			);
	}

	/**
	 * The text without the bytes that are not valid UTF-8, as PHPStan prints what a worker reported.
	 */
	public static function printable(string $text): string
	{
		return preg_match('~~u', $text) === 1
			? $text
			: (string) preg_replace('~' . self::VALID . '(*SKIP)(*FAIL)|.~s', '', $text);
	}

	/**
	 * @param mixed $data
	 * @param bool $valid whether a string must be valid UTF-8 too
	 */
	private static function isAsSent($data, bool $valid): bool
	{
		if (is_string($data)) {
			return strncmp($data, self::ENCODED, strlen(self::ENCODED)) !== 0
				&& (!$valid || preg_match('~~u', $data) === 1);
		}

		if (is_array($data)) {
			foreach ($data as $key => $value) {
				if (!self::isAsSent($key, $valid) || !self::isAsSent($value, $valid)) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * @template T
	 * @param T $data
	 * @param callable(string): string $change
	 * @return T
	 */
	private static function changed($data, callable $change)
	{
		if (is_array($data)) {
			$changed = [];
			foreach ($data as $key => $value) {
				$changed[is_string($key) ? $change($key) : $key] = self::changed($value, $change);
			}
		} else {
			$changed = is_string($data) ? $change($data) : $data;
		}

		/** @var T $changed */
		return $changed;
	}

}
