<?php

declare(strict_types=1);

namespace CloakWP\BlockParser\Tests;

use ACF_Data;
use CloakWP\BlockParser\Acf\GroupFieldCache;
use CloakWP\BlockParser\Acf\LocalFieldIndex;
use CloakWP\BlockParser\Acf\ValueAwareFieldLoading;
use CloakWP\BlockParser\Tests\Support\ParserTestCase;
use CloakWP\BlockParser\Tests\Support\TestEnvironment;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class GroupFieldCacheTest extends ParserTestCase
{
  private const GROUP = ['key' => 'field_grid', 'ID' => 0, 'type' => 'group'];
  private GroupFieldCache $cache;
  private ACF_Data $local;
  private \acf_field__group $loader;

  protected function setUp(): void
  {
    parent::setUp();
    require_once __DIR__ . '/Support/acf-data.php';
    require_once __DIR__ . '/Support/acf-groups.php';
    $this->cache = new GroupFieldCache();
    $GLOBALS['test_group_loader'] = $this->loader = new \acf_field__group();
    $GLOBALS['test_field_types']['number'] = new \acf_field_number();
    $GLOBALS['acf_stores']['fields'] = new ACF_Data();
    $GLOBALS['acf_stores']['local-fields'] = $this->local = new ACF_Data();
    foreach (['field_a', 'field_b'] as $key) {
      $this->local->set($key, ['key' => $key, 'name' => 'gap', 'type' => 'number', 'parent' => 'field_grid']);
    }
    add_filter('cloakwp/block_parser/value_aware_fields', '__return_true');
    add_filter('acf/load_field/type=group', [$this->loader, 'load_field']);
  }

  private function read(bool $reuse = true): array
  {
    return LocalFieldIndex::run(fn() => ValueAwareFieldLoading::run([], static function () {
      $field = apply_filters('acf/load_field/type=group', self::GROUP);
      $store = $GLOBALS['acf_stores']['fields'];
      return [$field['sub_fields'], $store->data, $store->aliases];
    }, groups: $reuse ? $this->cache : null));
  }

  public function testReuseMatchesTheNativeStoreAndAliasOrderAndStaysScoped(): void
  {
    $native = $this->read(false);
    $this->assertSame('field_b', $native[2]['gap']);
    $this->assertSame($native, $this->read());
    $this->assertSame($native, $this->read());
    $this->assertSame(2, $this->loader->loads);
    $this->assertSame([], $GLOBALS['acf_stores']['fields']->data);
    $this->assertSame([], $GLOBALS['acf_stores']['fields']->aliases);
    TestEnvironment::$siteId++;
    $this->read();
    $this->cache = new GroupFieldCache();
    $this->read();
    $this->assertSame(4, $this->loader->loads);
  }

  public function testEditsOrderAndTypeDefaultsInvalidateWarmDefinitions(): void
  {
    $this->read();
    $this->local->data['field_a']['label'] = 'Updated';
    $this->assertSame('Updated', $this->read()[0][0]['label']);
    $this->local->data = array_reverse($this->local->data, true);
    $this->assertSame('field_a', $this->read()[2]['gap']);
    acf_get_field_type('number')->defaults['min'] = 2;
    $this->read();
    $this->read();
    $this->assertSame(4, $this->loader->loads);
  }

  public function testLateFiltersAndTranslatedControlsUseTheNativeLoader(): void
  {
    $original = $this->read();
    $mutate = static fn($field) => ['label' => 'Changed'] + $field;
    add_filter('acf/load_field/key=field_a', $mutate);
    $this->assertSame('Changed', $this->read()[0][0]['label']);
    remove_filter('acf/load_field/key=field_a', $mutate);
    foreach (['all', 'acf/settings/l10n_textdomain', 'acf/settings/export_textdomain', 'acf/load_fields', 'acf/get_fields',
      'acf/load_field/name=gap', 'acf/validate_field/type=number',
      'acf/load_field', 'acf/get_valid_field/type=number', 'acf/translate_field', 'acf/load_field/type=number'] as $hook) {
      $before = $this->loader->loads;
      $identity = static fn($value) => $value;
      add_filter($hook, $identity);
      $this->read();
      remove_filter($hook, $identity);
      $this->assertSame($original, $this->read());
      $this->assertSame($before + 1, $this->loader->loads, $hook);
    }
    $GLOBALS['test_settings']['l10n_textdomain'] = 'test';
    $before = $this->loader->loads;
    $this->read();
    $this->assertSame($before + 1, $this->loader->loads);
  }

  public function testReplacingAStockLoaderOrDisablingTheIndexBypassesWarmControls(): void
  {
    require_once ABSPATH . WPINC . '/class-wp-list-util.php';
    $this->read();
    $stock = acf_get_field_type('number');
    $GLOBALS['test_field_types']['number'] = new \stdClass();
    $this->read();
    $GLOBALS['test_field_types']['number'] = $stock;
    $this->read();
    $this->assertSame(2, $this->loader->loads);
    add_filter('cloakwp/block_parser/index_acf_fields', '__return_false');
    $this->read();
    $this->assertSame(3, $this->loader->loads);
  }

  public function testUnrelatedHooksDoNotDisableReuseButMatchingHooksStillRun(): void
  {
    $mutate = static fn($field) => ['label' => 'Custom'] + $field;
    add_filter('acf/load_field/name=other', $mutate);
    add_filter('acf/load_field/key=field_other', $mutate);
    add_filter('acf/validate_field/type=select', $mutate);
    $expected = $this->read();
    $this->assertSame($expected, $this->read());
    $this->assertSame(1, $this->loader->loads);

    add_filter('acf/load_field/key=field_b', $mutate);
    $this->assertSame('Custom', $this->read()[0][1]['label']);
    $this->assertSame(2, $this->loader->loads);
    remove_filter('acf/load_field/key=field_b', $mutate);
    $this->assertSame($expected, $this->read());
    $this->assertSame(2, $this->loader->loads);
  }

  public function testFailedExpansionLeavesNoPartialEntry(): void
  {
    $before = $GLOBALS['acf_stores']['fields'];
    try {
      LocalFieldIndex::run(fn() => ValueAwareFieldLoading::run([], function () {
        $store = $GLOBALS['acf_stores']['fields'];
        $this->cache->load(self::GROUP, $store, get_current_blog_id(), static function () use ($store) {
          $store->set('field_a', ['label' => 'Partial']);
          throw new \RuntimeException('Interrupted');
        });
      }));
      $this->fail('The loader should have interrupted expansion');
    } catch (\RuntimeException $error) {
      $this->assertSame('Interrupted', $error->getMessage());
    }
    $this->assertSame($before, $GLOBALS['acf_stores']['fields']);
    $this->assertSame([], $before->data);
    $this->assertCount(2, $this->read()[0]);
    $this->assertCount(2, $this->read()[0]);
    $this->assertSame(1, $this->loader->loads);
  }

  public function testDynamicGroupsAndAlreadyLoadedChildrenStayNative(): void
  {
    $row = $this->local->data['field_a'];
    foreach ([['type' => 'flexible_content'], ['type' => 'clone'], ['type' => 'group'], ['ID' => 42],
      ['cloakwp_conditional_choices_id' => 'dynamic'], ['wrapper' => ['mutable' => new \stdClass()]]] as $change) {
      $this->local->set('field_a', $change + $row);
      $before = $this->loader->loads;
      $this->read();
      $this->read();
      $this->assertSame($before + 2, $this->loader->loads);
    }
    $this->local->set('field_a', $row);
    $this->read();
    $before = $this->loader->loads;
    $GLOBALS['acf_stores']['fields']->set('field_b', $row);
    $this->read();
    $this->assertSame($before + 1, $this->loader->loads);
  }
}
