<?php

declare(strict_types=1);

namespace CloakWP\BlockParser\Tests;

use ACF_Data;
use CloakWP\BlockParser\Acf\ValueAwareFieldLoading;
use CloakWP\BlockParser\Tests\Support\ParserTestCase;
use CloakWP\BlockParser\Tests\Support\TestEnvironment;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PresentationGroupsTest extends ParserTestCase
{
  private const HOOK = 'acf/load_field/type=group';
  private const DATA = ['layout' => 'carousel', '_layout' => 'field_layout'];
  private const GROUP = [
    'ID' => 0, 'name' => 'grid', 'key' => 'field_grid', 'type' => 'group',
    'parent' => 'group_example', 'cloakwp_defer_when' => 'carousel',
    'conditional_logic' => [[['field' => 'field_layout', 'operator' => '!=', 'value' => 'carousel']]],
  ];
  private const CHILDREN = [['name' => 'gap']];

  protected function setUp(): void
  {
    parent::setUp();
    require_once __DIR__ . '/Support/acf-data.php';
    require_once __DIR__ . '/Support/acf-groups.php';
    $GLOBALS['test_group_loader'] = new \acf_field__group();
    $GLOBALS['acf_stores']['fields'] = new ACF_Data();
    $GLOBALS['acf_stores']['fields']->set('field_layout', [
      'key' => 'field_layout', 'name' => 'layout', 'parent' => 'group_example', 'type' => 'radio',
      'choices' => ['grid' => 'Grid', 'carousel' => 'Carousel', 'grid_carousel' => 'Both'],
    ]);
    add_filter('cloakwp/block_parser/value_aware_fields', '__return_true');
    add_filter(self::HOOK, [acf_get_field_type('group'), 'load_field']);
  }

  private function load(array $data = self::DATA, array $field = self::GROUP, bool $enable = true): array
  {
    return ValueAwareFieldLoading::run($data, fn() => apply_filters(self::HOOK, $field), $enable);
  }

  public function testOnlyExplicitInactiveChoiceSkipsChildrenAndPreservesTheWrapper(): void
  {
    $this->assertSame(self::GROUP + ['sub_fields' => []], $this->load());
    $equal = self::GROUP;
    $equal['conditional_logic'][0][0] = ['field' => 'field_layout', 'operator' => '==', 'value' => 'grid'];
    $this->assertSame([], $this->load(field: $equal)['sub_fields']);
    $this->assertSame(0, acf_get_field_type('group')->loads);
    foreach (['grid', 'grid_carousel', 'unrecognized', '', null, ['carousel']] as $layout) {
      $this->assertSame(self::CHILDREN, $this->load(['layout' => $layout] + self::DATA, $equal)['sub_fields']);
    }
    $this->assertSame(self::CHILDREN, $this->load(enable: false)['sub_fields']);
    add_filter('cloakwp/block_parser/value_aware_fields', '__return_false', 20);
    $this->assertSame(self::CHILDREN, $this->load()['sub_fields']);
  }

  public function testSavedValuesReferencesAndUnknownShapesRequireCompleteDefinitions(): void
  {
    $this->assertSame(self::CHILDREN, $this->load(['layout' => 'carousel'])['sub_fields']);
    foreach ([
      ['_layout' => 'field_old'],
      ['grid' => ''], ['grid' => ['gap' => 0]], ['_grid' => 'field_grid'],
      ['grid_gap' => 0], ['grid_gap' => false], ['grid_gap' => ''], ['_grid_gap' => 'field_gap'],
    ] as $extra) {
      $this->assertSame(self::CHILDREN, $this->load($extra + self::DATA)['sub_fields']);
    }
    foreach ([
      ['cloakwp_defer_when' => null], ['default_value' => ['gap' => 2]], ['parent' => 'field_rows'], ['key' => null],
      ['ID' => 123], ['type' => 'repeater'], ['conditions' => ['custom']], ['sub_fields' => self::CHILDREN],
      ['conditional_logic' => []], ['conditional_logic' => [[[], []]]],
      ['conditional_logic' => [...self::GROUP['conditional_logic'], []]],
      ['conditional_logic' => [[['field' => 'field_layout', 'operator' => '==', 'value' => 'carousel']]]],
      ['conditional_logic' => [[['field' => 'field_layout', 'operator' => '==', 'value' => 'removed']]]],
    ] as $extra) {
      $this->assertSame(self::CHILDREN, $this->load(field: $extra + self::GROUP)['sub_fields']);
    }
  }

  public function testCustomSelectorNamesAndChoicesComeFromTheSchema(): void
  {
    $GLOBALS['acf_stores']['fields']->set('field_density', [
      'key' => 'field_density', 'name' => 'card_density', 'parent' => 'group_example',
      'type' => 'select', 'choices' => ['compact' => 'Compact', 'spacious' => 'Spacious'],
    ]);
    $group = [
      'name' => 'extra_spacing', 'cloakwp_defer_when' => 'compact',
      'conditional_logic' => [[['field' => 'field_density', 'operator' => '==', 'value' => 'spacious']]],
    ] + self::GROUP;
    $data = ['card_density' => 'compact', '_card_density' => 'field_density'];
    $this->assertSame([], $this->load($data, $group)['sub_fields']);
    $this->assertSame(self::CHILDREN, $this->load(['card_density' => 'spacious'] + $data, $group)['sub_fields']);
    $this->assertSame(self::CHILDREN, $this->load(['extra_spacing_gap' => 0] + $data, $group)['sub_fields']);
  }

  public function testUsesOnlyAnAlreadyLoadedSingleChoiceSibling(): void
  {
    $store = $GLOBALS['acf_stores']['fields'];
    $selector = $store->data['field_layout'];
    foreach ([
      ['multiple' => true], ['choices' => []], ['key' => 'field_other'], ['type' => 'checkbox'],
      ['parent' => 'group_other'], ['conditions' => [1]], ['conditional_logic' => [1]],
    ] as $extra) {
      $store->set('field_layout', $extra + $selector);
      $this->assertSame(self::CHILDREN, $this->load()['sub_fields']);
    }
    $store->reset();
    $this->assertSame(self::CHILDREN, $this->load()['sub_fields']);
  }

  public function testCustomLoaderOrderAndFieldListChangesArePreserved(): void
  {
    $record = [];
    $filter = static function ($field) use (&$record) {
      $record[] = $field['sub_fields'];
      $field['label'] = 'Filtered';
      return $field;
    };
    add_filter(self::HOOK, $filter, 10);
    $this->assertSame('Filtered', $this->load()['label']);
    $this->assertSame([self::CHILDREN], $record);
    remove_filter(self::HOOK, $filter, 10);
    add_filter('acf/load_fields', static fn($fields) => [...$fields, ['name' => 'extra']]);
    $this->assertSame([...self::CHILDREN, ['name' => 'extra']], $this->load()['sub_fields']);
  }

  public function testChildAndGlobalFiltersKeepTheNativeSubtree(): void
  {
    foreach (['all', 'acf/load_field/key=field_gap', 'acf/load_field/name=gap', 'acf/load_field/type=number',
      'acf/load_field', 'acf/get_fields', 'acf/validate_field', 'acf/validate_field/type=group',
      'acf/get_valid_field', 'acf/get_valid_field/type=number', 'acf/translate_field', 'acf/translate_field/type=number'] as $hook) {
      $filter = static fn($field) => $field;
      add_filter($hook, $filter);
      $this->assertSame(self::CHILDREN, $this->load()['sub_fields'], $hook);
      remove_filter($hook, $filter);
    }
    $this->assertSame([], $this->load()['sub_fields']);
  }

  public function testFiltersRegisteredDuringPreloadingStillSeeTheCompleteGroup(): void
  {
    ValueAwareFieldLoading::run(self::DATA, function () {
      foreach (['acf/load_field/key=field_gap', self::HOOK] as $hook) {
        $filter = static fn($field) => $field;
        add_filter($hook, $filter, 11);
        $this->assertSame(self::CHILDREN, apply_filters(self::HOOK, self::GROUP)['sub_fields']);
        remove_filter($hook, $filter, 11);
        $this->assertSame([], apply_filters(self::HOOK, self::GROUP)['sub_fields']);
      }
    }, true);
  }

  public function testNestedReadsSiteChangesAndExceptionsDoNotLeakTheViewOrHook(): void
  {
    $original = $GLOBALS['acf_stores']['fields'];
    try {
      ValueAwareFieldLoading::run(self::DATA, function () {
        $this->assertSame([], apply_filters(self::HOOK, self::GROUP)['sub_fields']);
        $this->assertSame(self::CHILDREN, $this->load(['layout' => 'grid'] + self::DATA)['sub_fields']);
        TestEnvironment::$siteId++;
        $this->assertSame(self::CHILDREN, apply_filters(self::HOOK, self::GROUP)['sub_fields']);
        TestEnvironment::$siteId--;
        $this->assertSame([], apply_filters(self::HOOK, self::GROUP)['sub_fields']);
        throw new \RuntimeException('formatting failed');
      }, true);
      $this->fail('Expected an exception');
    } catch (\RuntimeException $error) {
      $this->assertSame('formatting failed', $error->getMessage());
    }
    $this->assertSame($original, $GLOBALS['acf_stores']['fields']);
    $this->assertSame(10, has_filter(self::HOOK, [acf_get_field_type('group'), 'load_field']));
    $this->assertSame(self::CHILDREN, apply_filters(self::HOOK, self::GROUP)['sub_fields']);
  }
}
