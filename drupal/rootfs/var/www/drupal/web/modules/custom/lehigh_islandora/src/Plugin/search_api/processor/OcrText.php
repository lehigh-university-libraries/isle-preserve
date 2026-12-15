<?php

namespace Drupal\lehigh_islandora\Plugin\search_api\processor;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\file\FileInterface;
use Drupal\lehigh_islandora\Plugin\search_api\processor\Property\OcrFieldProperty;
use Drupal\media\Plugin\media\Source\File;
use Drupal\node\NodeInterface;
use Drupal\search_api\Datasource\DatasourceInterface;
use Drupal\search_api\Item\ItemInterface;
use Drupal\search_api\Processor\ProcessorPluginBase;
use Drupal\search_api\SearchApiException;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Process\Process;

/**
 * Index OCR text files.
 *
 * Adapted from https://github.com/discoverygarden/islandora_hocr/blob/main/src/Plugin/search_api/processor/HOCRField.php.
 *
 * @SearchApiProcessor(
 *   id = "islandora_ocr_text",
 *   label = @Translation("Islandora OCR field"),
 *   description = @Translation("Add OCR to the index directly from a file."),
 *   stages = {
 *     "add_properties" = 20,
 *     "preprocess_index" = 20,
 *   },
 *   locked = true,
 *   hidden = true,
 * )
 */
class OcrText extends ProcessorPluginBase {

  const PROPERTY_NAME = 'islandora_ocr_text';

  /**
   * The entity type manager service.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * {@inheritDoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);

    $instance->entityTypeManager = $container->get('entity_type.manager');

    return $instance;
  }

  /**
   * {@inheritDoc}
   */
  public function getPropertyDefinitions(?DatasourceInterface $datasource = NULL) {
    if (!$datasource || $datasource->getEntityTypeId() != 'node') {
      return [];
    }

    return [
      static::PROPERTY_NAME => new OcrFieldProperty([
        'label' => $this->t('OCR Text'),
        'description' => $this->t('OCR from referenced media.'),
        'processor_id' => $this->getPluginId(),
        'is_list' => FALSE,
        'computed' => FALSE,
      ]),
    ];
  }

  /**
   * {@inheritDoc}
   *
   * Adapted from https://git.drupalcode.org/project/search_api/-/blob/8.x-1.x/src/Plugin/search_api/processor/EntityType.php#L47-67
   */
  public function addFieldValues(ItemInterface $item) {
    try {
      $entity = $item->getOriginalObject()->getValue();
    }
    catch (SearchApiException $e) {
      return;
    }

    if (!($entity instanceof NodeInterface)) {
      return;
    }

    $data = [
      'file' => [
        'value' => NULL,
      ],
      'uri' => [
        'value' => NULL,
      ],
      'content' => [
        'value' => NULL,
      ],
    ];
    $fields = $item->getFields();

    foreach ($data as $key => $info) {
      $spec_fields = $this->getFieldsHelper()
        ->filterForPropertyPath(
          $fields,
          $item->getDatasourceId(),
          static::PROPERTY_NAME . ":$key"
        );
      foreach ($spec_fields as $field) {
        if (!$field->getValues()) {
          $field->addValue(NULL);
        }
      }
    }

  }

  /**
   * {@inheritDoc}
   *
   * Adapted from https://git.drupalcode.org/project/search_api/-/blob/8.x-1.x/src/Plugin/search_api/processor/EntityType.php#L47-67
   */
  public function preprocessIndexItems(array $items) {
    foreach ($items as &$item) {
      try {
        $entity = $item->getOriginalObject()->getValue();
      }
      catch (SearchApiException $e) {
        return;
      }

      if (!($entity instanceof NodeInterface)) {
        return;
      }

      $data = [
        'file' => [
          'value' => NULL,
        ],
        'uri' => [
          'value' => NULL,
        ],
        'content' => [
          'value' => NULL,
        ],
      ];
      [$file, $content] = $this->getIndexContent($entity);
      $data['file']['callable'] = static fn() => $file;
      $data['uri']['callable'] = static fn() => $file ? $file->getFileUri() : NULL;
      $data['content']['callable'] = static fn() => $content;

      $fields = $item->getFields();

      foreach ($data as $key => $info) {
        $spec_fields = $this->getFieldsHelper()
          ->filterForPropertyPath(
            $fields,
            $item->getDatasourceId(),
            static::PROPERTY_NAME . ":$key"
          );
        foreach ($spec_fields as $field) {
          $field->addValue($info['callable']());
        }
      }
    }
  }

