<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

use function sprintf;

final class TagDefinition implements PackageTag
{

	private string $name;

	private int $targets;

	/** @var self::Inherited|self::AddsUp|self::NotInherited */
	private string $inheritance;

	private string $readOn;

	private string $identifierPrefix;

	private bool $repeatable;

	private bool $enabled;

	/**
	 * @param self::Inherited|self::AddsUp|self::NotInherited $inheritance
	 * @param string $readOn why it has no effect anywhere else, e.g. `it is read on a method`
	 * @param string $identifierPrefix of its findings, e.g. `orisai.trace`
	 * @param bool $repeatable whether each occurrence in one doc comment counts
	 */
	public function __construct(
		string $name,
		int $targets,
		string $inheritance,
		string $readOn,
		string $identifierPrefix,
		bool $repeatable = false,
		bool $enabled = true
	)
	{
		$this->name = $name;
		$this->targets = $targets;
		$this->inheritance = $inheritance;
		$this->readOn = $readOn;
		$this->identifierPrefix = $identifierPrefix;
		$this->repeatable = $repeatable;
		$this->enabled = $enabled;
	}

	public function getName(): string
	{
		return $this->name;
	}

	public function getTargets(): int
	{
		return $this->targets;
	}

	public function getInheritance(): string
	{
		return $this->inheritance;
	}

	public function isEnabled(): bool
	{
		return $this->enabled;
	}

	public function misplaced(?string $reason): TagViolation
	{
		return new TagViolation(
			$this->identifierPrefix . '.misplacedTag',
			sprintf('%s has no effect: %s.', $this->name, $reason ?? $this->readOn),
		);
	}

	public function repeated(int $count): ?TagViolation
	{
		return $count < 2 || $this->repeatable
			? null
			: new TagViolation(
				$this->identifierPrefix . '.duplicateTag',
				sprintf('%s is written %d times in one docblock; only the first is in effect.', $this->name, $count),
			);
	}

}
