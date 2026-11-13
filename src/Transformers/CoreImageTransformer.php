<?php

declare(strict_types=1);

namespace CloakWP\BlockParser\Transformers;

use WP_Block;

/**
 * Gutenberg only stores width and height when an image is resized in the editor.
 * Otherwise the intrinsic size lives on the attachment. Keep it off `width`
 * and `height` so layout width stays fluid, and expose it for the image
 * element and aspect ratio.
 */
class CoreImageTransformer extends AbstractBlockSpecificTransformer
{
  protected static string $blockName = 'core/image';

  public function transform(array $block, WP_Block $source, int|null $postId = null): array
  {
    $attrs = $block['attrs'] ?? null;
    if (!is_array($attrs) || !function_exists('wp_get_attachment_image_src')) {
      return $block;
    }
    $hasWidth = isset($attrs['width']) && $attrs['width'] !== '' && $attrs['width'] !== 0;
    $hasHeight = isset($attrs['height']) && $attrs['height'] !== '' && $attrs['height'] !== 0;
    if ($hasWidth && $hasHeight) {
      return $block;
    }

    $id = (int) ($attrs['id'] ?? 0);
    if ($id <= 0) {
      return $block;
    }

    $size = is_string($attrs['sizeSlug'] ?? null) && $attrs['sizeSlug'] !== ''
      ? $attrs['sizeSlug']
      : 'full';
    $image = wp_get_attachment_image_src($id, $size);
    if (!is_array($image)) {
      return $block;
    }

    if (!$hasWidth && !empty($image[1])) {
      $attrs['intrinsicWidth'] = (int) $image[1];
    }
    if (!$hasHeight && !empty($image[2])) {
      $attrs['intrinsicHeight'] = (int) $image[2];
    }

    $block['attrs'] = $attrs;

    return $block;
  }
}
