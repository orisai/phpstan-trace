<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Support;

use OriPhpstan\Trace\Support\PackageTag;
use OriPhpstan\Trace\Support\TagDefinition;
use OriPhpstan\Trace\Support\TagRegistry;
use OriPhpstan\Trace\Support\TagViolation;
use OriPhpstan\Trace\Support\WrittenTag;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\Interface_;
use PhpParser\Node\Stmt\Trait_;
use PHPUnit\Framework\TestCase;

final class TagRegistryTest extends TestCase
{

	private const Elsewhere = '@orisai-x-tag has no effect: it is read on its targets.';

	/**
	 * @param array{int, int}|null $fileDoc
	 *
	 * @dataProvider providePlaces
	 */
	public function testATagIsMisplacedOnWhatIsNoneOfItsTargets(
		int $targets,
		?Stmt $declaration,
		?array $fileDoc,
		?string $expected
	): void
	{
		$violation = self::registry([self::tag('tag', $targets)])
			->check(new WrittenTag('@orisai-x-tag', '', 5, $declaration), $fileDoc);

		self::assertEquals(
			$expected === null ? null : new TagViolation('orisai.x.area.misplacedTag', $expected),
			$violation,
		);
	}

	/**
	 * @return iterable<string, array{int, Stmt|null, array{int, int}|null, string|null}>
	 */
	public static function providePlaces(): iterable
	{
		$class = PackageTag::OnClass;
		$method = PackageTag::OnMethod;
		$file = PackageTag::OnFile;
		$trait = '@orisai-x-tag has no effect: a class does not inherit it from the trait T.';

		yield 'a class' => [$class, new Class_('C'), null, null];
		yield 'an interface' => [$class, new Interface_('I'), null, null];
		yield 'a class tag in a trait' => [$class | $method, new Trait_('T'), null, $trait];
		yield 'a method tag in a trait' => [$method, new Trait_('T'), null, self::Elsewhere];
		yield 'a class tag on a method' => [$class, new ClassMethod('m'), null, self::Elsewhere];
		yield 'a method' => [$method, new ClassMethod('m'), null, null];
		yield 'a method tag on a class' => [$method, new Class_('C'), null, self::Elsewhere];
		yield 'either on a method' => [$class | $method, new ClassMethod('m'), null, null];
		yield 'a function' => [$class | $method, new Function_('f'), null, self::Elsewhere];
		yield 'a statement' => [$class | $method, null, null, self::Elsewhere];
		yield 'the first line of the file doc' => [$file, null, [5, 7], null];
		yield 'the last line of the file doc' => [$file, null, [3, 5], null];
		yield 'after the file doc' => [$file, null, [2, 4], self::Elsewhere];
		yield 'before the file doc' => [$file, null, [6, 7], self::Elsewhere];
		yield 'a file without a doc' => [$file, null, null, self::Elsewhere];
		yield 'a class tag in the file doc' => [$class, null, [5, 7], self::Elsewhere];
	}

	public function testATagThePackageDoesNotReadNowIsKnownAndNotJudged(): void
	{
		$registry = self::registry([
			new TagDefinition(
				'@orisai-x-tag',
				PackageTag::OnClass,
				PackageTag::Inherited,
				'',
				'orisai.x',
				false,
				false,
			),
		]);

		self::assertTrue($registry->knows('@orisai-x-tag'));
		self::assertNull($registry->check(new WrittenTag('@orisai-x-tag', '', 5, null)));
	}

	/**
	 * @param list<string> $known
	 *
	 * @dataProvider provideUnknown
	 */
	public function testAnUnknownTagIsReportedWithTheOnesMeant(array $known, string $written, ?string $tip): void
	{
		$tags = [];
		foreach ($known as $name) {
			$tags[] = self::tag($name, PackageTag::OnClass);
		}

		$registry = self::registry($tags);

		self::assertFalse($registry->knows('@orisai-x-' . $written));
		self::assertEquals(
			new TagViolation('orisai.x.unknownTag', 'Unknown PHPDoc tag @orisai-x-' . $written . '.', $tip),
			$registry->check(new WrittenTag('@orisai-x-' . $written, '', 1, new Class_('C'))),
		);
	}

