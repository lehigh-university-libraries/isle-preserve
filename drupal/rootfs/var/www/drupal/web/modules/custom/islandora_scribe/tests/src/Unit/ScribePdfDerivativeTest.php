<?php

namespace Drupal\Tests\islandora_scribe\Unit;

use Drupal\Core\Field\FieldItemList;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Routing\UrlGeneratorInterface;
use Drupal\Core\State\StateInterface;
use Drupal\file\FileInterface;
use Drupal\islandora\IslandoraUtils;
use Drupal\islandora\MediaSource\MediaSourceService;
use Drupal\islandora_scribe\Integration;
use Drupal\islandora_scribe\Plugin\Action\ScribePdfDerivative;
use Drupal\media\MediaInterface;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\TermInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Verifies manual processing preserves an existing node's uploaded file.
 */
final class ScribePdfDerivativeTest extends TestCase {

  /**
   * Checks an existing original is preserved before processing.
   */
  public function testExistingOriginalBecomesPreservationMaster(): void {
    $node = $this->createMock(NodeInterface::class);
    $node->method('id')->willReturn('100');
    $node->method('label')->willReturn('A document');
    $node->method('hasField')->willReturn(FALSE);
    $originalTerm = $this->createMock(TermInterface::class);
    $originalTerm->method('id')->willReturn('4');
    $masterTerm = $this->createMock(TermInterface::class);
    $masterTerm->method('id')->willReturn('5');
    $uses = $this->getMockBuilder(FieldItemList::class)->disableOriginalConstructor()->onlyMethods(['getValue'])->getMock();
    $uses->method('getValue')->willReturn([['target_id' => 4], ['target_id' => 9]]);
    $media = $this->createMock(MediaInterface::class);
    $media->method('id')->willReturn('11');
    $media->method('uuid')->willReturn('12345678-1234-1234-1234-123456789abc');
    $media->method('get')->with('field_media_use')->willReturn($uses);
    $media->expects(self::once())->method('set')->with('field_media_use', [
      ['target_id' => '5'], ['target_id' => 4], ['target_id' => 9],
    ]);
    $media->expects(self::once())->method('save');
    $file = $this->createMock(FileInterface::class);
    $file->method('id')->willReturn('22');
    $file->method('getMimeType')->willReturn('application/pdf');
    $mediaSource = $this->createMock(MediaSourceService::class);
    $mediaSource->method('getSourceFile')->with($media)->willReturn($file);
    $utils = $this->createMock(IslandoraUtils::class);
    $utils->method('getTermForUri')->willReturnMap([
      ['http://pcdm.org/use#PreservationMasterFile', $masterTerm],
      ['http://pcdm.org/use#OriginalFile', $originalTerm],
    ]);
    $utils->method('getMediaWithTerm')->willReturnMap([
      [$node, $masterTerm, NULL],
      [$node, $originalTerm, $media],
    ]);
    $utils->method('getDownloadUrl')->with($file)->willReturn('https://example.test/source.pdf');
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(TRUE);
    $state = $this->createMock(StateInterface::class);
    $state->expects(self::once())->method('set')->with('islandora_scribe:pdf:100', self::callback(fn($value) => $value['original_media'] === '11' && $value['original_file'] === '22'));
    $url = $this->createMock(UrlGeneratorInterface::class);
    $url->method('generateFromRoute')->willReturn('https://example.test/callback');
    $container = new ContainerBuilder();
    $container->set('lock', $lock);
    $container->set('state', $state);
    $container->set('url_generator', $url);
    $container->set('islandora_scribe.integration', (new \ReflectionClass(Integration::class))->newInstanceWithoutConstructor());
    \Drupal::setContainer($container);
    $action = (new \ReflectionClass(ScribePdfDerivative::class))->newInstanceWithoutConstructor();
    $properties = [
      'utils' => $utils,
      'mediaSource' => $mediaSource,
      'configuration' => [
        'queue' => 'islandora-scribe-pdf',
        'mimetype' => 'application/pdf',
      ],
    ];
    foreach ($properties as $name => $value) {
      (new \ReflectionProperty($action, $name))->setValue($action, $value);
    }
    $data = (new \ReflectionMethod($action, 'generateData'))->invoke($action, $node);
    self::assertSame('https://example.test/source.pdf', $data['source_uri']);
    self::assertSame('https://example.test/callback', $data['destination_uri']);
    self::assertStringContainsString('/100/', $data['file_upload_uri']);
  }

}
