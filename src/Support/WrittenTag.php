<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

use PhpParser\Node\Stmt;

/**
 * One PHPDoc tag opening a line of a doc comment.
 */
final class WrittenTag
{

	private string $name;

	private string $operands;

	private int $line;

	private ?Stmt $declaration;

	private int $docPosition;

	public function __construct(string $name, string $operands, int $line, ?Stmt $declaration, int $docPosition = 0)
	{
		$this->name = $name;
		$this->operands = $operands;
		$this->line = $line;
		$this->declaration = $declaration;
		$this->docPosition = $docPosition;
	}

	/**
	 * @return string the tag as written, with its `@`
	 */
	public function getName(): string
	{
		return $this->name;
	}

	/**
	 * @return string what follows the tag on its line
	 */
	public function getOperands(): string
	{
		return $this->operands;
	}

	public function getLine(): int
	{
		return $this->line;
	}

	/**
	 * @return Stmt|null the class-like, method, property, constant, enum case or function whose docblock it is in
	 */
	public function getDeclaration(): ?Stmt
	{
		return $this->declaration;
	}

	/**
	 * @return int where the doc comment it is in starts in the file
	 */
	public function getDocPosition(): int
	{
		return $this->docPosition;
	}

}
