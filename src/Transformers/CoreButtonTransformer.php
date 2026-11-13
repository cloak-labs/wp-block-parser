<?php

declare(strict_types=1);

namespace CloakWP\BlockParser\Transformers;

use WP_Block;

/**
 * Button labels are stored as rich text, so saved markup encodes `&` as `&amp;`.
 * Decode the label to the characters entered in the editor. Headless clients
 * render this attribute as a text node.
 */
class CoreButtonTransformer extends AbstractBlockSpecificTransformer
{
  protected static string $blockName = 'core/button';

  public function transform(array $block, WP_Block $source, int|null $postId = null): array
  {
    $text = $block['attrs']['text'] ?? null;
    if (!is_string($text)) {
      return $block;
    }

    $block['attrs']['text'] = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

    return $block;
  }
}
