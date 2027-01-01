<?php

declare(strict_types=1);

// wp eval-file tests/Integration/ValueAwareFieldsWordPress.php --use-include --url=<site>
use CloakWP\ACF\{Block, BlockRegistry};
use CloakWP\ACF\Fields\{InnerBlocks, Query};
use CloakWP\BlockParser\Transformers\ACFBlockTransformer;
use CloakWP\BlockParser\Acf\ValueAwareFieldLoading;
use Extended\ACF\ConditionalLogic;
use Extended\ACF\Fields\{Group, Number, RadioButton, Repeater, Select, Tab, Text};
use Extended\ACF\Location;

if (!function_exists('acf_get_field')) {
  throw new RuntimeException('Run through WP-CLI with ACF and CloakWP active.');
}
$checks = 0;
$same = static function ($expected, $actual, string $message) use (&$checks): void {
  if ($expected !== $actual) {
    throw new RuntimeException($message . ': ' . var_export([$expected, $actual], true));
  }
  $checks++;
};

foreach (['child', 'other'] as $suffix) {
BlockRegistry::getInstance()->addBlock(new class($suffix) extends Block {
  public function __construct(private string $suffix) {}

  public function getFieldGroupSettings(): array
  {
    return [
      'name' => 'acf/value-aware-' . $this->suffix, 'key' => 'block_value_aware_' . $this->suffix,
      'title' => 'Value-aware child',
      'fields' => [Text::make('Title'), Number::make('Count')],
    ];
  }
});
}
$queryCalls = 0;
$settings = register_extended_field_group([
  'title' => 'Value-aware test', 'key' => 'value_aware_test',
  'location' => [Location::where('block', 'acf/value-aware-container')],
  'fields' => [
    Group::make('Grid')->fields([
      Text::make('Label'),
      InnerBlocks::make('Blocks')->include(['acf/value-aware-child', 'acf/value-aware-other']),
    ]),
    Repeater::make('Entries')->fields([
      InnerBlocks::make('Blocks')->include(['acf/value-aware-child', 'acf/value-aware-other']),
    ]),
    Query::make()->postType('page')->withLimit(1, 1)->into('items')
      ->resolveUsing(static function () use (&$queryCalls): array {
        $queryCalls++;
        return [(object) ['ID' => 123]];
      })
      ->mapUsing(static fn($post): array => ['id' => $post->ID]),
    InnerBlocks::make('Unused')->include(['acf/value-aware-child', 'acf/value-aware-other']),
    InnerBlocks::make('Eager')->include(['acf/value-aware-child', 'acf/value-aware-other'])->lazyLayouts(false),
  ],
]);
[$grid, $entries] = $settings['fields'];
[$label, $blocks] = $grid['sub_fields'];
$entryBlocks = $entries['sub_fields'][0];
$unused = $settings['fields'][3];
$definitions = [];
add_filter('cloakwp/block/data', static function ($parsed, $fields) use (&$definitions) {
  $definitions = $fields;
  return $parsed;
}, 10, 2);
register_block_type('acf/value-aware-container', ['attributes' => ['data' => ['type' => 'object']]]);
$transform = static fn(array $data): array => (new ACFBlockTransformer())->transform(new WP_Block([
  'blockName' => 'acf/value-aware-container', 'attrs' => ['data' => $data], 'innerBlocks' => [],
  'innerHTML' => '', 'innerContent' => [],
]), 3);

$original = acf_get_store('fields');
$originalData = $original->get();
$originalAliases = $original->aliases;
$data = [
  'grid' => '', '_grid' => $grid['key'],
  'grid_label' => 'A grid', '_grid_label' => $label['key'],
  'grid_blocks' => [], '_grid_blocks' => $blocks['key'],
];
$empty = $transform($data);
$same('A grid', $empty['data']['grid']['label'], 'Flattened group value changed');
$same([['id' => 123]], $empty['data']['items'], 'Omitted Query defaults were not discovered');
$same(1, $queryCalls, 'Omitted Query did not run');
$same([], acf_get_local_field($blocks['key'])['layouts'], 'Empty group InnerBlocks expanded');
$same([], acf_get_local_field($entryBlocks['key'])['layouts'], 'Omitted repeater InnerBlocks expanded');
$same($original, acf_get_store('fields'), 'Normal field cache was replaced');
$same($originalData, $original->get(), 'Partial definitions escaped into the normal cache');
$same($originalAliases, $original->aliases, 'Normal aliases changed');
$same([], acf_get_local_field($unused['key'])['layouts'], 'Unused root InnerBlocks expanded');
$same([], $definitions[0]['sub_fields'][1]['layouts'], 'Empty group exposed full layouts to the parser');
$same(2, count($definitions[4]['layouts']), 'Eager field opt-out was ignored');

