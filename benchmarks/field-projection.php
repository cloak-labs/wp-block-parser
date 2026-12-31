<?php

declare(strict_types=1);

use CloakWP\BlockParser\Acf\ValueAwareFieldLoading;

// Measure the scoped field view in isolation. No database, Xdebug or site data.
require dirname(__DIR__) . '/tests/bootstrap.php';
require dirname(__DIR__) . '/tests/Support/acf-data.php';

add_filter('cloakwp/block_parser/value_aware_fields', '__return_true');
$store = $GLOBALS['acf_stores']['fields'] = new ACF_Data();
for ($i = 0; $i < 40; ++$i) {
  $children = [];
  for ($j = 0; $j < 4; ++$j) {
    $children[] = ['key' => "field_{$i}_{$j}", 'type' => 'text'];
  }
  $store->set("field_$i", ['key' => "field_$i", 'sub_fields' => $children]);
}
$store->data['field_0']['sub_fields'][0] = [
  'key' => 'field_inner', 'cloakwp_inner_blocks' => true, 'cloakwp_lazy_layouts' => true,
  'layouts' => [['name' => 'text'], ['name' => 'image']],
];

$data = ['blocks' => ['image'], '_blocks' => 'field_inner'];
$inspect = static function (): int {
  $bytes = memory_get_usage();
  $layouts = $GLOBALS['acf_stores']['fields']->data['field_0']['sub_fields'][0]['layouts'];
  if ($layouts !== [['name' => 'image']]) {
    throw new RuntimeException('Unexpected layout selection.');
  }
  return $bytes;
};

$times = [];
$memory = [];
for ($round = -5; $round < 51; ++$round) {
  $start = hrtime(true);
  for ($i = 0; $i < 100; ++$i) {
    $before = memory_get_usage();
    $bytes = ValueAwareFieldLoading::run($data, $inspect) - $before;
  }
  if ($round >= 0) {
    $times[] = (hrtime(true) - $start) / 100_000;
    $memory[] = $bytes;
  }
}
sort($times);
sort($memory);
printf("PHP %s, median per scope %.2f us, median extra bytes in callback %d\n", PHP_VERSION, $times[25], $memory[25]);
