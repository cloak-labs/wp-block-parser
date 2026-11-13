<?php

declare(strict_types=1);

namespace CloakWP\BlockParser\Transformers;

abstract class AbstractBlockSpecificTransformer implements BlockSpecificTransformerInterface
{
  protected static string $blockName;

  public static function blockName(): string
  {
    return static::$blockName;
  }
}
