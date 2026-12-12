<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness;

final class MagicBox
{

	/** @var array<string, mixed> */
	private array $data = [];

	public function __construct(Traced $seed)
	{
	}

	/**
	 * @param mixed $value
	 */
	public function __set(string $name, $value): void
	{
		$this->data[$name] = $value;
	}

	/**
	 * @return mixed
	 */
	public function __get(string $name)
	{
		return $this->data[$name] ?? null;
	}

}
