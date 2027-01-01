<?php

// Only loaded in the isolated group tests.
final class acf_field__group
{
  public int $loads = 0;

  public function load_field(array $field): array
  {
    ++$this->loads;
    $children = [['name' => 'gap']];
    if (isset($GLOBALS['acf_stores']['local-fields'])) {
      $children = [];
      $fields = $GLOBALS['acf_stores']['fields'];
      foreach (acf_get_local_store('fields')->query(['parent' => $field['key']]) as $key => $row) {
        $child = apply_filters("acf/load_field/key=$key", $row + ['ID' => 0]);
        $fields->set($key, $child)->alias($key, 0, $child['name']);
        $children[] = $child;
      }
    }
    $field['sub_fields'] = apply_filters('acf/load_fields', $children, $field);
    return $field;
  }
}

final class acf_field_number
{
  public array $defaults = [];
}

function acf_get_field_type(string $type): ?object
{
  return $type === 'group' ? $GLOBALS['test_group_loader'] : ($GLOBALS['test_field_types'][$type] ?? null);
}

function acf_get_local_store(string $type): ACF_Data
{
  return $GLOBALS['acf_stores']["local-$type"];
}

function acf_get_setting(string $key): mixed
{
  return $GLOBALS['test_settings'][$key] ?? null;
}