// Reuse the same field key in a later populated block in this request.
$data['grid_blocks'] = ['acf/value-aware-child'];
$data['grid_blocks_0_title'] = 'Hello';
$data['grid_blocks_0_count'] = '0';
// A saved Gutenberg row also contains each child's field-key reference.
$children = ValueAwareFieldLoading::run($data, static fn() => acf_get_field($blocks['key'])['layouts'][0]['sub_fields']);
$data['_grid_blocks_0_title'] = $children[0]['key'];
$data['_grid_blocks_0_count'] = $children[1]['key'];
$populated = $transform($data);
$same('acf/value-aware-child', $populated['data']['grid']['blocks'][0]['name'], 'A later populated field lost its layout');
$same('Hello', $populated['data']['grid']['blocks'][0]['data']['title'], 'Nested title changed');
$same('0', $populated['data']['grid']['blocks'][0]['data']['count'], 'Nested zero changed');
$same(1, count(acf_get_local_field($blocks['key'])['layouts']), 'Populated group layouts were not imported');
$same([], acf_get_local_field($entryBlocks['key'])['layouts'], 'An unrelated field expanded');
$same($originalData, $original->get(), 'Populated parsing changed the normal field cache');

// Imported layouts must still be skipped in a subsequent empty occurrence.
$emptyData = ['grid' => '', '_grid' => $grid['key'],
  'grid_label' => 'Another grid', '_grid_label' => $label['key']];
$emptyAgain = $transform($emptyData);
$same('Another grid', $emptyAgain['data']['grid']['label'], 'Later empty group lost its ordinary fields');
$same([], $definitions[0]['sub_fields'][1]['layouts'], 'An already imported empty field expanded again');

// A repeater shares one child definition across its empty and populated rows.
$data['entries'] = 2;
$data['_entries'] = $entries['key'];
$data['entries_0_blocks'] = [];
$data['_entries_0_blocks'] = $entryBlocks['key'];
$data['entries_1_blocks'] = ['acf/value-aware-child'];
$data['_entries_1_blocks'] = $entryBlocks['key'];
$data['entries_1_blocks_0_title'] = 'Second row';
$data['entries_1_blocks_0_count'] = '7';
$children = ValueAwareFieldLoading::run($data, static fn() => acf_get_field($entryBlocks['key'])['layouts'][0]['sub_fields']);
$data['_entries_1_blocks_0_title'] = $children[0]['key'];
$data['_entries_1_blocks_0_count'] = $children[1]['key'];
$mixed = $transform($data);
$same('Second row', $mixed['data']['entries'][1]['blocks'][0]['data']['title'], 'A populated repeater row was skipped');
$same('7', $mixed['data']['entries'][1]['blocks'][0]['data']['count'], 'Repeater formatting changed');
$same(1, count(acf_get_local_field($entryBlocks['key'])['layouts']), 'Repeater layouts were not imported');

// Another occurrence can import another layout without changing generated keys.
$firstKeys = array_column($children, 'key');
$otherData = ['grid_blocks' => ['acf/value-aware-other'], '_grid_blocks' => $blocks['key']];
$other = ValueAwareFieldLoading::run($otherData, static fn() => acf_get_field($blocks['key']));
$same(['acf/value-aware-other'], array_column($other['layouts'], 'name'), 'A later layout was not selected');
$same(2, count(acf_get_local_field($blocks['key'])['layouts']), 'Progressive imports lost an earlier layout');
$first = ValueAwareFieldLoading::run($data, static fn() => acf_get_field($entryBlocks['key']));
$same($firstKeys, array_column($first['layouts'][0]['sub_fields'], 'key'), 'Repeated exports changed generated keys');
$bothData = ['first' => ['acf/value-aware-child'], '_first' => $entryBlocks['key'],
  'second' => [['acf_fc_layout' => 'acf/value-aware-other']], '_second' => $entryBlocks['key']];
