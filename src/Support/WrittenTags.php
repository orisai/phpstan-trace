<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

use PhpParser\Comment\Doc;
use PhpParser\Node;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use function file_get_contents;
use function is_file;
use function preg_match_all;
use function preg_quote;
use function preg_replace;
use function strpos;
use function substr;
use function substr_count;
use function trim;
use const PREG_OFFSET_CAPTURE;
use const PREG_SET_ORDER;

/**
 * The PHPDoc tags of a package's prefix as written: a tag opens a line of a doc comment, one within a sentence is a
 * mention.
 */
final class WrittenTags
{

	/**
	 * The tags of every doc comment of a file, whatever it stands on.
	 *
	 * @param array<Node> $nodes the statements of the file
	 * @param string $prefix e.g. `@orisai-trace-`
	 * @return list<WrittenTag>
	 */
	public static function ofFile(string $file, array $nodes, string $prefix): array
	{
		if (is_file($file) && strpos((string) file_get_contents($file), $prefix) === false) {
			return [];
		}

		$tags = [];
		$seen = [];
		// Outer nodes come first, so a docblock is of the declaration and not of an attribute or a name in it.
		foreach ((new NodeFinder())->find(
			$nodes,
			static fn (Node $node): bool => $node->getComments() !== [],
		) as $node) {
			$docblock = self::isDeclaration($node) ? $node->getDocComment() : null;
			foreach ($node->getComments() as $comment) {
				if (!$comment instanceof Doc || isset($seen[$comment->getStartFilePos()])) {
					continue;
				}

				$seen[$comment->getStartFilePos()] = true;
				$declaration = $node instanceof Stmt && $comment === $docblock ? $node : null;
				foreach (self::ofText($comment->getText(), $prefix) as [$name, $operands, $line]) {
					$tags[] = new WrittenTag(
						$name,
						$operands,
						$comment->getStartLine() + $line,
						$declaration,
						$comment->getStartFilePos(),
					);
				}
			}
		}

		return $tags;
	}

	/**
	 * The tags of one doc comment.
	 *
	 * @param string $prefix a prefix of tags, or a whole tag, whose longer names are then listed too
	 * @return list<array{string, string, int}> the name, what follows it on its line, the line counted from 0
	 */
	public static function ofText(string $docComment, string $prefix): array
	{
		preg_match_all(
			'~^[^\S\n]*(?:/\*\*+|\*)?[^\S\n]*(' . preg_quote($prefix, '~') . '[\w-]*)([^\n]*)~m',
			$docComment,
			$matches,
			PREG_SET_ORDER | PREG_OFFSET_CAPTURE,
		);

		$tags = [];
		foreach ($matches as $match) {
			$tags[] = [
				$match[1][0],
				trim((string) preg_replace('~\*/[^\n]*$~', '', $match[2][0])),
				substr_count(substr($docComment, 0, $match[1][1]), "\n"),
			];
		}

		return $tags;
	}

	private static function isDeclaration(Node $node): bool
	{
		return $node instanceof Stmt\ClassLike
			|| $node instanceof Stmt\ClassMethod
			|| $node instanceof Stmt\Property
			|| $node instanceof Stmt\ClassConst
			|| $node instanceof Stmt\EnumCase
			|| $node instanceof Stmt\Function_;
	}

}
