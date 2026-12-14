<?php

namespace Drupal\Tests\lehigh_islandora\Kernel;

use Drupal\Core\Field\FieldItemList;
use Drupal\file\FileInterface;
use Drupal\islandora\IslandoraUtils;
use Drupal\media\Entity\Media;
use Drupal\node\Entity\Node;
use Drupal\taxonomy\TermInterface;
use Drupal\taxonomy\Entity\Term;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Checks source PDFs are preserved and processed PDFs are not requeued.
 */
final class ScribePdfPreserveTest extends TestCase {

  /**
   * Provides source and destination media cases.
   */
  public static function preservationCases(): array {
    return [
      'new upload' => [FALSE, FALSE, TRUE],
      'existing master' => [TRUE, FALSE, FALSE],
      'generated original' => [FALSE, TRUE, FALSE],
    ];
  }

  /**
   * Checks only new source PDFs are retagged.
   */
  #[DataProvider('preservationCases')]
  public function testNewPdfIsRetaggedOnlyWithoutExistingMaster(bool $hasMaster, bool $generated, bool $retag): void {
    require_once dirname(__DIR__, 3) . '/lehigh_islandora.module';
    $original = $this->getMockBuilder(Term::class)->disableOriginalConstructor()->onlyMethods(['id', '__get'])->getMock();
    $original->method('id')->willReturn('4');
    $uri = $this->field(['uri' => 'http://pcdm.org/use#OriginalFile']);
    $original->method('__get')->with('field_external_uri')->willReturn($uri);
    $master = $this->createMock(TermInterface::class);
    $master->method('id')->willReturn('5');
    $model = $this->getMockBuilder(Term::class)->disableOriginalConstructor()->onlyMethods(['__get'])->getMock();
    $model->method('__get')->with('field_external_uri')->willReturn($this->field(['uri' => 'https://schema.org/DigitalDocument']));
    $node = $this->getMockBuilder(Node::class)->disableOriginalConstructor()->onlyMethods(['hasField', '__get'])->getMock();
    $node->method('hasField')->with('field_model')->willReturn(TRUE);
    $node->method('__get')->with('field_model')->willReturn($this->field(['entity' => $model]));
    $file = $this->createMock(FileInterface::class);
    $file->method('getMimeType')->willReturn('application/pdf');
    $file->method('getFileUri')->willReturn($generated ? 'private://derivatives/scribe-pdf/100/output.pdf' : 'private://uploads/input.pdf');
    $uses = $this->field(['entity' => $original]);
    $uses->method('getValue')->willReturn([['target_id' => 4], ['target_id' => 9]]);
    $media = $this->getMockBuilder(Media::class)->disableOriginalConstructor()
      ->onlyMethods(['bundle', 'isNew', 'hasField', '__get', 'get', 'set'])->getMock();
    $media->method('bundle')->willReturn('document');
    $media->method('isNew')->willReturn(TRUE);
    $media->method('hasField')->willReturn(TRUE);
    $media->method('get')->with('field_media_document')->willReturn($this->field(['entity' => $file]));
    $media->method('__get')->willReturnMap([
      ['field_media_of', $this->field(['entity' => $node])],
      ['field_media_use', $uses],
      ['field_media_document', $this->field(['entity' => $file])],
    ]);
    $set = $media->expects($retag ? self::once() : self::never())->method('set');
    if ($retag) {
      $set->with('field_media_use', [['target_id' => '5'], ['target_id' => 4], ['target_id' => 9]]);
    }
    $utils = $this->createMock(IslandoraUtils::class);
    $utils->method('getTermForUri')->willReturn($master);
    $utils->method('getMediaWithTerm')->willReturn($hasMaster ? $media : NULL);
    $container = new ContainerBuilder();
    $container->set('islandora.utils', $utils);
    \Drupal::setContainer($container);
    lehigh_islandora_media_presave($media);
  }

  /**
   * Creates a simple populated field mock.
   */
  private function field(array $values): FieldItemList {
    $field = $this->getMockBuilder(FieldItemList::class)->disableOriginalConstructor()
      ->onlyMethods(['__get', 'isEmpty', 'getValue'])->getMock();
    $field->method('isEmpty')->willReturn(FALSE);
    $field->method('__get')->willReturnCallback(fn($key) => $values[$key] ?? NULL);
    return $field;
  }

}
