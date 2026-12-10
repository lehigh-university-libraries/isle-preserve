<?php

namespace Drupal\islandora_scribe\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\islandora_scribe\Integration;
use Drupal\islandora_scribe\RuntimeSettings;
use Drupal\islandora_scribe\SignedEvent;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Receives signed Scribe publication and correlation callbacks.
 */
final class WebhookController extends ControllerBase {

  public function __construct(private Integration $integration, private RuntimeSettings $settings, private LoggerInterface $callbackLogger) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static($container->get('islandora_scribe.integration'), $container->get('islandora_scribe.settings'), $container->get('logger.channel.islandora_scribe'));
  }

  /**
   * Receives a signed publication event.
   */
  public function publication(Request $request): Response {
    return $this->receive($request, FALSE);
  }

  /**
   * Receives a signed resource correlation.
   */
  public function correlation(Request $request): Response {
    return $this->receive($request, TRUE);
  }

  /**
   * Receives a signed book metadata or correlation request from Scyllaridae.
   */
  public function book(Request $request): Response {
    return $this->receive($request, TRUE, TRUE);
  }

  /**
   * Verifies and dispatches a signed callback.
   */
  private function receive(Request $request, bool $correlation, bool $book = FALSE): Response {
    $endpoint = $book ? 'book' : ($correlation ? 'correlation' : 'webhook');
    if (!$request->isSecure()) {
      $this->callbackLogger->warning('Scribe @endpoint callback rejected: insecure_request.', ['@endpoint' => $endpoint]);
      return new Response('', 400);
    }
    $stage = 'settings';
    try {
      $settings = $this->settings->get();
      $stage = 'body';
      // Bound the body even for requests without Content-Length.
      $stream = $request->getContent(TRUE);
      $limit = $book ? 1048576 : SignedEvent::MAX_BODY;
      $body = stream_get_contents($stream, $limit + 1);
      $stage = 'signed_delivery';
      $data = SignedEvent::decode($body, $request->headers->get('X-Scribe-Timestamp', ''), $request->headers->get('X-Scribe-Signature', ''), $settings[$correlation ? 'correlation_secret' : 'webhook_secret'], time(), $limit);
      $stage = $correlation ? 'correlation' : 'publication';
      if ($book) {
        return new JsonResponse($this->integration->bookCallback($data));
      }
      if ($correlation) {
        if (isset($data['phase'])) {
          return new JsonResponse($this->integration->reprocessCallback($data));
        }
        $this->integration->correlate($data);
      }
      else {
        $queueId = $this->integration->accept($data);
        if ($queueId !== NULL) {
          $this->integration->applyNow($data['id'], $queueId);
        }
      }
      return new Response('', 204);
    }
    catch (\InvalidArgumentException | \JsonException $e) {
      // Log fixed categories only, never payloads or arbitrary exception text.
      $reason = $e instanceof \JsonException ? 'invalid_json' : match ($e->getMessage()) {
        'Delivery body exceeds limit.' => 'body_too_large',
        'Invalid delivery timestamp.' => 'invalid_timestamp',
        'Delivery timestamp outside allowed window.' => 'expired_timestamp',
        'Invalid delivery signature format.' => 'invalid_signature_format',
        'Delivery signature mismatch.' => 'signature_mismatch',
        'Invalid delivery.' => 'invalid_payload',
        'Invalid operation.' => 'invalid_operation',
        'Invalid correlation tuple.' => 'tuple_mismatch',
        'Operation already associated.' => 'operation_conflict',
        'Resource already associated.' => 'resource_conflict',
        'Unknown derivative.' => 'mapping_missing',
        'Invalid workspace or image.' => 'invalid_resource',
        'Invalid publication event.' => 'invalid_publication_event',
        'Publication resource mismatch.' => 'publication_resource_mismatch',
        'Invalid publication revision.' => 'invalid_publication_revision',
        default => 'invalid_callback_data',
      };
      $this->callbackLogger->warning('Scribe @endpoint callback rejected at @stage: @reason.', [
        '@endpoint' => $endpoint,
        '@stage' => $stage,
        '@reason' => $reason,
      ]);
      return new Response('', 400);
    }
    catch (\Throwable $e) {
      $this->callbackLogger->error('Scribe @endpoint callback failed at @stage: @exception_type.', [
        '@endpoint' => $endpoint,
        '@stage' => $stage,
        '@exception_type' => get_class($e),
      ]);
      return new Response('', 503);
    }
  }

}
