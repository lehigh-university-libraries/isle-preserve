<?php

namespace Drupal\islandora_scribe\Plugin\Action;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Url;
use Drupal\islandora\Plugin\Action\AbstractGenerateDerivative;

/**
 * Transcribes a PDF and writes the result as the node's Original File.
 *
 * @Action(
 *   id = "generate_scribe_pdf_derivative",
 *   label = @Translation("Generate searchable PDF using Scribe"),
 *   type = "node"
 * )
 */
final class ScribePdfDerivative extends AbstractGenerateDerivative {

  /**
   * {@inheritdoc}
   */
  public function defaultConfiguration() {
    return array_replace(parent::defaultConfiguration(), [
      'queue' => 'islandora-scribe-pdf',
      'source_term_uri' => 'http://pcdm.org/use#PreservationMasterFile',
      'derivative_term_uri' => 'http://pcdm.org/use#OriginalFile',
      'mimetype' => 'application/pdf',
      'destination_media_type' => 'document',
      'scheme' => 'private',
      'path' => 'derivatives/scribe-pdf/[node:nid].pdf',
      'args' => '',
    ]);
  }

  /**
   * {@inheritdoc}
   */
  protected function generateData(EntityInterface $entity) {
    $lock = \Drupal::lock();
    $key = 'islandora_scribe:pdf:' . $entity->id();
    if (!$lock->acquire($key, 60)) {
      throw new \RuntimeException('PDF processing is already being prepared.');
    }
    try {
      $masterTerm = $this->utils->getTermForUri('http://pcdm.org/use#PreservationMasterFile');
      $originalTerm = $this->utils->getTermForUri('http://pcdm.org/use#OriginalFile');
      if (!$masterTerm || !$originalTerm) {
        throw new \RuntimeException('PDF media-use terms are missing.');
      }
      $master = $this->utils->getMediaWithTerm($entity, $masterTerm);
      $original = $this->utils->getMediaWithTerm($entity, $originalTerm);
      if (!$master) {
        if (!$original || !$this->isPdf($original)) {
          throw new \RuntimeException('The node has no PDF Original File.');
        }
        // Retain the Original File until the replacement is ready to attach.
        $uses = $original->get('field_media_use')->getValue();
        array_unshift($uses, ['target_id' => $masterTerm->id()]);
        $original->set('field_media_use', $uses);
        $original->save();
        $master = $original;
      }
      // A Word preservation master remains untouched. Its converted PDF
      // Original is the input until a PDF preservation master exists.
      $source = $this->isPdf($master) ? $master : $original;
      if (!$source || !$this->isPdf($source)) {
        throw new \RuntimeException('No PDF is available for Scribe.');
      }
      $file = $this->mediaSource->getSourceFile($source);
      // The converted PDF for a Word master can itself be the Original File.
      // Build the normal derivative payload directly because the generic
      // action rejects an existing destination that is also the source.
      $data = $this->configuration;
      $data['source_uri'] = $this->utils->getDownloadUrl($file);
      unset($data['source_term_uri'], $data['derivative_term_uri'], $data['path'], $data['scheme'], $data['destination_media_type']);
      $operation = bin2hex(random_bytes(16));
      $data['file_upload_uri'] = 'private://derivatives/scribe-pdf/' . $entity->id() . '/' . $operation . '.pdf';
      $data['destination_uri'] = Url::fromRoute('islandora_scribe.pdf_derivative', [
        'node' => $entity->id(),
        'media_type' => 'document',
        'taxonomy_term' => $originalTerm->id(),
        'source' => $source->id(),
        'source_file' => $file->id(),
        'operation' => $operation,
      ])->setAbsolute()->toString();
      // URL-safe base64 also conforms to Scyllaridae's argument whitelist.
      $metadata = strtr(base64_encode(json_encode(\Drupal::service('islandora_scribe.integration')->catalogMetadata($entity), JSON_THROW_ON_ERROR)), '+/', '-_');
      $data['args'] = $source->uuid() . ' ' . $metadata;
      $originalFile = $original ? $this->mediaSource->getSourceFile($original) : NULL;
      // A later request supersedes this one; a late callback may not overwrite
      // either its output or an independently replaced Original File.
      \Drupal::state()->set($key, [
        'operation' => $operation,
        'source_changed' => $file->getChangedTime(),
        'source_size' => $file->getSize(),
        'original_media' => $original ? (string) $original->id() : '',
        'original_file' => $originalFile ? (string) $originalFile->id() : '',
        'original_changed' => $originalFile ? $originalFile->getChangedTime() : NULL,
        'original_size' => $originalFile ? $originalFile->getSize() : NULL,
      ]);
      return $data;
    }
    finally {
      $lock->release($key);
    }
  }

  /**
   * Tests the actual source file's MIME type before queuing PDF work.
   */
  private function isPdf($media): bool {
    $file = $this->mediaSource->getSourceFile($media);
    return $file && $file->getMimeType() === 'application/pdf';
  }

}
