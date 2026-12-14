<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

/** Whether the analysed code is a project or a library: PHPStan's projectType, `closed` a project, `open` a library. */
final class PackageType
{

	public const PROJECT = 'project';

	public const LIBRARY = 'library';

	/** @var self::PROJECT|self::LIBRARY */
	private string $type;

	/**
	 * @param 'open'|'closed' $projectType
	 */
	public function __construct(string $projectType)
	{
		$this->type = $projectType === 'closed' ? self::PROJECT : self::LIBRARY;
	}

	/**
	 * @return self::PROJECT|self::LIBRARY
	 */
	public function get(): string
	{
		return $this->type;
	}

}
