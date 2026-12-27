<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Support;

use OriPhpstan\Trace\Support\CodeDigest;
use Tests\OriPhpstan\Trace\Toolkit\BaseTestCase;
use function str_replace;

/** An edit moving the code of a file keeps the digest, any other edit changes it. */
final class CodeDigestTest extends BaseTestCase
{

	private const Code = <<<'PHP'
<?php
namespace App;

/** @var int $limit */
$text = "a{$limit}"; $other = 1;
switch ($limit) {
	case 1:
		break;
	default:
		run(fn () => 1);
}

if ($limit > 1) { return; }
exit;
PHP;

	/**
	 * @return iterable<string, array{string, string}>
	 */
	public static function provideMovingEdits(): iterable
	{
		yield 'a comment at the end' => ['exit;', "exit;\n// comment"];
		yield 'a comment before a statement' => ['$text =', "// comment\n/* more */ \$text ="];
		yield 'a comment in an expression' => ['> 1', '> /* one */ 1'];
		yield 'a comment after a statement' => ['$other = 1;', '$other = 1; # comment'];
		yield 'a blank line' => ["\n\nif", "\n\n\n\nif"];
		yield 'an indentation' => ["\t\tbreak", '    break'];
	}

	/**
	 * @dataProvider provideMovingEdits
	 */
	public function testAnEditMovingTheCodeKeepsTheDigest(string $code, string $edited): void
	{
		self::assertStringContainsString($code, self::Code);
		self::assertSame(
			CodeDigest::ofSource(self::Code),
			CodeDigest::ofSource(str_replace($code, $edited, self::Code)),
		);
	}

	/**
	 * @return iterable<string, array{string, string}>
	 */
	public static function provideOtherEdits(): iterable
	{
		yield 'the code' => ['> 1', '> 2'];
		yield 'a string' => ['"a{', '"b{'];
		yield 'a PHPDoc' => ['@var int', '@var  int'];
		yield 'a removed PHPDoc' => ['/** @var int $limit */', '/* @var int $limit */'];
		yield 'statements sharing a line no more' => ['; $other', ";\n\$other"];
		yield 'a line break in a comment between them' => ['; $other', "; /*\n*/ \$other"];
		yield 'statements sharing a line' => ["{\n\tcase", '{ case'];
		yield 'a statement of a comment before a case' => ["break;\n", "break; // comment\n"];
		yield 'a statement of a comment before a brace' => ['return; }', 'return; /* comment */ }'];
		yield 'an attribute, a comment before PHP 8' => ['if (', "#[A]\nif ("];
		yield 'a comment that never ends' => ['exit;', 'exit; /* comment'];
		yield 'a PHPDoc that never ends' => ['exit;', 'exit; /** comment'];
		yield 'data after the code' => ['exit;', '__halt_compiler();'];
	}

	/**
	 * @dataProvider provideOtherEdits
	 */
	public function testAnyOtherEditChangesTheDigest(string $code, string $edited): void
	{
		self::assertStringContainsString($code, self::Code);
		self::assertNotSame(
			CodeDigest::ofSource(self::Code),
			CodeDigest::ofSource(str_replace($code, $edited, self::Code)),
		);
	}

	public function testAValueOfALineIsKept(): void
	{
		foreach (['__LINE__', 'new class {}', 'new readonly class {}'] as $value) {
			self::assertNotSame(
				CodeDigest::ofSource('<?php $a = ' . $value . ';'),
				CodeDigest::ofSource("<?php \n\$a = " . $value . ';'),
			);
		}

		self::assertSame(
			CodeDigest::ofSource("<?php\n\$a = A::class;"),
			CodeDigest::ofSource("<?php\n\n\$a = A::class;"),
		);
	}

	public function testAFileWithoutADigest(): void
	{
		self::assertSame(CodeDigest::NONE, CodeDigest::ofSource("<?php a();\n__halt_compiler();data"));
		self::assertSame(CodeDigest::NONE, CodeDigest::ofSource("<?php a();\r\$b = 1;\n"));
		self::assertNotSame(CodeDigest::NONE, CodeDigest::ofSource("<?php a();\r\n\$b = 1;\r\n"));
		self::assertSame(CodeDigest::NONE, CodeDigest::ofSource('<?php a(); /*/'));
	}

}
