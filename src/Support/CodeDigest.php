<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

use function is_array;
use function preg_match;
use function sha1;
use function strlen;
use function strncmp;
use function strtolower;
use function substr;
use function substr_count;
use function token_get_all;
use const T_CASE;
use const T_CLASS;
use const T_CLOSE_TAG;
use const T_COMMENT;
use const T_DEFAULT;
use const T_DOC_COMMENT;
use const T_ELSE;
use const T_ELSEIF;
use const T_ENDDECLARE;
use const T_ENDFOR;
use const T_ENDFOREACH;
use const T_ENDIF;
use const T_ENDSWITCH;
use const T_ENDWHILE;
use const T_HALT_COMPILER;
use const T_LINE;
use const T_NEW;
use const T_WHITESPACE;

/**
 * A file's code without where it stands: two contents of one digest differ in nothing but plain comments, blank lines
 * and spaces, so the code of both means the same and is in the same order.
 *
 * @internal
 */
final class CodeDigest
{

	/** No digest: an edit of the file cannot be told from an edit of its code. */
	public const NONE = '';

	private const Attribute = '#[';

	/** What ends a list of statements: the parser makes a statement of a comment standing there. */
	private const ListEnds = [
		T_CASE => true,
		T_CLOSE_TAG => true,
		T_DEFAULT => true,
		T_ELSE => true,
		T_ELSEIF => true,
		T_ENDDECLARE => true,
		T_ENDFOR => true,
		T_ENDFOREACH => true,
		T_ENDIF => true,
		T_ENDSWITCH => true,
		T_ENDWHILE => true,
	];

	private function __construct()
	{
	}

	public static function ofSource(string $source): string
	{
		// Such a line end is one to PHP, and none to who counts them by "\n".
		if (preg_match('~\r(?!\n)~', $source) === 1) {
			return self::NONE;
		}

		$code = '';
		$line = 1;
		$broken = false;
		$commented = false;
		$previous = 0;

		// Silenced: a file written for a newer PHP than the one running the analysis must not print tokeniser notices.
		foreach (@token_get_all($source) as $token) {
			[$id, $text] = is_array($token) ? $token : [0, $token];
			$start = $line;
			$line += substr_count($text, "\n");
			if ($id === T_WHITESPACE) {
				$broken = $broken || $line !== $start;

				continue;
			}

			if ($id === T_COMMENT) {
				if (self::hidesCode($text) || !self::isClosed($text)) {
					return self::NONE;
				}

				$broken = $broken || $line !== $start;
				$commented = true;

				continue;
			}

			if ($id === T_HALT_COMPILER) {
				return self::NONE;
			}

			if ($commented && ($text === '}' || isset(self::ListEnds[$id]))) {
				$code .= '/';
			}

			// Whether two parts of the code share a line is kept, which line it is is not.
			$code .= ($broken ? "\n" : ' ') . strlen($text) . ':' . $text;
			// An opening tag takes the line break after it.
			$broken = substr($text, -1) === "\n";
			$commented = false;
			if ($id === T_DOC_COMMENT) {
				continue;
			}

			if (
				$id === T_LINE
				|| ($previous === T_NEW && ($id === T_CLASS || $text === self::Attribute || strtolower(
					$text,
				) === 'readonly'))
			) {
				// The value of the constant; the name of an anonymous class has the line it starts on.
				$code .= '@' . $start;
			}

			$previous = $id;
		}

		return sha1($code);
	}

	/**
	 * Whether the comment ends where the tokeniser says: one open to the end of the file makes the file invalid.
	 */
	public static function isClosed(string $comment): bool
	{
		return strncmp($comment, '/*', 2) !== 0 || (strlen($comment) >= 4 && substr($comment, -2) === '*/');
	}

	/**
	 * Whether the comment is an attribute to a newer PHP, with the code on the rest of its line.
	 */
	private static function hidesCode(string $text): bool
	{
		return strncmp($text, self::Attribute, 2) === 0;
	}

}
