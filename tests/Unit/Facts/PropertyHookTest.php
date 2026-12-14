<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts;

use OriPhpstan\Trace\Facts\Declaration;
use OriPhpstan\Trace\Facts\StoppingPoint;
use OriPhpstan\Trace\Facts\VariableEffect;
use OriPhpstan\Trace\Facts\VariableEffects;
use PhpParser\Node\PropertyHook;
use PhpParser\Node\Stmt\ClassMethod;
use PHPUnit\Framework\TestCase;
use function array_map;
use function implode;
use function is_string;
use function sprintf;

/** A property hook (PHP 8.4) is a function-like body of its own, declared by the class around it. */
final class PropertyHookTest extends TestCase
{

	use ParsesBodies;

	private const CODE = '<?php
		class C {
			public int $plain { get { return $this->plain * $GLOBALS["factor"]; } set (int $v) { $this->plain = $v; } }
			public int $short { get => $this->short + 1; set => strtolower($value); }
			public function __construct(public string $promoted { set { $copy = $value; $this->promoted = $copy; } }) {}
			abstract public int $abstract { get; }
		}
	';

	public function testHooksAreDeclaredInSourceOrderAfterTheMethodsPromotingTheirProperties(): void
	{
		$effects = VariableEffects::of(self::mainOf(self::CODE));
		self::assertSame(
			[
				'propertyHook plain::get',
				'propertyHook plain::set',
				'propertyHook short::get',
				'propertyHook short::set',
				'method __construct',
				'propertyHook promoted::set',
				'propertyHook abstract::get',
			],
			array_map(
				static function (Declaration $declaration): string {
					$node = $declaration->getNode();
					self::assertNotNull($declaration->getClass());

					return $declaration->getKind() . ' ' . ($node instanceof PropertyHook
						? self::hookName($node)
						: ($node instanceof ClassMethod ? $node->name->toString() : ''));
				},
				$effects->declarations(),
			),
		);
	}

	public function testAHookIsABodyOfItsOwn(): void
	{
		$declarations = VariableEffects::of(self::mainOf(self::CODE))->declarations();
		$described = [];
		foreach ($declarations as $declaration) {
			if ($declaration->getKind() !== Declaration::PROPERTY_HOOK) {
				continue;
			}

			$hook = $declaration->getNode();
			self::assertInstanceOf(PropertyHook::class, $hook);
			$effects = $declaration->effects();
			$described[] = sprintf(
				'%s: %s | %s | stops %s',
				self::hookName($hook),
				implode(
					', ',
					array_map(
						static fn (VariableEffect $effect): string => self::describe($effect),
						$effects->effects(),
					),
				),
				implode(
					', ',
					array_map(
						static fn (VariableEffect $effect): string => self::describe($effect),
						$effects->globals(),
					),
				),
				implode(
					', ',
					array_map(
						static fn (StoppingPoint $stop): string => $stop->getKind(),
						$effects->flow()->stoppingPoints(),
					),
				),
			);
		}

		self::assertSame(
			[
				'plain::get: read $this certain value at $this->plain, read $GLOBALS certain value at $GLOBALS[factor]'
					. ' | global read $factor certain value at $GLOBALS[factor] | stops return, end',
				'plain::set: write $v certain parameter, read $v certain value, writeThrough $this certain assign at $this->plain |  | stops end',
				'short::get: read $this certain value at $this->short |  | stops return',
				'short::set: write $value certain parameter:implicit, read $value possible byReference:function,'
					. ' mayWrite $value possible byReference:function |  | stops end',
				'promoted::set: write $value certain parameter:implicit, read $value certain value, write $copy certain assign,'
					. ' read $copy certain value, writeThrough $this certain assign at $this->promoted |  | stops end',
				'abstract::get:  |  | stops end',
			],
			$described,
		);
	}

	public function testHookBodiesAreComputedOnlyWhenAsked(): void
	{
		$body = self::mainOf(self::CODE);
		$before = VariableEffects::computed();
		$declarations = VariableEffects::of($body)->declarations();
		self::assertSame($before + 1, VariableEffects::computed());
		$hook = $declarations[1]->getNode();
		self::assertInstanceOf(PropertyHook::class, $hook);
		self::assertSame($declarations[1]->effects(), VariableEffects::of($hook));
		self::assertSame($before + 2, VariableEffects::computed());
	}

	private static function hookName(PropertyHook $hook): string
	{
		$property = $hook->getAttribute('propertyName');

		return (is_string($property) ? $property : '') . '::' . $hook->name->toString();
	}

}
