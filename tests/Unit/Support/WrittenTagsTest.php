<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Support;

use OriPhpstan\Trace\Support\WrittenTags;
use PhpParser\Node\Stmt;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;
use function assert;
use function get_class;

final class WrittenTagsTest extends TestCase
{

	public function testATagOpensALineOfADocComment(): void
	{
		self::assertSame(
			[['@orisai-x-one', '', 0]],
			WrittenTags::ofText('/** @orisai-x-one */', '@orisai-x-'),
		);
		self::assertSame(
			[
				['@orisai-x-one', '$a Foo\Bar', 2],
				['@orisai-x-one-more', '', 4],
				['@orisai-x-', '', 5],
				['@orisai-x-two', 'b', 6],
			],
			WrittenTags::ofText(
				"/**\n * Mentions @orisai-x-one.\n * @orisai-x-one  \$a Foo\\Bar \r\n * `@orisai-x-one`\n"
					. "\t@orisai-x-one-more\n * @orisai-x-\n * @orisai-x-two b */",
				'@orisai-x-',
			),
		);
	}

	public function testATagBelongsToTheDeclarationWhoseDocblockItIsIn(): void
	{
		$nodes = (new ParserFactory())->createForNewestSupportedVersion()->parse(<<<'PHP'
<?php
/** @orisai-x-stacked */
/** @orisai-x-class */
#[Attribute]
final class A
{
	/** @orisai-x-constant */
	const B = 1;
	/** @orisai-x-property */
	private $c;
	/** @orisai-x-method */
	public function d(
		/** @orisai-x-parameter */
		$e
	) {
		/** @orisai-x-statement */
		$f = /** @orisai-x-closure */ function () {};
		/* @orisai-x-comment */
	}
}
/** @orisai-x-function */
function g() {}
/** @orisai-x-end */
PHP);
		assert($nodes !== null);
		$tags = [];
		foreach (WrittenTags::ofFile('/no-such-file.php', $nodes, '@orisai-x-') as $tag) {
			$declaration = $tag->getDeclaration();
			$tags[] = [$tag->getName(), $tag->getLine(), $declaration === null ? null : get_class($declaration)];
		}

		self::assertEqualsCanonicalizing([
			['@orisai-x-stacked', 2, null],
			['@orisai-x-class', 3, Stmt\Class_::class],
			['@orisai-x-constant', 7, Stmt\ClassConst::class],
			['@orisai-x-property', 9, Stmt\Property::class],
			['@orisai-x-method', 11, Stmt\ClassMethod::class],
			['@orisai-x-parameter', 13, null],
			['@orisai-x-statement', 16, null],
			['@orisai-x-closure', 17, null],
			['@orisai-x-function', 21, Stmt\Function_::class],
			['@orisai-x-end', 23, null],
		], $tags);
	}

	public function testAFileWithoutThePrefixIsNotWalked(): void
	{
		$nodes = (new ParserFactory())->createForNewestSupportedVersion()->parse(
			"<?php\n/** @orisai-x-one */\n\$a = 1;",
		);
		assert($nodes !== null);

		self::assertSame([], WrittenTags::ofFile(__DIR__ . '/Fixtures/Heir.php', $nodes, '@orisai-x-'));
	}

}
