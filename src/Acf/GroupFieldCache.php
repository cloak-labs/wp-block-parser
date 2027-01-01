<?php

declare(strict_types=1);

namespace CloakWP\BlockParser\Acf;

use CloakWP\AcfPerformance\Core\IndexedAcfFieldStore;

/** @internal Reuse plain local controls only within one ACF block transformer. */
final class GroupFieldCache
{
  private const TYPES = [
    'tab' => 'acf_field_tab',
    'text' => 'acf_field_text',
    'number' => 'acf_field_number',
    'select' => 'acf_field_select',
    'button_group' => 'acf_field_button_group',
    'radio' => 'acf_field_radio',
    'true_false' => 'acf_field_true_false',
    'accordion' => 'acf_field__accordion',
  ];

  /** @var array<int, array<string, array{raw: array, children: list<array>, hooks: array, types: array}>> */
  private array $entries = [];

  public function load(array $field, \ACF_Data $store, int $site, callable $native): array
  {
    $key = $field['key'] ?? null;
    $local = $GLOBALS['acf_stores']['local-fields'] ?? null;
    if (($field['type'] ?? null) !== 'group' || ($field['ID'] ?? null) !== 0 || !empty($field['sub_fields'])
      || !is_string($key) || !str_starts_with($key, 'field_')
      || !($local instanceof IndexedLocalFieldStore || $local instanceof IndexedAcfFieldStore)
      || acf_get_local_store('fields') !== $local
    ) {
      return $native($field);
    }

    // Read the current ordered registry, including fields imported since the last block.
    $raw = $local->query(['parent' => $key]);
    $types = self::controlTypes($raw, $local, $store);
    if (!$types || acf_get_setting('l10n_textdomain')) {
      return $native($field);
    }

    $hooks = self::controlHooks($types);
    $entry = $this->entries[$site][$key] ?? null;
    if ($entry && $entry['raw'] === $raw && $entry['hooks'] === $hooks && $entry['types'] === $types) {
      // Match acf_get_field's writes in order, including duplicate names and tab aliases.
      foreach ($entry['children'] as $child) {
        $store->set($child['key'], $child);
        $store->alias($child['key'], $child['ID'], $child['name']);
      }
      $field['sub_fields'] = $entry['children'];
      return $field;
    }

    foreach ($hooks as $hook => $priorities) {
      if (!PresentationGroups::standardCallbacks($hook, $priorities)) {
        return $native($field);
      }
    }
    $field = $native($field);
    $children = $field['sub_fields'] ?? [];
    if (array_column($children, 'key') === array_keys($raw) && self::plainData($raw) && self::plainData($children)) {
      $this->entries[$site][$key] = compact('raw', 'children', 'hooks', 'types');
    }
    return $field;
  }

  /** Reject mixed groups and any lookup that would resolve through a previous entry or alias. */
  private static function controlTypes(array $raw, \ACF_Data $local, \ACF_Data $store): ?array
  {
    global $wp_filter;
    if (!$raw || isset($wp_filter['all']) || isset($wp_filter['acf/settings/local'])
      || isset($wp_filter['acf/validate_setting']) || isset($wp_filter['acf/settings/l10n'])
    ) {
      return null;
    }
    $types = [];
    foreach ($raw as $key => $row) {
      $type = $row['type'] ?? null;
      $name = $row['name'] ?? '';
      if (!is_string($key) || !str_starts_with($key, 'field_') || ($row['key'] ?? null) !== $key
        || !is_string($type) || !isset(self::TYPES[$type]) || !empty($row['ID']) || isset($row['cloakwp_conditional_choices_id'])
        || isset($store->data[$key]) || isset($store->aliases[$key]) || isset($local->aliases[$key])
        || !is_string($name) || isset($raw[$name])
        || isset($row['_key']) || isset($row['_type']) || !empty($row['_valid'])
        || isset($wp_filter["acf/load_field/key=$key"]) || isset($wp_filter["acf/load_field/name=$name"])
      ) {
        return null;
      }
      if (!isset($types[$type])) {
        $loader = acf_get_field_type($type);
        if (!is_object($loader) || get_class($loader) !== self::TYPES[$type]) {
          return null;
        }
        $types[$type] = $loader->defaults ?? [];
      }
    }
    return $types;
  }

  /** Compare the actual callback lists on each hit, including late changes and legacy hooks. */
  private static function controlHooks(array $types): array
  {
    global $wp_filter;
    // All control types run the global hooks. Only load_field also varies
    // by name and key, both of which controlTypes() has already ruled out.
    $hooks = [];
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

  /** References and mutable objects would also change our copy of the registry. */
  private static function plainData(array $data): bool
  {
    foreach ($data as $key => $value) {
      if (\ReflectionReference::fromArrayElement($data, $key) || is_object($value) || is_resource($value)
        || (is_array($value) && !self::plainData($value))
      ) {
        return false;
      }
    }
    return true;
  }
}