  /**
   * Combines transcripts and page hOCR, with legacy OCR as a fallback.
   */
  protected function getIndexContent(NodeInterface $node): array {
    $parts = [];
    $first_file = NULL;
    foreach ($this->getFiles($node, TRUE) as $candidate) {
      $content = $this->readFile($candidate);
      if ($content !== NULL && trim($content) !== '') {
        $first_file = $candidate;
        $parts[] = $content;
        break;
      }
    }

    // Page nodes are excluded from the discovery index, so collect their
    // hOCR on the parent as well as hOCR attached directly to this node.
    $nodes = array_merge([$node], $this->getChildNodes($node));
    foreach ($nodes as $source_node) {
      foreach ($this->getHocrFiles($source_node) as $candidate) {
        $content = $this->readFile($candidate);
        if ($content !== NULL && trim($content) !== '') {
          $first_file ??= $candidate;
          $parts[] = $content;
          break;
        }
      }
    }
    $legacy_files = [];
    foreach ($this->getFiles($node, FALSE) as $candidate) {
      if (!$this->isWebVtt($candidate)) {
        $legacy_files[] = $candidate;
        continue;
      }
      $content = $this->readFile($candidate);
      if ($content !== NULL && trim($content) !== '') {
        $first_file ??= $candidate;
        $parts[] = $content;
      }
    }
    if ($parts) {
      return [$first_file, implode("\n", $parts)];
    }

    // Preserve search coverage for legacy objects until hOCR is available.
    foreach ($legacy_files as $candidate) {
      $content = $this->readFile($candidate);
      if ($content !== NULL && trim($content) !== '') {
        return [$candidate, $content];
      }
    }
    return [NULL, NULL];
  }

  /**
   * Loads children visible to anonymous discovery users.
   */
  protected function getChildNodes(NodeInterface $node): array {
    $storage = $this->entityTypeManager->getStorage('node');
    $ids = $storage->getQuery()->accessCheck(FALSE)
      ->condition('field_member_of', $node->id())->execute();
    $anonymous = new AnonymousUserSession();
    return array_values(array_filter($storage->loadMultiple($ids),
      static fn($child) => $child->access('view', $anonymous)));
  }

