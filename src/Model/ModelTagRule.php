<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Model;

use OriPhpstan\Trace\Support\FileReplacement;
use OriPhpstan\Trace\Support\TagViolation;
use OriPhpstan\Trace\Support\WrittenTag;
use PhpParser\Node;
use PhpParser\Node\Stmt\ClassMethod;
use PHPStan\Analyser\Scope;
use PHPStan\Node\FileNode;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use function assert;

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
		$violations = [];
		$valid = [];
		$tags = ModelTag::registry();
		foreach ($tags->writtenIn($scope->getFile(), $node->getNodes()) as $tag) {
			$violation = $tags->check($tag)
				?? $this->misplacement($tag, $this->replacement->toProject($scope->getFile()))
				?? $tags->checkOperands($tag->getName(), $tag->getOperands());
			if ($violation === null) {
				$valid[] = $tag;
			} else {
				$violations[] = [$tag, $violation];
			}
		}

		$errors = [];
		foreach ([...$violations, ...$tags->repeated($valid)] as [$tag, $violation]) {
			$error = RuleErrorBuilder::message($violation->getMessage())
				->identifier($violation->getIdentifier())
				->line($tag->getLine());
			$tip = $violation->getTip();
			$errors[] = ($tip === null ? $error : $error->tip($tip))->build();
		}

		return $errors;
	}

	private function misplacement(WrittenTag $tag, string $file): ?TagViolation
	{
		$classes = $this->models->describedIn($file);
		$method = $tag->getDeclaration();
		assert($method instanceof ClassMethod);
		if ($classes === []) {
			return ModelTag::definition()->misplaced(null);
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

		return ModelTag::definition()->misplaced(
			'nothing overrides ' . $classes[0] . '::' . $method->name->toString() . '()',
		);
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
