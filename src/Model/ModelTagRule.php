<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Model;

use OriPhpstan\Trace\Support\FileReplacement;
use OriPhpstan\Trace\Support\WrittenTag;
use OriPhpstan\Trace\Support\WrittenTags;
use PhpParser\Node;
use PhpParser\Node\Stmt\ClassMethod;
use PHPStan\Analyser\Scope;
use PHPStan\Node\FileNode;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use function sprintf;

/**
 * Reports a tag of this package that it does not know, and `@orisai-trace-model-overrides` where no body model reads it.
 *
 * @implements Rule<FileNode>
 */
final class ModelTagRule implements Rule
{

	private BodyModelRegistry $models;

	private ReflectionProvider $reflectionProvider;

	private FileReplacement $replacement;

	public function __construct(
		BodyModelRegistry $models,
		ReflectionProvider $reflectionProvider,
		FileReplacement $replacement
	)
	{
		$this->models = $models;
		$this->reflectionProvider = $reflectionProvider;
		$this->replacement = $replacement;
	}

	public function getNodeType(): string
	{
		return FileNode::class;
	}

	/**
	 * @return list<IdentifierRuleError>
	 */
	public function processNode(Node $node, Scope $scope): array
	{
		$errors = [];
		foreach (WrittenTags::ofFile($scope->getFile(), $node->getNodes(), ModelTag::Prefix) as $tag) {
			if ($tag->getName() !== ModelTag::Overrides) {
				$errors[] = RuleErrorBuilder::message(sprintf('Unknown PHPDoc tag %s.', $tag->getName()))
					->identifier('orisai.trace.unknownTag')
					->tip('The tag of this package is ' . ModelTag::Overrides . '.')
					->line($tag->getLine())
					->build();

				continue;
			}

			$reason = $this->misplacement($tag, $this->replacement->toProject($scope->getFile()));
			if ($reason !== null) {
				$errors[] = RuleErrorBuilder::message(sprintf('%s has no effect: %s.', ModelTag::Overrides, $reason))
					->identifier('orisai.trace.misplacedTag')
					->line($tag->getLine())
					->build();
			}
		}

		return $errors;
	}

	private function misplacement(WrittenTag $tag, string $file): ?string
	{
		$classes = $this->models->describedIn($file);
		$method = $tag->getDeclaration();
		if ($classes === [] || !$method instanceof ClassMethod) {
			return 'it is read on a method of a body model';
		}

		foreach ($classes as $class) {
			if (!$this->reflectionProvider->hasClass($class)) {
				return null;
			}

			$modelled = $this->reflectionProvider->getClass($class);
			if (!$modelled->isFinalByKeyword() && !self::isClosed($modelled, $method->name->toString())) {
				return null;
			}
		}

		return 'nothing overrides ' . $classes[0] . '::' . $method->name->toString() . '()';
	}

	private static function isClosed(ClassReflection $class, string $method): bool
	{
		if (!$class->hasNativeMethod($method)) {
			return false;
		}

		$reflection = $class->getNativeMethod($method);

		return $reflection->isPrivate() || $reflection->isFinalByKeyword()->yes();
	}

}
