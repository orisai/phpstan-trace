<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

use PhpParser\Node;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Trait_;
use function array_keys;
use function array_map;
use function array_pop;
use function count;
use function implode;
use function levenshtein;
use function sprintf;
use function strlen;

/**
 * The PHPDoc tags of a package, all under one prefix, and what is checked of every one of them: its name, where it
 * stands and whether it repeats another one.
 */
final class TagRegistry
{

	/** Up to how many tags the tip for an unknown one names all. */
	private const Listed = 3;

	private string $prefix;

	private string $identifierPrefix;

	/** @var array<string, PackageTag> */
	private array $tags = [];

	/**
	 * @param string $prefix e.g. `@orisai-trace-`
	 * @param string $identifierPrefix of the findings common to all the tags, e.g. `orisai.trace`
	 * @param list<PackageTag> $tags
	 */
	public function __construct(string $prefix, string $identifierPrefix, array $tags)
	{
		$this->prefix = $prefix;
		$this->identifierPrefix = $identifierPrefix;
		foreach ($tags as $tag) {
			$this->tags[$tag->getName()] = $tag;
		}
	}

	/**
	 * The tags of every doc comment of a file, unknown ones too.
	 *
	 * @param array<Node> $nodes the statements of the file
	 * @return list<WrittenTag>
	 */
	public function writtenIn(string $file, array $nodes): array
	{
		return WrittenTags::ofFile($file, $nodes, $this->prefix);
	}

	public function knows(string $name): bool
	{
		return isset($this->tags[$name]);
	}

	/**
	 * What is wrong with the name of a written tag, or with what it stands on.
	 *
	 * @param array{int, int}|null $fileDoc the first and the last line of the doc comment describing the file
	 */
	public function check(WrittenTag $written, ?array $fileDoc = null): ?TagViolation
	{
		$tag = $this->tags[$written->getName()] ?? null;
		if ($tag === null) {
			return new TagViolation(
				$this->identifierPrefix . '.unknownTag',
				sprintf('Unknown PHPDoc tag %s.', $written->getName()),
				$this->tip($written->getName()),
			);
		}

		if (!$tag->isEnabled() || self::isOnTarget($tag->getTargets(), $written, $fileDoc)) {
			return null;
		}

		$declaration = $written->getDeclaration();

		return $tag->misplaced(
			$declaration instanceof Trait_ && ($tag->getTargets() & PackageTag::OnClass) !== 0
				? 'a class does not inherit it from the trait ' . $declaration->name
				: null,
		);
	}

	/**
	 * What is wrong with the operands of a tag that is right where it stands and takes none.
	 */
	public function checkOperands(string $name, string $operands): ?TagViolation
	{
		$tag = $this->tags[$name] ?? null;

		return $tag === null || !$tag->isEnabled() || $tag->takesOperands() || $operands === ''
			? null
			: $this->invalid(sprintf("%s takes no operands, '%s' is written.", $name, $operands));
	}

	/**
	 * The tags that repeat another one of their doc comment.
	 *
	 * @param list<WrittenTag> $written the tags of a file that are right where they stand
	 * @return list<array{WrittenTag, TagViolation}>
	 */
	public function repeated(array $written): array
	{
		$groups = [];
		foreach ($written as $tag) {
			$groups[$tag->getDocPosition() . ' ' . $tag->getName()][] = $tag;
		}

		$violations = [];
		foreach ($groups as $group) {
			$tag = $this->tags[$group[0]->getName()] ?? null;
			if ($tag === null || !$tag->isEnabled()) {
				continue;
			}

			$operands = array_map(static fn (WrittenTag $occurrence): string => $occurrence->getOperands(), $group);
			foreach ($tag->repeated($operands) as $index => $violation) {
				$violations[] = [$group[$index], $violation];
			}
		}

		return $violations;
	}

	/**
	 * The one finding of a package on a tag of its own whose operands do not parse.
	 */
	public function invalid(string $message, ?string $tip = null): TagViolation
	{
		return new TagViolation($this->identifierPrefix . '.invalidTag', $message, $tip);
	}

	/**
	 * @param array{int, int}|null $fileDoc
	 */
	private static function isOnTarget(int $targets, WrittenTag $written, ?array $fileDoc): bool
	{
		if (
			($targets & PackageTag::OnFile) !== 0
			&& $fileDoc !== null
			&& $written->getLine() >= $fileDoc[0]
			&& $written->getLine() <= $fileDoc[1]
		) {
			return true;
		}

		$declaration = $written->getDeclaration();
		if ($declaration instanceof ClassMethod) {
			return ($targets & PackageTag::OnMethod) !== 0;
		}

		return $declaration instanceof ClassLike
			&& !$declaration instanceof Trait_
			&& ($targets & PackageTag::OnClass) !== 0;
	}

	private function tip(string $name): ?string
	{
		$names = array_keys($this->tags);
		if (count($names) <= self::Listed) {
			$last = array_pop($names);

			return $names === []
				? sprintf('The tag of this package is %s.', $last)
				: sprintf('The tags of this package are %s and %s.', implode(', ', $names), $last);
		}

		// Within a quarter of the name, a changed letter costing more than one missing.
		$nearest = null;
		$least = (strlen($name) / 4 + 1) * 10 + 0.1;
		foreach ($names as $known) {
			$distance = levenshtein($known, $name, 10, 11, 10);
			if ($distance < $least) {
				$least = $distance;
				$nearest = $known;
			}
		}

		return $nearest === null ? null : sprintf('Did you mean %s?', $nearest);
	}

}
