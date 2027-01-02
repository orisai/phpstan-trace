<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

use PhpParser\Node;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Trait_;
use function array_keys;
use function array_pop;
use function count;
use function implode;
use function levenshtein;
use function sprintf;
use function strlen;

/**
 * The PHPDoc tags of a package, all under one prefix, and what is checked of every one of them: its name and where it
 * stands.
 */
final class TagRegistry
{

	/** Up to how many tags the tip for an unknown one names all. */
	private const Listed = 3;

	private string $prefix;

	private string $unknownIdentifier;

	/** @var array<string, PackageTag> */
	private array $tags = [];

	/**
	 * @param string $prefix e.g. `@orisai-trace-`
	 * @param list<PackageTag> $tags
	 */
	public function __construct(string $prefix, string $unknownIdentifier, array $tags)
	{
		$this->prefix = $prefix;
		$this->unknownIdentifier = $unknownIdentifier;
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
				$this->unknownIdentifier,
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
