<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

use function array_merge;
use function array_search;
use function array_slice;
use function implode;
use function in_array;
use function ltrim;
use function preg_match_all;
use const PREG_SET_ORDER;

/**
 * The names of the PHPDoc tags PHPStan reads the same thing from, prefixed ones included, in its order: of several in
 * one comment the last in the list counts, whatever their order in the comment.
 */
final class PhpDocTags
{

	public const Var = ['var', 'phan-var', 'psalm-var', 'phpstan-var'];

	public const Param = ['param', 'phan-param', 'psalm-param', 'phpstan-param'];

	public const Return = ['return', 'phan-return', 'phan-real-return', 'psalm-return', 'phpstan-return'];

	public const Throws = ['throws', 'phpstan-throws'];

	public const Extends = ['extends', 'phan-extends', 'phan-inherits', 'template-extends', 'phpstan-extends'];

	public const Property = ['property', 'phpstan-property'];

	public const PropertyRead = ['property-read', 'phpstan-property-read'];

	public const PropertyWrite = ['property-write', 'phpstan-property-write'];

	public const Method = ['method', 'phan-method', 'psalm-method', 'phpstan-method'];

	/** Of one prefix, as strong as each other. */
	private const Templates = [
		['template', 'template-covariant', 'template-contravariant'],
		['phan-template'],
		['psalm-template', 'psalm-template-covariant', 'psalm-template-contravariant'],
		['phpstan-template', 'phpstan-template-covariant', 'phpstan-template-contravariant'],
	];

	private function __construct()
	{
	}

	/**
	 * A part of a regular expression matching any of the tags with its `@`.
	 *
	 * @param list<string> $tags
	 */
	public static function pattern(array $tags): string
	{
		return '@(?:' . implode('|', $tags) . ')(?![\w-])';
	}

	/**
	 * How strong the tag is: of two the one with the higher number counts.
	 *
	 * @param string $tag with or without its `@`
	 * @param list<string> $tags
	 * @return int -1 for a tag not in the list
	 */
	public static function rank(string $tag, array $tags): int
	{
		$rank = array_search(ltrim($tag, '@'), $tags, true);

		return $rank === false ? -1 : $rank;
	}

	/**
	 * @param list<string> $tags
	 */
	public static function areIn(string $doc, array $tags): bool
	{
		return self::matches($doc, $tags, '') !== [];
	}

	/**
	 * What follows the tags, the one that counts last.
	 *
	 * @param list<string> $tags
	 * @param string $value pattern delimited by `~`, `$` being the end of a line
	 * @return list<array<string>> the match of each tag, its groups those of the value
	 */
	public static function matches(string $doc, array $tags, string $value): array
	{
		return array_merge(...self::grouped($doc, $tags, $value));
	}

	/**
	 * @param list<string> $tags
	 * @param string $value pattern delimited by `~`, `$` being the end of a line
	 * @return list<list<array<string>>> the matches of each tag name, the one that counts last
	 */
	public static function grouped(string $doc, array $tags, string $value): array
	{
		$groups = [];
		foreach ($tags as $tag) {
			preg_match_all('~' . self::pattern([$tag]) . $value . '~m', $doc, $matches, PREG_SET_ORDER);
			$groups[] = $matches;
		}

		return $groups;
	}

	/**
	 * The template tags: of several of one name the first of the strongest prefix counts.
	 *
	 * @param string $value pattern of what follows the name, delimited by `~`, `$` being the end of a line
	 * @return array<string, array<string>> by the template's name, in the order the comment names them, the match of
	 *     the tag that counts, its groups those of the value
	 */
	public static function templates(string $doc, string $value = ''): array
	{
		preg_match_all(
			'~@(' . implode('|', array_merge(...self::Templates)) . ')(?![\w-])\s+(\w+)' . $value . '~m',
			$doc,
			$matches,
			PREG_SET_ORDER,
		);
		$templates = [];
		$ranks = [];
		foreach ($matches as $match) {
			[$whole, $tag, $name] = $match;
			$rank = self::templateRank($tag);
			if (!isset($ranks[$name]) || $rank > $ranks[$name]) {
				$ranks[$name] = $rank;
				$templates[$name] = [$whole, ...array_slice($match, 3)];
			}
		}

		return $templates;
	}

	private static function templateRank(string $tag): int
	{
		$rank = 0;
		foreach (self::Templates as $i => $tags) {
			if (in_array($tag, $tags, true)) {
				$rank = $i;
			}
		}

		return $rank;
	}

}
