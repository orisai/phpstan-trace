<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Support;

use OriPhpstan\Trace\Support\PhpDocTags;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPStan\PhpDoc\PhpDocNodeResolver;
use PHPStan\PhpDoc\ResolvedPhpDocBlock;
use PHPStan\Testing\PHPStanTestCase;
use PHPStan\Type\FileTypeMapper;
use PHPStan\Type\Type;
use PHPStan\Type\VerbosityLevel;
use ReflectionClass;
use function array_column;
use function array_keys;
use function array_map;
use function array_merge;
use function array_reverse;
use function assert;
use function file_get_contents;
use function implode;
use function in_array;
use function preg_match;
use function preg_match_all;
use function sort;
use function sprintf;
use function str_replace;
use function substr;

/**
 * The names and the order are those of PHPStan: a release that reads another tag, or in another order, fails here.
 */
final class PhpDocTagsTest extends PHPStanTestCase
{

	/**
	 * @return iterable<string, array{list<string>, string, string}>
	 */
	public static function provideTags(): iterable
	{
		yield '@var' => [PhpDocTags::Var, 'resolveVarTags', '%s $x'];
		yield '@param' => [PhpDocTags::Param, 'resolveParamTags', '%s $x'];
		yield '@return' => [PhpDocTags::Return, 'resolveReturnTag', '%s'];
		yield '@throws' => [PhpDocTags::Throws, 'resolveThrowsTags', '%s'];
		yield '@extends' => [PhpDocTags::Extends, 'resolveExtendsTags', 'ArrayObject<int,%s>'];
		yield '@property' => [PhpDocTags::Property, 'resolvePropertyTags', '%s $x'];
		yield '@property-read' => [PhpDocTags::PropertyRead, 'resolvePropertyTags', '%s $x'];
		yield '@property-write' => [PhpDocTags::PropertyWrite, 'resolvePropertyTags', '%s $x'];
		yield '@method' => [PhpDocTags::Method, 'resolveMethodTags', '%s x()'];
	}

	/**
	 * @param list<string> $tags
	 *
	 * @dataProvider provideTags
	 */
	public function testPhpstanReadsTheseTags(array $tags, string $method): void
	{
		$resolver = new ReflectionClass(PhpDocNodeResolver::class); // @phpstan-ignore phpstanApi.classConstant
		$source = $resolver->getFileName();
		assert($source !== false);
		$finder = new NodeFinder();
		$nodes = (new ParserFactory())->createForNewestSupportedVersion()->parse(
			(string) file_get_contents($source),
		) ?? [];
		$declared = $finder->findFirst(
			$nodes,
			static fn ($node): bool => $node instanceof ClassMethod && $node->name->name === $method,
		);
		assert($declared instanceof ClassMethod);

		$lists = [];
		foreach ($finder->findInstanceOf([$declared], Foreach_::class) as $foreach) {
			if ($foreach->expr instanceof Array_) {
				$lists[] = array_map(
					static fn (String_ $name): string => substr($name->value, 1),
					$finder->findInstanceOf([$foreach->expr], String_::class),
				);
			}
		}

		$expected = null;
		foreach ($lists as $list) {
			if (in_array($tags[0], $list, true)) {
				$expected = $list;
			}
		}

		self::assertNotNull($expected);
		sort($expected);
		sort($tags);
		self::assertSame($expected, $tags);
	}

	/**
	 * @param list<string> $tags
	 *
	 * @dataProvider provideTags
	 */
	public function testTheStrongestTagIsTheOnePhpstanTakes(array $tags, string $method, string $value): void
	{
		$written = [];
		foreach ($tags as $i => $tag) {
			self::assertSame($i, PhpDocTags::rank($tag, $tags));
			self::assertSame($i, PhpDocTags::rank('@' . $tag, $tags));
			$written[] = ' * @' . $tag . ' ' . sprintf($value, 'Class' . $i);
			foreach ([$written, array_reverse($written)] as $lines) {
				$doc = "/**\n" . implode("\n", $lines) . "\n */";
				$types = array_column(PhpDocTags::matches($doc, $tags, '\s+(\S+)'), 1);
				self::assertSame(sprintf(str_replace([' $x', ' x()'], '', $value), 'Class' . $i), $types[$i] ?? null);
				self::assertSame($types[$i], self::resolved($doc), $doc);
			}
		}
	}