$both = ValueAwareFieldLoading::run($bothData, static fn() => acf_get_field($entryBlocks['key']));
$same(['acf/value-aware-child', 'acf/value-aware-other'], array_column($both['layouts'], 'name'), 'Shared row definitions lost a layout');

// Ordinary ACF reads outside parsing still return the complete definition.
$complete = acf_get_field($grid['key']);
$same(2, count($complete['sub_fields'][1]['layouts']), 'A normal read saw a partial field');
$same(2, count(acf_get_field($unused['key'])['layouts']), 'A normal read could not expand an unused field');
// Complete cached parent definitions are projected only inside parsing.
$projected = ValueAwareFieldLoading::run($otherData, static fn() => acf_get_field($grid['key']));
$same(['acf/value-aware-other'], array_column($projected['sub_fields'][1]['layouts'], 'name'), 'A cached parent exposed unused layouts');
$same(2, count(acf_get_field($grid['key'])['sub_fields'][1]['layouts']), 'Projected cache damaged normal reads');
// A complete local definition without a normal cache entry also respects selection.
acf_get_store('fields')->remove($blocks['key']);
$projected = ValueAwareFieldLoading::run($otherData, static fn() => acf_get_field($blocks['key']));
$same(['acf/value-aware-other'], array_column($projected['layouts'], 'name'), 'Complete local definition ignored selection');

ob_start();
acf_render_field_wrap($complete['sub_fields'][1]);
$html = ob_get_clean();
$same(true, str_contains($html, 'data-layout="acf/value-aware-child"'), 'Editor layout choice disappeared');

// Exercise both branches on the same field keys in a real WordPress request.
$view = register_extended_field_group([
  'title' => 'Presentation fixture', 'key' => 'presentation_fixture',
  'location' => [Location::where('block', 'acf/presentation-fixture')],
  'fields' => [
    RadioButton::make('Layout')->choices(['grid' => 'Grid', 'carousel' => 'Carousel', 'grid_carousel' => 'Both']),
    Group::make('Grid settings')->withSettings(['cloakwp_defer_when' => 'carousel'])
      ->fields([Number::make('Gap')])->conditionalLogic([ConditionalLogic::where('layout', '!=', 'carousel')]),
    Group::make('Carousel settings')->withSettings(['cloakwp_defer_when' => 'grid'])
      ->fields([Text::make('Label')])->conditionalLogic([ConditionalLogic::where('layout', '!=', 'grid')]),
    Group::make('Metadata')->fields([Text::make('Description')]),
  ],
]);
[$selector, $gridOptions, $carouselOptions] = $view['fields'];
register_block_type('acf/presentation-fixture', ['attributes' => ['data' => ['type' => 'object']]]);
add_filter('cloakwp/block_parser/preload_field_definitions', '__return_true');
add_filter('cloakwp/block_parser/defer_presentation_groups', '__return_true');
$present = static function (string $choice, array $extra = []) use ($selector, &$definitions): array {
  $data = $extra + ['layout' => $choice, '_layout' => $selector['key']];
  (new ACFBlockTransformer())->transform(new WP_Block([
    'blockName' => 'acf/presentation-fixture', 'attrs' => ['data' => $data], 'innerBlocks' => [],
    'innerHTML' => '', 'innerContent' => [],
  ]), 3);
  return array_map(static fn($field) => count($field['sub_fields'] ?? []), $definitions);
};

$before = acf_get_store('fields')->get();
$same([0, 0, 1, 1], $present('carousel'), 'Only grid children should be absent');
$same([0, 1, 1, 1], $present('grid_carousel'), 'A mixed layout needs both groups');
$same([0, 1, 0, 1], $present('grid'), 'Only carousel children should be absent');
$same([0, 1, 1, 1], $present('carousel', ['grid_settings_gap' => 0,
  '_grid_settings_gap' => $gridOptions['sub_fields'][0]['key']]), 'A flattened zero must keep the group');
$same($before, acf_get_store('fields')->get(), 'Presentation groups leaked into the normal cache');

