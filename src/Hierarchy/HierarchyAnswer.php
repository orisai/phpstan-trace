<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Hierarchy;

use function count;
use function in_array;
use function strtolower;

/**
 * What the class hierarchy index knows of one class: where it is declared and what it declares, the classes declared to
 * extend it (production code and test code apart) with what each declares, its test doubles and the test doubles of a
 * class it cannot read.
 * A subclass entry: its kind (DeclarationScanner::CLASS_, ...), `abstract`, its parent as written, where it is declared,
 * its methods (lowercase name => [name, visibility, final, abstract, static]) and constants (name => [visibility,
 * final]) with those of the traits it uses, the properties it may write (DeclarationScanner::WRITES; `*` a dynamic
 * name) and those it accesses (DeclarationScanner::ACCESSES), the traits the index does not know (which may declare or write anything), whether it declares a constructor
 * calling parent::__construct() (null: none declared) and whether constructing it runs the asked class's constructor
 * (every constructor between calls its parent's; an inherited one counts as calling, one from a trait as not).
 * The digest covers everything but the writes and accesses; the writes digest covers them too.
 *
 * @phpstan-type Subclass array{name: string, kind: string, abstract: bool, parent: string|null, file: string, line: int, conditional: bool, methods: array<string, Method>, constants: array<string, Constant>, writes: list<string>, accesses: list<string>, foreignTraits: list<string>, constructor: bool|null, runsConstructor: bool}
 * @phpstan-import-type Method from DeclarationScanner
 * @phpstan-import-type Constant from DeclarationScanner
 */
final class HierarchyAnswer
{

	/** @var list<string> */
	private array $files;

	/** @var Subclass|null */
	private ?array $declaration;

	/** @var list<Subclass> */
	private array $production;

	/** @var list<Subclass> */
	private array $tests;

	/** @var list<array{string, string, int, bool}> */
	private array $doubles;

	/** @var list<array{string, string, int}> */
	private array $unknownDoubles;

	private bool $withTests;

	private string $digest;

	private string $writesDigest;

	/**
	 * @param list<string> $files
	 * @param Subclass|null $declaration
	 * @param list<Subclass> $production
	 * @param list<Subclass> $tests
	 * @param list<array{string, string, int, bool}> $doubles
	 * @param list<array{string, string, int}> $unknownDoubles
	 */
	public function __construct(
		array $files,
		?array $declaration,
		array $production,
		array $tests,
		array $doubles,
		array $unknownDoubles,
		bool $withTests,
		string $digest,
		string $writesDigest
	)
	{
		$this->files = $files;
		$this->declaration = $declaration;
		$this->production = $production;
		$this->tests = $tests;
		$this->doubles = $doubles;
		$this->unknownDoubles = $unknownDoubles;
		$this->withTests = $withTests;
		$this->digest = $digest;
		$this->writesDigest = $writesDigest;
	}

	/**
	 * The files declaring the class (one entry per declaration).
	 *
	 * @return list<string>
	 */
	public function getFiles(): array
	{
		return $this->files;
	}

	/**
	 * The class's own declaration in the shape of a subclass entry, its traits' members included; null unless declared
	 * once.
	 *
	 * @return Subclass|null
	 */
	public function getDeclaration(): ?array
	{
		return $this->declaration;
	}

	/**
	 * @return list<Subclass>
	 */
	public function getProductionSubclasses(): array
	{
		return $this->production;
	}

	/**
	 * Subclasses declared in test code: hand-written test doubles.
	 *
	 * @return list<Subclass>
	 */
	public function getTestSubclasses(): array
	{
		return $this->tests;
	}

	/**
	 * Generated test doubles of the class or of one of its subclasses: file, API, line, whether in test code.
	 *
	 * @return list<array{string, string, int, bool}>
	 */
	public function getDoubles(): array
	{
		return $this->doubles;
	}

	/**
	 * @return list<array{string, string, int}>
	 */
	public function getUnknownDoubles(): array
	{
		return $this->unknownDoubles;
	}

	/**
	 * The subclasses the answer counts: production ones, and the test-declared ones when it counts test code.
	 *
	 * @return list<Subclass>
	 */
	public function getSubclasses(): array
	{
		if (!$this->withTests) {
			return $this->production;
		}

		$all = $this->production;
		foreach ($this->tests as $subclass) {
			$all[] = $subclass;
		}

		return $all;
	}

