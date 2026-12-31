<?php

// Only loaded in the isolated presentation-group tests.
final class acf_field__group
{
  public int $loads = 0;

  public function load_field(array $field): array
  {
    ++$this->loads;
    $field['sub_fields'] = apply_filters('acf/load_fields', [['name' => 'gap']], $field);
    return $field;
  }
}

function acf_get_field_type(string $type): ?acf_field__group
{
  return $type === 'group' ? $GLOBALS['test_group_loader'] : null;
}
