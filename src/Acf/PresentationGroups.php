<?php

declare(strict_types=1);

namespace CloakWP\BlockParser\Acf;

use CloakWP\ACF\ConditionalChoices\Bootstrap;
use CloakWP\ACF\Fields\InnerBlocks;

/** @internal Only used inside a private, value-aware field store. */
final class PresentationGroups
{
  private const HOOK = 'acf/load_field/type=group';

  public static function run(
    \ACF_Data $store,
    array $data,
    callable $callback,
    bool $defer,
    ?GroupFieldCache $groups
  ): mixed {
    if (!function_exists('acf_get_field_type') || doing_filter(self::HOOK)) {
      return $callback();
    }
    $group = acf_get_field_type('group');
    $native = [$group, 'load_field'];
    if (!is_object($group) || get_class($group) !== 'acf_field__group'
      || has_filter(self::HOOK, $native) !== 10
      || !self::singleGroupLoader()
    ) {
      return $callback();
    }

    // ACF expands every child inside this callback, before acf/load_fields.
    // Decorate only the stock loader, at its original priority. ACF still
    // validates, filters, aliases and caches the wrapper in its usual order.
    $site = get_current_blog_id();
    $load = static function (array $field) use ($native, $store, $data, $site, $defer, $groups): array {
      if (($GLOBALS['acf_stores']['fields'] ?? null) !== $store || get_current_blog_id() !== $site) {
        return $native($field);
      }
      if ($defer && isset($field['cloakwp_defer_when']) && self::inactive($field, $store->data, $data)
        && self::standardLoaders()
      ) {
        $field['sub_fields'] = apply_filters('acf/load_fields', [], $field);
        return $field;
      }
      return $groups && self::singleGroupLoader() ? $groups->load($field, $store, $site, $native) : $native($field);
    };
    remove_filter(self::HOOK, $native, 10);
    add_filter(self::HOOK, $load, 10);
    try {
      return $callback();
    } finally {
      remove_filter(self::HOOK, $load, 10);
      add_filter(self::HOOK, $native, 10);
    }
  }

  private static function inactive(array $field, array $loaded, array $data): bool
  {
    $choice = $field['cloakwp_defer_when'];
    $name = $field['name'] ?? null;
    $parent = $field['parent'] ?? null;
    $logic = $field['conditional_logic'] ?? null;
    if (!is_string($choice) || $choice === '' || !is_string($name) || $name === ''
      || !is_string($field['key'] ?? null) || !str_starts_with($field['key'], 'field_')
      || !is_string($parent) || !str_starts_with($parent, 'group_')
      || ($field['type'] ?? null) !== 'group' || ($field['ID'] ?? null) !== 0
      || !empty($field['conditions']) || !empty($field['sub_fields'])
      || isset($field['default_value']) || isset($field['value'])
      || !is_array($logic) || count($logic) !== 1 || !is_array($logic[0] ?? null) || count($logic[0]) !== 1
    ) {
      return false;
    }

    // Read the already loaded, filtered sibling. Never force a load out of
    // sequence, infer a missing default, or interpret compound conditions.
    $rule = $logic[0][0] ?? [];
    $key = $rule['field'] ?? null;
    $expected = $rule['value'] ?? null;
    $selector = is_string($key) && str_starts_with($key, 'field_') ? ($loaded[$key] ?? null) : null;
    $input = $selector['name'] ?? null;
    if (!is_string($input) || $input === '' || ($selector['parent'] ?? null) !== $parent
      || ($selector['key'] ?? null) !== $key || ($data['_' . $input] ?? null) !== $key
      || ($data[$input] ?? null) !== $choice || !is_string($expected) || $expected === ''
      || !in_array($selector['type'] ?? null, ['radio', 'button_group', 'select'], true)
      || !empty($selector['multiple']) || !empty($selector['conditional_logic']) || !empty($selector['conditions'])
      || !is_array($selector['choices'] ?? null) || !isset($selector['choices'][$choice], $selector['choices'][$expected])
      || !match ($rule['operator'] ?? null) {
        '==' => $choice !== $expected,
        '!=' => $choice === $expected,
        default => false,
      }
    ) {
      return false;
    }

    // Even a false, zero or empty saved child can override a default.
    foreach ($data as $saved => $_) {
      if (!is_string($saved)) continue;
      $saved = str_starts_with($saved, '_') ? substr($saved, 1) : $saved;
      if ($saved === $name || str_starts_with($saved, $name . '_')) return false;
    }
    return true;
  }

  private static function singleGroupLoader(): bool
  {
    $priorities = $GLOBALS['wp_filter'][self::HOOK]->callbacks ?? [];
    return count($priorities) === 1 && count($priorities[10] ?? []) === 1;
  }

  /** Skipping a whole subtree requires checking every loader, since we don't know the child types. */
  private static function standardLoaders(): bool
  {
    if (!self::singleGroupLoader()) return false;
    $hooks = preg_grep('~^acf/(?:load_fields?|get_fields|get_valid_field|validate_field|translate_field)(?:/|$)~',
      array_keys($GLOBALS['wp_filter']));
    foreach ($hooks as $hook) {
      if ($hook !== self::HOOK && !self::standardCallbacks($hook, $GLOBALS['wp_filter'][$hook]->callbacks)) return false;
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
    if ($hook === 'acf/load_fields') return $fn === '_acf_apply_deprecated_hook';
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
