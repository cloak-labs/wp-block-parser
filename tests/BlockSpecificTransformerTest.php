<?php

declare(strict_types=1);

namespace CloakWP\BlockParser\Tests;

use CloakWP\BlockParser\BlockParser;
use CloakWP\BlockParser\Tests\Support\ParserTestCase;
use CloakWP\BlockParser\Tests\Support\RecordingTransformer;
use CloakWP\BlockParser\Tests\Support\TestEnvironment;
use CloakWP\BlockParser\Transformers\AbstractBlockSpecificTransformer;
use CloakWP\BlockParser\Transformers\CoreBlockTransformer;
use CloakWP\BlockParser\Transformers\CoreButtonTransformer;
use CloakWP\BlockParser\Transformers\CoreImageTransformer;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use WP_Block;

final class BlockSpecificTransformerTest extends ParserTestCase
{
  public function testLaterRegistrationReplacesTheBuiltInButtonTransformer(): void
  {
    $this->registerButton();
    $parser = new BlockParser();
    $parser->registerBlockTransformer(ShoutingButtonTransformer::class);
    $button = $this->buttonBlock('Fish and Chips');
    $this->assertSame('FISH AND CHIPS', $parser->transformBlock($button, 42)['attrs']['text']);

    $parser->registerBlockTransformer(PassthroughButtonTransformer::class);
    $this->assertSame('Fish and Chips', $parser->transformBlock($button, 42)['attrs']['text']);
  }

  public function testARegisteredTransformerRunsOnlyForItsBlock(): void
  {
    add_filter('cloakwp/block/include_rendered', '__return_false');
    $parser = new BlockParser();
    $parser->registerBlockTransformer(QuoteMarkerTransformer::class);

    $quote = $parser->transformBlock($this->block('core/quote', [], '<blockquote><p>Words.</p></blockquote>'), 42);
    $paragraph = $parser->transformBlock($this->block('core/paragraph', [], '<p>Fish and Chips</p>'), 42);

    $this->assertTrue($quote['marked']);
    $this->assertArrayNotHasKey('marked', $paragraph);
    $this->assertSame('Fish and Chips', $paragraph['attrs']['content']);
  }

  public function testFilterCanReplaceAndAppendTransformersBeforeTheParserIsConstructed(): void
  {
    $this->registerButton();
    $seen = null;
    add_filter('cloakwp/block_parser/block_transformers', function (array $classes) use (&$seen) {
      $seen = $classes;
      $classes[] = ShoutingButtonTransformer::class;
      $classes[] = QuoteMarkerTransformer::class;

      return $classes;
    });

    $parser = new BlockParser();

    $this->assertSame([CoreImageTransformer::class, CoreButtonTransformer::class], $seen);
    $this->assertSame('FISH & CHIPS', $parser->transformBlock($this->buttonBlock('Fish &amp; Chips'), 42)['attrs']['text']);
    $this->assertTrue($parser->transformBlock($this->block('core/quote'), 42)['marked']);
  }

  public function testExtendingTheCoreTransformerKeepsBlockSpecificRegistration(): void
  {
    add_filter('cloakwp/block/include_rendered', '__return_false');
    $parser = new BlockParser();
    $parser->registerTransformer(ExtendedCoreBlockTransformer::class);
    $parser->registerBlockTransformer(QuoteMarkerTransformer::class);

    $this->assertTrue($parser->transformBlock($this->block('core/quote'), 42)['marked']);
    $this->assertSame('Copy.', $parser->transformBlock($this->block('core/paragraph', [], '<p>Copy.</p>'), 42)['attrs']['content']);
  }

  public function testReplacingTheCoreTransformerRejectsBlockSpecificRegistration(): void
  {
    $parser = new BlockParser();
    $parser->registerTransformer(RecordingTransformer::class);

    $this->expectException(InvalidArgumentException::class);
    $this->expectExceptionMessage('Block-specific transformers require CoreBlockTransformer');
    $parser->registerBlockTransformer(QuoteMarkerTransformer::class);
  }

  public function testRegisteringABlockTransformerClearsTheParsedPostCache(): void
  {
    $this->registerButton();
    TestEnvironment::post(42, '<!-- wp:button --><div class="wp-block-button"><a class="wp-block-button__link">Fish &amp; Chips</a></div><!-- /wp:button -->');
    $parser = new BlockParser();

    $this->assertSame('Fish & Chips', $parser->parseBlocksFromPostCached(42)[0]['attrs']['text']);
    $parser->registerBlockTransformer(ShoutingButtonTransformer::class);
    $this->assertSame('FISH & CHIPS', $parser->parseBlocksFromPostCached(42)[0]['attrs']['text']);
  }

  public function testTheTransformerFilterMustReturnAListOfClasses(): void
  {
    add_filter('cloakwp/block_parser/block_transformers', static fn() => null);

    $this->expectException(InvalidArgumentException::class);
    $this->expectExceptionMessage('cloakwp/block_parser/block_transformers');
    new BlockParser();
  }

  #[DataProvider('invalidBlockTransformers')]
  public function testRejectsTransformersThatCannotBeDispatched(string $class, string $message): void
  {
    $this->expectException(InvalidArgumentException::class);
    $this->expectExceptionMessage($message);
    (new BlockParser())->registerBlockTransformer($class);
  }

  public static function invalidBlockTransformers(): array
  {
    return [
      'unrelated class' => [\stdClass::class, 'Block transformer must implement BlockSpecificTransformerInterface.'],
      'abstract class' => [AbstractBlockSpecificTransformer::class, 'Block transformer must be a concrete class.'],
      'empty name' => [NamelessBlockTransformer::class, 'Block transformer must declare a block name.'],
    ];
  }

  private function registerButton(): void
  {
    $this->registerBlock('core/button', [
      'text' => ['type' => 'rich-text', 'source' => 'rich-text', 'selector' => 'a,button'],
    ]);
    add_filter('cloakwp/block/include_rendered', '__return_false');
  }

  private function buttonBlock(string $text): array
  {
    return $this->block(
      'core/button',
      [],
      '<div class="wp-block-button"><a class="wp-block-button__link">' . $text . '</a></div>',
    );
  }
}

final class ShoutingButtonTransformer extends CoreButtonTransformer
{
  public function transform(array $block, WP_Block $source, int|null $postId = null): array
  {
    $block = parent::transform($block, $source, $postId);
    $block['attrs']['text'] = strtoupper($block['attrs']['text']);

    return $block;
  }
}

final class PassthroughButtonTransformer extends AbstractBlockSpecificTransformer
{
  protected static string $blockName = 'core/button';

  public function transform(array $block, WP_Block $source, int|null $postId = null): array
  {
    return $block;
  }
}

final class QuoteMarkerTransformer extends AbstractBlockSpecificTransformer
{
  protected static string $blockName = 'core/quote';

  public function transform(array $block, WP_Block $source, int|null $postId = null): array
  {
    $block['marked'] = true;

    return $block;
  }
}

final class NamelessBlockTransformer extends AbstractBlockSpecificTransformer
{
  protected static string $blockName = '';

  public function transform(array $block, WP_Block $source, int|null $postId = null): array
  {
    return $block;
  }
}

final class ExtendedCoreBlockTransformer extends CoreBlockTransformer {}