  /**
   * Extracts text from a PDF or reads a plain-text transcription or OCR file.
   */
  protected function readFile(FileInterface $file): ?string {
    $uri = $file->getFileUri();
    $extension = strtolower(pathinfo($uri, PATHINFO_EXTENSION));
    $mime = strtolower(trim(explode(';', (string) $file->getMimeType(), 2)[0]));
    if ($file->getMimeType() === 'application/pdf' || $extension === 'pdf') {
      $stream = @fopen($uri, 'rb');
      if (!$stream) {
        return NULL;
      }
      try {
        $process = new Process(['pdftotext', '-enc', 'UTF-8', '-', '-']);
        $process->setInput($stream);
        $process->setTimeout(60);
        $process->run();
        if (!$process->isSuccessful()) {
          \Drupal::logger('lehigh_islandora')->warning('PDF transcription extraction failed for file @fid.', ['@fid' => $file->id()]);
          return NULL;
        }
        return $process->getOutput();
      }
      catch (\Throwable $error) {
        \Drupal::logger('lehigh_islandora')->warning('PDF transcription extraction failed for file @fid: @message', [
          '@fid' => $file->id(),
          '@message' => $error->getMessage(),
        ]);
        return NULL;
      }
      finally {
        fclose($stream);
      }
    }
    if (!str_starts_with($mime, 'text/')
      && $mime !== 'application/xhtml+xml'
      && !in_array($extension, ['txt', 'text', 'hocr', 'html', 'htm', 'xml', 'vtt'], TRUE)) {
      return NULL;
    }
    $text = @file_get_contents($uri);
    if ($text === FALSE) {
      return NULL;
    }
    if ($extension === 'vtt' || $mime === 'text/vtt') {
      return $this->webVttText($text);
    }
    if (in_array($extension, ['hocr', 'html', 'htm', 'xml'], TRUE)
      || in_array($mime, ['text/html', 'text/vnd.hocr+html', 'application/xhtml+xml'], TRUE)) {
      $document = new \DOMDocument();
      $previous = libxml_use_internal_errors(TRUE);
      try {
        if (!$document->loadHTML('<?xml encoding="UTF-8">' . $text, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
          return NULL;
        }
        $xpath = new \DOMXPath($document);
        $words = $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " ocrx_word ") or contains(concat(" ", normalize-space(@class), " "), " ocr_word ")]');
        $parts = [];
        foreach ($words as $word) {
          $parts[] = trim($word->textContent);
        }
        return implode(' ', $parts);
      }
      finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
      }
    }
    return $text;
  }

  /**
   * Identifies WebVTT regardless of its filename or configured media bundle.
   */
  protected function isWebVtt(FileInterface $file): bool {
    $extension = strtolower(pathinfo((string) $file->getFileUri(), PATHINFO_EXTENSION));
    $mime = strtolower(trim(explode(';', (string) $file->getMimeType(), 2)[0]));
    return $extension === 'vtt' || $mime === 'text/vtt';
  }

  /**
   * Extracts cue text without WebVTT headers, identifiers, or timestamps.
   */
  protected function webVttText(string $text): string {
    $parts = [];
    $in_cue = FALSE;
    $in_metadata = FALSE;
    foreach (preg_split('/\r\n|\r|\n/', $text) as $line) {
      if ($in_metadata) {
        if (trim($line) === '') {
          $in_metadata = FALSE;
        }
        continue;
      }
      if (!$in_cue && preg_match('/^(?:NOTE(?:\s|$)|STYLE\s*$|REGION\s*$)/', $line)) {
        $in_metadata = TRUE;
        continue;
      }
      if (preg_match('/^\s*(?:\d+:)?\d{2}:\d{2}\.\d{3}\s+-->\s+(?:\d+:)?\d{2}:\d{2}\.\d{3}(?:\s|$)/', $line)) {
        $in_cue = TRUE;
      }
      elseif (trim($line) === '') {
        $in_cue = FALSE;
      }
      elseif ($in_cue) {
        $content = html_entity_decode(strip_tags($line), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (trim($content) !== '') {
          $parts[] = trim($content);
        }
      }
    }
    return preg_replace('/\s+/u', ' ', implode(' ', $parts)) ?? '';
  }

  /**
   * Finds accessible transcript or OCR files for this node.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node for which to find a file containing OCR.
   * @param bool $transcript
   *   TRUE selects transcription media; FALSE selects extracted OCR.
   *
   * @return \Drupal\file\FileInterface[]
   *   Accessible files in deterministic order.
   */
  protected function getFiles(NodeInterface $node, bool $transcript): array {
    return $this->findFiles($node, $transcript ? 'transcript' : 'ocr');
  }

  /**
   * Finds hOCR media attached to a node.
   */
  protected function getHocrFiles(NodeInterface $node): array {
    return $this->findFiles($node, 'hocr');
  }

  /**
   * Finds published, anonymously accessible files by media use.
   */
  protected function findFiles(NodeInterface $node, string $use): array {
    $media_storage = $this->entityTypeManager->getStorage('media');
    $query = $media_storage->getQuery();

    $query->condition('field_media_of', $node->id());
    if ($use === 'transcript') {
      $query->condition('field_media_use', 20);
    }
    elseif ($use === 'hocr') {
      $query->condition('field_media_use.entity:taxonomy_term.field_external_uri.uri', 'https://discoverygarden.ca/use#hocr');
    }
    else {
      $query->condition('field_media_use.entity:taxonomy_term.field_external_uri.uri', 'http://pcdm.org/use#ExtractedText');
    }
    $query->condition('status', 1);
    $query->sort('mid');
    $query->accessCheck(FALSE);

    $media = $query->execute();

    $anonymous = new AnonymousUserSession();

    $files = [];
    foreach ($media as $medium) {
      /** @var \Drupal\media\MediaInterface $entity */
      $entity = $media_storage->load($medium);
      if (!$entity) {
        continue;
      }
      elseif (!$entity->access('view', $anonymous, FALSE)) {
        continue;
      }

      $source = $entity->getSource();

      if ($source instanceof File) {
        $fid = $source->getSourceFieldValue($entity);
        /** @var \Drupal\file\FileInterface $file */
        $file = $this->entityTypeManager->getStorage('file')->load($fid);

        if (!$file || !$file->access('view', $anonymous, FALSE)) {
          continue;
        }

        $files[] = $file;
      }
    }

    return $files;
  }

}
