<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

use PHPStan\PhpDocParser\Ast\AbstractNodeVisitor;
use PHPStan\PhpDocParser\Ast\Node;
use PHPStan\PhpDocParser\Ast\NodeTraverser;
use PHPStan\PhpDocParser\Ast\Type\ArrayShapeItemNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\ObjectShapeItemNode;
use PHPStan\PhpDocParser\Lexer\Lexer;
use PHPStan\PhpDocParser\Parser\ConstExprParser;
use PHPStan\PhpDocParser\Parser\ParserException;
use PHPStan\PhpDocParser\Parser\TokenIterator;
use PHPStan\PhpDocParser\Parser\TypeParser;
use PHPStan\PhpDocParser\ParserConfig;
use function preg_match;
use function preg_match_all;
use function preg_replace;
use function strpos;
use function strtolower;

/**
 * The names the types of a PHPDoc's tags hold, as written, the keywords no class can be named left out.
 *
 * @internal
 */
final class PhpDocNames extends AbstractNodeVisitor
{

	private const Keywords = [
		'array' => true,
		'bool' => true,
		'callable' => true,
		'false' => true,
		'float' => true,
		'int' => true,
		'iterable' => true,
		'list' => true,
		'mixed' => true,
		'never' => true,
		'null' => true,
		'object' => true,
		'parent' => true,
		'self' => true,
		'static' => true,
		'string' => true,
		'true' => true,
		'void' => true,
	];

	/** What a tag names before its type, then the text its type starts. */
	private const Tag = '~@(?:'
		. '[\w-]*template[\w-]*\s+\w+\s+(?:of|as)\s'
		. '|[\w-]*import-type\s+\w+\s+from\s'
		. '|[\w-]+-type\s+\w+\s*=?'
		. '|[\w-]+\s'
		. ')\s*([^\s@][^@]*)~';

	/** A type of names alone, `Foo|null`, `?Foo`, `Foo[]`, which needs no parser. */
	private const Plain = '~^\??[a-zA-Z_\\\\][\w\\\\]*(?:\[\])*(?:\|[a-zA-Z_\\\\][\w\\\\]*(?:\[\])*)*(?=\s+[$A-Z]|\s*$)~D';

	private static ?Lexer $lexer = null;

	private static ?TypeParser $parser = null;

	/** @var array<string, bool> */
	private array $names = [];

	/** The key of the shape entered last, a name of the PHPDoc parser too. */
	private ?Node $key = null;

	/** Whether the tag gives what its class declares: `@mixin`, `@extends`, `@phpstan-import-type`. */
	private bool $giving = false;

	private function __construct()
	{
	}

	/**
	 * @return array<string, bool> by name, whether the tag gives what the class declares
	 */
	public static function in(string $comment): array
	{
		$visitor = new self();
		$text = (string) preg_replace('~^\s*(?:/\*\*|\*(?!/))|\*/$~m', '', $comment);
		preg_match_all(self::Tag, $text, $tags);
		foreach ($tags[1] as $index => $stated) {
			$visitor->giving = preg_match(
				'~^@(?:[\w-]*-)?(?:mixin|extends|implements|use|import-type)\s~',
				$tags[0][$index],
			) === 1;
			if (preg_match(self::Plain, $stated, $plain) === 1) {
				preg_match_all('~[\w\\\\]+~', $plain[0], $names);
				foreach ($names[0] as $name) {
					$visitor->name($name);
				}

				continue;
			}

			try {
				$type = self::parser()->parse(new TokenIterator(self::lexer()->tokenize($stated)));
			} catch (ParserException $e) {
				continue;
			}

			(new NodeTraverser([$visitor]))->traverse([$type]);
		}

		return $visitor->names;
	}

	public function enterNode(Node $node): ?Node
	{
		if ($node instanceof ArrayShapeItemNode || $node instanceof ObjectShapeItemNode) {
			$this->key = $node->keyName;
		} elseif (
			$node instanceof IdentifierTypeNode
			&& $node !== $this->key
			&& strpos($node->name, '-') === false
		) {
			$this->name($node->name);
		}

		return null;
	}

	private function name(string $name): void
	{
		if (!isset(self::Keywords[strtolower($name)])) {
			$this->names[$name] = $this->giving || ($this->names[$name] ?? false);
		}
	}

	private static function lexer(): Lexer
	{
		return self::$lexer ??= new Lexer(new ParserConfig([]));
	}

	private static function parser(): TypeParser
	{
		$config = new ParserConfig([]);

		return self::$parser ??= new TypeParser($config, new ConstExprParser($config));
	}

}
