<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

/**
 * What a package says of one of its own PHPDoc tags; TagDefinition is the usual one.
 */
interface PackageTag
{

	public const OnClass = 1;

	public const OnMethod = 2;

	/** The doc comment that describes the file, as the package tells it. */
	public const OnFile = 4;

	/** What does not write the tag has the one of what it extends or overrides; its own replaces it. */
	public const Inherited = 'inherited';

	/** What the tag says is added to what those of the extended classes say. */
	public const AddsUp = 'addsUp';

	/** A tag says nothing of a subclass, an override or another file, which have to repeat it. */
	public const NotInherited = 'notInherited';

	/**
	 * @return string with its `@`
	 */
	public function getName(): string;

	/**
	 * @return int a mask of what the tag is read on
	 */
	public function getTargets(): int;

	/**
	 * @return self::Inherited|self::AddsUp|self::NotInherited
	 */
	public function getInheritance(): string;

	/**
	 * Whether the package reads the tag with its configuration; of one it does not nothing is reported.
	 */
	public function isEnabled(): bool;

	/**
	 * @param string|null $reason why it is not read there, null for a place that is none of its targets
	 */
	public function misplaced(?string $reason): TagViolation;

	/**
	 * Whether something follows the tag; of one that takes nothing an operand is invalid.
	 */
	public function takesOperands(): bool;

	/**
	 * @param list<string> $operands what follows each occurrence of the tag in one doc comment
	 * @return array<int, TagViolation> by the index of the occurrence that repeats another one
	 */
	public function repeated(array $operands): array;

}
