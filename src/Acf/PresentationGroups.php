<?php

declare(strict_types=1);

namespace CloakWP\BlockParser\Acf;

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
      if (($GLOBALS['acf_stores']['fields'] ?? null) !== $store || get_current_blog_id() !== $site
        || isset($GLOBALS['wp_filter']['all']) || !self::singleGroupLoader()
      ) {
        return $native($field);
      }
      if ($defer && isset($field['cloakwp_defer_when']) && self::inactive($field, $store->data, $data)
        && FieldLoaderHooks::standardForSubtree(self::HOOK)
      ) {
        $field['sub_fields'] = apply_filters('acf/load_fields', [], $field);
        return $field;
      }
      return $groups ? $groups->load($field, $store, $site, $native) : $native($field);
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
}