$mutate = static function ($field) {
  $field['label'] = 'Filtered gap';
  return $field;
};
$childHook = 'acf/load_field/key=' . $gridOptions['sub_fields'][0]['key'];
add_filter($childHook, $mutate);
$same([0, 1, 1, 1], $present('carousel'), 'Custom child filter needs the full definition');
$same('Filtered gap', $definitions[1]['sub_fields'][0]['label'], 'Custom child filter did not run');
remove_filter($childHook, $mutate);
$same([0, 0, 1, 1], $present('carousel'), 'Removing the filter should resume selective loading');
$same(1, count(acf_get_field($gridOptions['key'])['sub_fields']), 'Editor lost grid children');
$same(1, count(acf_get_field($carouselOptions['key'])['sub_fields']), 'Editor lost carousel children');

// Reuse only the static children. Values, loader changes, and alias order remain live.
$group = register_extended_field_group([
  'title' => 'Control fixture', 'key' => 'control_fixture',
  'location' => [Location::where('block', 'acf/control-fixture')],
  'fields' => [
    Group::make('Options')->fields([
      Tab::make('First'), Number::make('Gap'), Tab::make('Second'), Text::make('Caption'),
      Select::make('Size')->choices(['sm' => 'Small', 'lg' => 'Large']),
    ]),
  ],
])['fields'][0];
register_block_type('acf/control-fixture', ['attributes' => ['data' => ['type' => 'object']]]);
[, $gap, , $caption, $size] = $group['sub_fields'];
$transformer = new ACFBlockTransformer();
$aliases = [];
add_filter('cloakwp/block/data', static function ($block) use (&$aliases) {
  $aliases = acf_get_store('fields')->aliases;
  return $block;
});
$controls = static function (int $value) use ($group, $gap, $caption, $size, $transformer, &$definitions, &$aliases): array {
  $data = [
    'options' => '', '_options' => $group['key'],
    'options_gap' => (string) $value, '_options_gap' => $gap['key'],
    'options_caption' => "Label $value", '_options_caption' => $caption['key'],
    'options_size' => $value ? 'lg' : 'sm', '_options_size' => $size['key'],
  ];
  $before = did_filter('acf/load_field');
  $block = $transformer->transform(new WP_Block([
    'blockName' => 'acf/control-fixture', 'attrs' => ['data' => $data], 'innerBlocks' => [],
    'innerHTML' => '', 'innerContent' => [],
  ]), 3);
  return [$definitions, $block['data'], $aliases, did_filter('acf/load_field') - $before];
};
$before = $original->get();
$beforeAliases = $original->aliases;
$expected = $controls(2);
$next = $controls(0);
add_filter('cloakwp/block_parser/reuse_group_fields', '__return_true');
$same($expected, $controls(2), 'First expansion must be native');
$hit = $controls(0);
$same(array_slice($next, 0, 3), array_slice($hit, 0, 3), 'Warm definitions, zero, captions or aliases changed');
$same($next[3] - 5, $hit[3], 'Expected five fewer field loads');
$same('Label 0', $hit[1]['options']['caption'], 'Value from previous block was reused');
$same('sm', $hit[1]['options']['size'], 'Select value from previous block was reused');

$choiceFilter = static function ($field) {
  $field['choices']['sm'] = 'Compact';
  return $field;
};
add_filter('acf/load_field/type=select', $choiceFilter);
$same('Compact', $controls(0)[0][0]['sub_fields'][4]['choices']['sm'], 'Late select choices were ignored');
remove_filter('acf/load_field/type=select', $choiceFilter);
$same($hit, $controls(0), 'A custom select loader affected the original choices');

$hook = 'acf/load_field/key=' . $gap['key'];
add_filter($hook, $mutate);
$same('Filtered gap', $controls(1)[0][0]['sub_fields'][1]['label'], 'Late field filter was skipped');
remove_filter($hook, $mutate);
$same($hit, $controls(0), 'Removing the filter should restore reuse');

$changed = acf_get_local_field($gap['key']);
$changed['label'] = 'Spacing';
acf_get_local_store('fields')->set($gap['key'], $changed);
$same('Spacing', $controls(3)[0][0]['sub_fields'][1]['label'], 'Local field edit was ignored');
$same($hit[3], $controls(4)[3], 'Updated group was not reusable');
$same($before, $original->get(), 'Field definitions escaped to the normal store');
$same($beforeAliases, $original->aliases, 'Field aliases escaped to the normal store');
remove_filter('cloakwp/block_parser/reuse_group_fields', '__return_true');
$same($next[3], $controls(0)[3], 'Opting out must restore native loads');

echo "Value-aware fields WordPress: $checks checks passed.\n";