	/**
	 * The counted subclasses declaring the method, or using a trait the index does not know (which may declare it).
	 *
	 * @return list<Subclass>
	 */
	public function getOverriders(string $method): array
	{
		$lower = strtolower($method);
		$overriders = [];
		foreach ($this->getSubclasses() as $subclass) {
			if (isset($subclass['methods'][$lower]) || $subclass['foreignTraits'] !== []) {
				$overriders[] = $subclass;
			}
		}

		return $overriders;
	}

	/**
	 * The counted subclasses declaring the constant, or using a trait the index does not know (which may declare it).
	 *
	 * @return list<Subclass>
	 */
	public function getRedeclarers(string $constant): array
	{
		$redeclarers = [];
		foreach ($this->getSubclasses() as $subclass) {
			if (isset($subclass['constants'][$constant]) || $subclass['foreignTraits'] !== []) {
				$redeclarers[] = $subclass;
			}
		}

		return $redeclarers;
	}

	/**
	 * The counted subclasses of which an object can exist: concrete classes and enums, anonymous classes included.
	 *
	 * @return list<Subclass>
	 */
	public function getConcreteSubclasses(): array
	{
		$concrete = [];
		foreach ($this->getSubclasses() as $subclass) {
			if (
				!$subclass['abstract']
				&& $subclass['kind'] !== DeclarationScanner::INTERFACE_
				&& $subclass['kind'] !== DeclarationScanner::TRAIT_
			) {
				$concrete[] = $subclass;
			}
		}

		return $concrete;
	}

	/**
	 * The counted subclasses constructing which may skip the class's constructor.
	 *
	 * @return list<Subclass>
	 */
	public function getConstructorSkippers(): array
	{
		$skippers = [];
		foreach ($this->getSubclasses() as $subclass) {
			if (!$subclass['runsConstructor']) {
				$skippers[] = $subclass;
			}
		}

		return $skippers;
	}

	/**
	 * The generated doubles (of the class or a subclass) that may be created without running the constructor: all but
	 * PHPUnit's createTestProxy(), which runs it. Counted or not as getDoubles().
	 *
	 * @return list<array{string, string, int, bool}>
	 */
	public function getConstructorSkippingDoubles(): array
	{
		$skipping = [];
		foreach ($this->doubles as $double) {
			if ($double[1] !== 'createtestproxy') {
				$skipping[] = $double;
			}
		}

		return $skipping;
	}

	/**
	 * The counted subclasses that may write the property (by name, case-sensitive): writing it or a dynamic name, or using
	 * a trait the index does not know. Covered by the writes digest only.
	 *
	 * @return list<Subclass>
	 */
	public function getWriters(string $property): array
	{
		$writers = [];
		foreach ($this->getSubclasses() as $subclass) {
			if (
				in_array($property, $subclass['writes'], true)
				|| in_array('*', $subclass['writes'], true)
				|| $subclass['foreignTraits'] !== []
			) {
				$writers[] = $subclass;
			}
		}

		return $writers;
	}

	/**
	 * The counted subclasses whose code accesses the property at all (by name, case-sensitive; read or written): naming it
	 * or a dynamic name, or using a trait the index does not know. A subclass may change the object a property holds
	 * without writing the property (`$this->form->addText('x')`). Covered by the writes digest only.
	 *
	 * @return list<Subclass>
	 */
	public function getAccessors(string $property): array
	{
		$accessors = [];
		foreach ($this->getSubclasses() as $subclass) {
			if (
				in_array($property, $subclass['accesses'], true)
				|| in_array('*', $subclass['accesses'], true)
				|| $subclass['foreignTraits'] !== []
			) {
				$accessors[] = $subclass;
			}
		}

		return $accessors;
	}

	/** Whether the answer counts test code: test-declared subclasses and generated doubles. */
	public function countsTests(): bool
	{
		return $this->withTests;
	}

	public function isDeclaredOnce(): bool
	{
		return count($this->files) === 1;
	}

	/** Changes whenever anything the answer reports changes, but the properties the subclasses write and access. */
	public function getDigest(): string
	{
		return $this->digest;
	}

	/** Changes whenever anything the answer reports changes, the properties the subclasses write and access included. */
	public function getWritesDigest(): string
	{
		return $this->writesDigest;
	}

}
