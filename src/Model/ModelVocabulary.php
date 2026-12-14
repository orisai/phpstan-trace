<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Model;

use PhpParser\Node\Name;
use function in_array;
use function ltrim;
use function strtolower;

/** The functions of functions.php a model may call, recognised by name: the trace runs none of them. */
final class ModelVocabulary
{

	public const MAYBE = 'oriphpstan\trace\model\maybe';

	public const ANY_NAME = 'oriphpstan\trace\model\anyname';

	public const UNREAD = 'oriphpstan\trace\model\unread';

	private const WORDS = [self::MAYBE, self::ANY_NAME, self::UNREAD];

	/**
	 * The word a call of the function name says, null for any other name.
	 *
	 * @return self::MAYBE|self::ANY_NAME|self::UNREAD|null
	 */
	public static function of(Name $called): ?string
	{
		$namespaced = $called->getAttribute('namespacedName');
		foreach ([$namespaced instanceof Name ? $namespaced->toString() : null, $called->toString()] as $name) {
			$word = $name === null ? null : strtolower(ltrim($name, '\\'));
			if ($word !== null && in_array($word, self::WORDS, true)) {
				return $word;
			}
		}

		return null;
	}

}