	public function testTheFirstTemplateOfTheStrongestPrefixIsTheOnePhpstanTakes(): void
	{
		$file = __DIR__ . '/Fixtures/PrefixedTemplates/templates.php';
		require_once $file;
		$source = (string) file_get_contents($file);
		self::assertSame(14, preg_match_all('~/\*\*(?:(?!\*/).)+\*/\ninterface (\w+)~s', $source, $matches));
		foreach ($matches[1] as $i => $name) {
			$phpDoc = self::createReflectionProvider()->getClass(
				'Tests\OriPhpstan\Trace\Unit\Support\Fixtures\PrefixedTemplates\\' . $name,
			)->getResolvedPhpDoc();
			self::assertNotNull($phpDoc);
			$taken = $phpDoc->getTemplateTags();
			$templates = PhpDocTags::templates($matches[0][$i], '(?:\s+of\s+(\w+))?');
			self::assertSame(['T', 'Other'], array_keys($taken));
			self::assertSame(['T', 'Other'], array_keys($templates));
			self::assertStringEndsWith(
				'\\' . ($templates['T'][1] ?? ''),
				$taken['T']->getBound()->describe(VerbosityLevel::precise()),
				$matches[0][$i],
			);
		}
	}

	public function testALongerTagIsAnother(): void
	{
		self::assertFalse(PhpDocTags::areIn('/** @param-out int $x */', PhpDocTags::Param));
		self::assertFalse(PhpDocTags::areIn('/** @variable */', PhpDocTags::Var));
		self::assertTrue(PhpDocTags::areIn('/** @phpstan-var int $x */', PhpDocTags::Var));
		self::assertSame(-1, PhpDocTags::rank('variable', PhpDocTags::Var));
		self::assertSame([], PhpDocTags::templates('/** @template-extends Foo */'));

		$pattern = '~' . PhpDocTags::pattern([...PhpDocTags::Return, ...PhpDocTags::Throws]) . '~';
		self::assertSame(1, preg_match($pattern, '/** @phan-real-return int */', $match));
		self::assertSame(['@phan-real-return'], $match);
		self::assertSame(0, preg_match($pattern, '/** @returns int */'));
	}

	private static function phpDoc(string $doc): ResolvedPhpDocBlock
	{
		return self::getContainer()->getByType(FileTypeMapper::class)->getResolvedPhpDoc(
			__FILE__,
			self::class,
			null,
			null,
			$doc,
		);
	}

	/**
	 * The type of the only tag of the comment, as written with names of no namespace.
	 */
	private static function resolved(string $doc): string
	{
		$phpDoc = self::phpDoc($doc);
		$types = [];
		foreach (array_merge($phpDoc->getVarTags(), $phpDoc->getParamTags(), $phpDoc->getExtendsTags()) as $tag) {
			$types[] = $tag->getType();
		}

		foreach ([$phpDoc->getReturnTag(), $phpDoc->getThrowsTag()] as $tag) {
			if ($tag !== null) {
				$types[] = $tag->getType();
			}
		}

		foreach ($phpDoc->getPropertyTags() as $tag) {
			$types[] = $tag->getReadableType() ?? $tag->getWritableType();
		}

		foreach ($phpDoc->getMethodTags() as $tag) {
			$types[] = $tag->getReturnType();
		}

		self::assertCount(1, $types);
		assert($types[0] instanceof Type);

		return str_replace([__NAMESPACE__ . '\\', ', '], ['', ','], $types[0]->describe(VerbosityLevel::precise()));
	}

}
