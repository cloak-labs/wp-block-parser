<?php

declare(strict_types=1);

namespace CloakWP\BlockParser\Acf;

use CloakWP\ACF\ConditionalChoices\Bootstrap;
use CloakWP\ACF\Fields\InnerBlocks;

/** @internal Recognize ACF's standard field callbacks for both reuse and deferral. */
final class FieldLoaderHooks
{
  /** Snapshot only the global and type callbacks a known set of controls can run. */
  public static function forControls(array $types): array
  {
    global $wp_filter;
    // ACF forwards this setting to its older export_textdomain hook.
    $hooks = ['acf/settings/l10n_textdomain' => $wp_filter['acf/settings/l10n_textdomain']->callbacks ?? []];
    foreach (['load_fields', 'get_fields', 'load_field', 'get_valid_field', 'validate_field', 'translate_field'] as $hook) {
      $hooks["acf/$hook"] = $wp_filter["acf/$hook"]->callbacks ?? [];
    }
    foreach (array_keys($types) as $type) {
      foreach (['load_field', 'get_valid_field', 'validate_field', 'translate_field'] as $hook) {
        $hooks["acf/$hook/type=$type"] = $wp_filter["acf/$hook/type=$type"]->callbacks ?? [];
      }
    }
    return $hooks;
  }

  /** Skipping a whole subtree requires checking every loader, since we don't know the child types. */
  public static function standardForSubtree(string $decoratedHook): bool
  {
    $hooks = preg_grep('~^acf/(?:load_fields?|get_fields|get_valid_field|validate_field|translate_field)(?:/|$)~',
      array_keys($GLOBALS['wp_filter']));
    foreach ($hooks as $hook) {
      if ($hook !== $decoratedHook && !self::standardCallbacks($hook, $GLOBALS['wp_filter'][$hook]->callbacks)) return false;
    }
    return true;
  }

  public static function standardCallbacks(string $hook, array $priorities): bool
  {
    foreach ($priorities as $callbacks) {
      foreach ($callbacks as $callback) {
        if (!self::standardLoader($hook, $callback['function'])) return false;
      }
    }
    return true;
  }

  private static function standardLoader(string $hook, mixed $fn): bool
  {
    if ($hook === 'acf/load_field') {
      return $fn === '_acf_apply_hook_variations' || $fn === [Bootstrap::class, 'compileField'];
    }
    if ($hook === 'acf/get_valid_field' || $hook === 'acf/translate_field') {
      return $fn === '_acf_apply_hook_variations';
    }
    if ($hook === 'acf/load_fields' || $hook === 'acf/settings/l10n_textdomain') {
      return $fn === '_acf_apply_deprecated_hook';
    }
    if ($hook === 'acf/get_fields') return $fn === [acf_get_field_type('clone'), 'acf_get_fields'];
    if ($hook === 'acf/validate_field') {
      return in_array($fn, ['_acf_apply_hook_variations', 'acf_translate_field', '_acf_apply_deprecated_hook',
        [acf_get_field_type('repeater'), 'validate_any_field'],
        [acf_get_field_type('flexible_content'), 'validate_any_field'],
      ], true) || (is_array($fn) && is_object($fn[0]) && get_class($fn[0]) === 'ACF_Compatibility'
        && $fn[1] === 'validate_field');
    }
    if ($hook === 'acf/load_field/type=flexible_content' && $fn === [InnerBlocks::class, 'loadLayouts']) {
      return true;
    }
    // Name/key callbacks, custom field filters and unknown variations need the full tree.
    if (!is_array($fn) || !is_object($fn[0])
      || !preg_match('~^acf/(load_field|validate_field|translate_field)/type=(.+)$~D', $hook, $match)
    ) return false;
    if ($match[1] === 'validate_field' && get_class($fn[0]) === 'ACF_Compatibility') {
      return str_starts_with($fn[1], 'validate_');
    }
    return $fn[1] === $match[1] && $fn[0] === acf_get_field_type($match[2]);
  }
}
