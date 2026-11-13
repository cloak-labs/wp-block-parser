<?php

declare(strict_types=1);

namespace CloakWP\BlockParser\Transformers;

use InvalidArgumentException;
use ReflectionClass;
use WP_Block;

/**
 * One transformer per block name. A later registration for the same name
 * replaces the earlier class, which is how built-in blocks are overridden.
 */
final class BlockSpecificTransformerRegistry
{
  /** @var array<string, BlockSpecificTransformerInterface> */
  private array $transformers = [];

  /**
   * @param list<class-string<BlockSpecificTransformerInterface>> $classes
   */
  public static function fromClasses(array $classes): self
  {
    $registry = new self();
    foreach ($classes as $class) {
      $registry->register($class);
    }

    return $registry;
  }

  /**
   * @param class-string<BlockSpecificTransformerInterface> $class
   */
  public function register(string $class): void
  {
    if (!is_subclass_of($class, BlockSpecificTransformerInterface::class)) {
      throw new InvalidArgumentException('Block transformer must implement BlockSpecificTransformerInterface.');
    }

    $reflection = new ReflectionClass($class);
    if ($reflection->isAbstract()) {
      throw new InvalidArgumentException('Block transformer must be a concrete class.');
    }

    $name = $class::blockName();
    if ($name === '') {
      throw new InvalidArgumentException('Block transformer must declare a block name.');
    }

    $this->transformers[$name] = new $class();
  }

  /**
   * @param array<string, mixed> $block
   * @return array<string, mixed>
   */
  public function apply(string $blockName, array $block, WP_Block $source, int|null $postId): array
  {
    $transformer = $this->transformers[$blockName] ?? null;
    if ($transformer === null) {
      return $block;
    }

    return $transformer->transform($block, $source, $postId);
  }
}
