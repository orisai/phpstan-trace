<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

use PHPStan\Command\Environment;
use PHPStan\DependencyInjection\Container;
use PHPStan\DependencyInjection\ContainerFactory;
use RuntimeException;
use function array_key_exists;
use function is_array;
use function is_string;
use function ksort;
use function serialize;
use function sha1;

/**
 * The container of the PHPStan process a SpawnedRunner spawns from, as a subprocess builds it again: the arguments of
 * PHPStan's ContainerFactory::create() its command line gave (the analysed paths of the command line, the paths of the
 * configuration, the level, the autoload file, the baseline generated, the files of editor mode), all of them its
 * parameters, and a digest of all its parameters but the environment. The diagnose command of the subprocess builds
 * the container its options give; where that one differs, the subprocess builds this one, and refuses a container
 * whose digest differs.
 *
 * @phpstan-type Arguments array{
 *     currentWorkingDirectory: string,
 *     tmpDir: string,
 *     additionalConfigFiles: list<string>,
 *     analysedPaths: list<string>,
 *     composerAutoloaderProjectPaths: list<string>,
 *     analysedPathsFromConfig: list<string>,
 *     usedLevel: string,
 *     generateBaselineFile: string|null,
 *     cliAutoloadFile: string|null,
 *     singleReflectionFile: string|null,
 *     singleReflectionInsteadOfFile: string|null,
 *     env: array<string, string>,
 * }
 *
 * @internal
 */
final class SpawnedContainer
{

	private const ARGUMENTS = [
		'currentWorkingDirectory',
		'tmpDir',
		'additionalConfigFiles',
		'analysedPaths',
		'composerAutoloaderProjectPaths',
		'analysedPathsFromConfig',
		'usedLevel',
		'generateBaselineFile',
		'cliAutoloadFile',
		'singleReflectionFile',
		'singleReflectionInsteadOfFile',
		'env',
	];

	/** @var Arguments */
	private array $arguments;

	private string $digest;

	/**
	 * @param Arguments $arguments
	 */
	private function __construct(array $arguments, string $digest)
	{
		$this->arguments = $arguments;
		$this->digest = $digest;
	}

	public static function of(Container $container): self
	{
		$arguments = [];
		foreach (self::ARGUMENTS as $name) {
			$arguments[$name] = $container->getParameter($name);
		}

		/** @var Arguments $arguments */
		return new self($arguments, self::digest($container));
	}

	/**
	 * @param array<mixed> $data
	 */
	public static function fromArray(array $data): self
	{
		if (!is_array($data['arguments'] ?? null) || !is_string($data['digest'] ?? null)) {
			throw new RuntimeException('No container in the share.');
		}

		// @phpstan-ignore argument.type (the arguments of() read, as the main process wrote them)
		return new self($data['arguments'], $data['digest']);
	}

	/**
	 * @return array{arguments: Arguments, digest: string}
	 */
	public function toArray(): array
	{
		return ['arguments' => $this->arguments, 'digest' => $this->digest];
	}

	/**
	 * What to put into the environment of this process (null removes a variable) for a process it starts to inherit the
	 * environment the container was built in, which names its compiled class; the variables PHPStan leaves out of a
	 * container stay as they are.
	 *
	 * @return array<string, string|null>
	 */
	public function environmentChanges(): array
	{
		$built = $this->arguments['env'];
		// @phpstan-ignore phpstanApi.method (the environment PHPStan keeps in a container)
		$current = Environment::getCleanedArray();
		$changes = [];
		foreach ($current as $name => $value) {
			if (!array_key_exists($name, $built)) {
				$changes[$name] = null;
			}
		}

		foreach ($built as $name => $value) {
			if (($current[$name] ?? null) !== $value) {
				$changes[$name] = $value;
			}
		}

		return $changes;
	}

	/** In the subprocess: the container of the diagnose command where it is this one, else this one built again. */
	public function boot(Container $container): Container
	{
		if (self::digest($container) === $this->digest) {
			return $container;
		}

		$arguments = $this->arguments;
		$built = (new ContainerFactory($arguments['currentWorkingDirectory']))->create(
			$arguments['tmpDir'],
			$arguments['additionalConfigFiles'],
			$arguments['analysedPaths'],
			$arguments['composerAutoloaderProjectPaths'],
			$arguments['analysedPathsFromConfig'],
			$arguments['usedLevel'],
			$arguments['generateBaselineFile'],
			$arguments['cliAutoloadFile'],
			$arguments['singleReflectionFile'],
			$arguments['singleReflectionInsteadOfFile'],
		);
		if (self::digest($built) !== $this->digest) {
			throw new RuntimeException(
				'The container of the subprocess differs from the container of the main process.',
			);
		}

		return $built;
	}

	private static function digest(Container $container): string
	{
		$parameters = $container->getParameters();
		unset($parameters['env']);
		ksort($parameters);

		return sha1(serialize($parameters));
	}

}
