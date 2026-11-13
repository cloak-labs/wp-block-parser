<?php

declare(strict_types=1);

namespace CloakWP\BlockParser\Transformers;

use WP_Block;

/**
 * Specializes the parsed output of one block name.
 *
 * CoreBlockTransformer parses every core block, then asks the registry for
 * the transformer registered under that block's name.
 */
interface BlockSpecificTransformerInterface
{
  public static function blockName(): string;

  /**
   * @param array<string, mixed> $block Parsed block (`name`, `type`, `attrs`, and `rendered` when included).
   * @return array<string, mixed>
   */
  public function transform(array $block, WP_Block $source, int|null $postId = null): array;
}
