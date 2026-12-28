<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Analyser\ValueDependencyCollector;
use PHPStan\Node\FileNode;
use PHPStan\Rules\Rule;
use function array_keys;

/**
 * Reports nothing: tells PHPStan's result cache the symbols the declarations of the file name that do not exist, for the
 * files depending on them (docs/internals/declaration-dependencies.md#what-is-outside-the-file).
 *
 * @implements Rule<FileNode>
 */
final class AbsentDeclarationsRule implements Rule
{

	private AbsentSymbols $absent;

	private ValueDependencyCollector $collector;

	public function __construct(AbsentSymbols $absent, ValueDependencyCollector $collector)
	{
		$this->absent = $absent;
		$this->collector = $collector;
	}

	public function getNodeType(): string
	{
		return FileNode::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		$named = $this->absent->namesInDeclarationsOf($scope->getFile(), $node->getNodes());
		$absent = $this->absent->among(array_keys($named));
		if ($absent === []) {
			return [];
		}

		$this->collector->enterDeclaration($scope->getFile());
		foreach ($absent as $symbol => $_) {
			[$kind, $name] = NamedSymbols::split($symbol);
			$this->collector->recordMissingSymbol($kind, $name);
		}

		$this->collector->leaveDeclaration();

		return [];
	}

}