	/**
	 * @return iterable<string, array{list<string>, string, string|null}>
	 */
	public static function provideUnknown(): iterable
	{
		yield 'one' => [['a'], 'zzzzzzzzz', 'The tag of this package is @orisai-x-a.'];
		yield 'three' => [
			['a', 'b', 'c'],
			'zzzzzzzzz',
			'The tags of this package are @orisai-x-a, @orisai-x-b and @orisai-x-c.',
		];

		$many = ['form-adds', 'form-choice', 'form-modifier', 'form-wizard'];

		yield 'a near one of many' => [$many, 'form-modifer', 'Did you mean @orisai-x-form-modifier?'];
		yield 'none near' => [$many, 'something-else-entirely', null];
	}

	public function testOnlyARepeatableTagIsInEffectMoreThanOnce(): void
	{
		$tag = self::tag('tag', PackageTag::OnClass);
		$repeatable = new TagDefinition(
			'@orisai-x-tag',
			PackageTag::OnClass,
			PackageTag::AddsUp,
			'',
			'orisai.x.area',
			true,
		);

		self::assertSame([], $tag->repeated(['a']));
		self::assertEquals(
			[
				1 => new TagViolation(
					'orisai.x.area.duplicateTag',
					'@orisai-x-tag is written 3 times in one docblock; only the first is in effect.',
				),
			],
			$tag->repeated(['a', 'a', 'b']),
		);
		self::assertSame([], $repeatable->repeated(['a', 'a', 'b']));
		self::assertSame(PackageTag::AddsUp, $repeatable->getInheritance());
	}

	public function testATagIsRepeatedWithinOneDocCommentOnly(): void
	{
		$off = new TagDefinition(
			'@orisai-x-off',
			PackageTag::OnClass,
			PackageTag::Inherited,
			'',
			'orisai.x',
			false,
			false,
		);
		$registry = self::registry(
			[self::tag('tag', PackageTag::OnClass), self::tag('other', PackageTag::OnClass), $off],
		);
		$second = new WrittenTag('@orisai-x-tag', 'b', 3, null, 10);

		self::assertEquals(
			[
				[
					$second,
					new TagViolation(
						'orisai.x.area.duplicateTag',
						'@orisai-x-tag is written 2 times in one docblock; only the first is in effect.',
					),
				],
			],
			$registry->repeated([
				new WrittenTag('@orisai-x-tag', 'a', 1, null, 10),
				new WrittenTag('@orisai-x-other', '', 2, null, 10),
				$second,
				new WrittenTag('@orisai-x-tag', '', 20, null, 90),
				new WrittenTag('@orisai-x-off', '', 21, null, 90),
				new WrittenTag('@orisai-x-off', '', 22, null, 90),
				new WrittenTag('@orisai-x-unknown', '', 23, null, 90),
				new WrittenTag('@orisai-x-unknown', '', 24, null, 90),
			]),
		);
	}

	public function testATagTakingNoOperandsIsInvalidWithOne(): void
	{
		$registry = self::registry([
			new TagDefinition(
				'@orisai-x-tag',
				PackageTag::OnClass,
				PackageTag::NotInherited,
				'it is read on its targets',
				'orisai.x.area',
				false,
				true,
				false,
			),
		]);

		self::assertNull($registry->checkOperands('@orisai-x-tag', ''));
		self::assertEquals(
			new TagViolation('orisai.x.invalidTag', "@orisai-x-tag takes no operands, 'a b' is written."),
			$registry->checkOperands('@orisai-x-tag', 'a b'),
		);
		self::assertNull($registry->checkOperands('@orisai-x-unknown', 'a b'));
		self::assertNull(
			self::registry([self::tag('tag', PackageTag::OnClass)])->checkOperands('@orisai-x-tag', 'a b'),
		);
	}

	public function testAnUnusedTagIsNamedWithItsOperands(): void
	{
		$tag = self::tag('tag', PackageTag::OnClass);

		self::assertEquals(
			new TagViolation('orisai.x.area.unusedTag', '@orisai-x-tag is unused, no code asks.', 'Remove the tag.'),
			$tag->unused('', 'no code asks'),
		);
		self::assertSame(
			'@orisai-x-tag a b is unused, no code asks.',
			$tag->unused('a b', 'no code asks')->getMessage(),
		);
	}

	private static function tag(string $name, int $targets): TagDefinition
	{
		return new TagDefinition(
			'@orisai-x-' . $name,
			$targets,
			PackageTag::NotInherited,
			'it is read on its targets',
			'orisai.x.area',
		);
	}

	/**
	 * @param list<PackageTag> $tags
	 */
	private static function registry(array $tags): TagRegistry
	{
		return new TagRegistry('@orisai-x-', 'orisai.x', $tags);
	}

}
