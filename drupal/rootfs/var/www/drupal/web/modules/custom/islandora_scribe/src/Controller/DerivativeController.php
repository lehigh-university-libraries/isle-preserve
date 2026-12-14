<?php

namespace Drupal\islandora_scribe\Controller;

use Drupal\islandora_scribe\Integration;
use Drupal\islandora\Controller\MediaSourceController;
use Drupal\media\MediaTypeInterface;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\TermInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Receives the initial Scribe hOCR derivative.
 */
final class DerivativeController extends MediaSourceController {
  /**
   * The Scribe integration service.
   */
  private Integration $integration;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    $controller = parent::create($container);
    $controller->integration = $container->get('islandora_scribe.integration');
    return $controller;
  }

  /**
   * Verifies and dispatches a signed callback.
   */
  public function receive(string $operation, NodeInterface $node, MediaTypeInterface $media_type, TermInterface $taxonomy_term, Request $request): Response {
    try {
      $this->integration->initialDerivative($operation, $node, $media_type, $taxonomy_term, $request->getContent(TRUE), $request->headers->get('Content-Location', ''));
      return new Response('', 204);
    }
    catch (\InvalidArgumentException $e) {
      return new Response('', 400);
    }
    catch (\Throwable $e) {
      return new Response('', 503);
    }
  }

  /**
   * Store a PDF against a still-current source without overwriting the master.
   */
  public function receivePdf(string $operation, NodeInterface $node, MediaTypeInterface $media_type, TermInterface $taxonomy_term, string $source, string $source_file, Request $request): Response {
    $key = 'islandora_scribe:pdf:' . $node->id();
    $lock = \Drupal::lock();
    if (!$lock->acquire($key, 3600)) {
      return new Response('', 409);
    }
    try {
      $location = 'private://derivatives/scribe-pdf/' . $node->id() . '/' . $operation . '.pdf';
      if ($media_type->id() !== 'document' || $taxonomy_term->get('field_external_uri')->uri !== 'http://pcdm.org/use#OriginalFile' ||
          $request->headers->get('Content-Location') !== $location ||
          strtolower(trim(explode(';', $request->headers->get('Content-Type', ''))[0])) !== 'application/pdf') {
        return new Response('', 400);
      }
      $masterTerm = $this->utils->getTermForUri('http://pcdm.org/use#PreservationMasterFile');
      $originalTerm = $this->utils->getTermForUri('http://pcdm.org/use#OriginalFile');
      if (!$masterTerm || !$originalTerm) {
        return new Response('', 409);
      }
      $master = $this->utils->getMediaWithTerm($node, $masterTerm);
      $original = $this->utils->getMediaWithTerm($node, $originalTerm);
      $originalFile = $original ? $this->service->getSourceFile($original) : NULL;
      if ($originalFile && $originalFile->getFileUri() === $location) {
        return new Response('', 204);
      }
      $reservation = \Drupal::state()->get($key);
      if (!is_array($reservation) || ($reservation['operation'] ?? '') !== $operation ||
          ($reservation['original_media'] ?? '') !== ($original ? (string) $original->id() : '') ||
          ($reservation['original_file'] ?? '') !== ($originalFile ? (string) $originalFile->id() : '') ||
          ($reservation['original_changed'] ?? NULL) !== ($originalFile ? $originalFile->getChangedTime() : NULL) ||
          ($reservation['original_size'] ?? NULL) !== ($originalFile ? $originalFile->getSize() : NULL)) {
        return new Response('', 409);
      }
      $masterFile = $master ? $this->service->getSourceFile($master) : NULL;
      $expected = $masterFile && $masterFile->getMimeType() === 'application/pdf' ? $master : $original;
      $expectedFile = $expected ? $this->service->getSourceFile($expected) : NULL;
      if (!$expected || !$expectedFile || (string) $expected->id() !== $source || (string) $expectedFile->id() !== $source_file ||
          ($reservation['source_changed'] ?? NULL) !== $expectedFile->getChangedTime() ||
          ($reservation['source_size'] ?? NULL) !== $expectedFile->getSize()) {
        return new Response('', 409);
      }
      $stream = $request->getContent(TRUE);
      if (fread($stream, 5) !== '%PDF-' || fseek($stream, 0) !== 0) {
        return new Response('', 400);
      }
      if ($master && $original && $master->id() === $original->id()) {
        // Keep the preservation source visible until the replacement is ready.
        // Roll back the media-use change if saving the replacement fails.
        $transaction = $this->database->startTransaction();
        try {
          $uses = array_values(array_filter($master->get('field_media_use')->getValue(), fn($item) => (int) $item['target_id'] !== (int) $originalTerm->id()));
          $master->set('field_media_use', $uses);
          $master->save();
          $this->service->putToNode($node, $media_type, $originalTerm, $stream, 'application/pdf', $location);
        }
        catch (\Throwable $e) {
          $transaction->rollBack();
          throw $e;
        }
      }
      elseif ($original) {
        if ($original->bundle() !== 'document') {
          return new Response('', 409);
        }
        $this->service->putToMedia($original, 'field_media_document', $stream, 'application/pdf', $location);
      }
      else {
        $this->service->putToNode($node, $media_type, $originalTerm, $stream, 'application/pdf', $location);
      }
      return new Response('', 204);
    }
    catch (\Throwable $e) {
      return new Response('', 503);
    }
    finally {
      $lock->release($key);
    }
  }

}
