<?php

declare(strict_types=1);

namespace Drupal\lehigh_islandora\Cache;

use Drupal\Core\PageCache\ResponsePolicyInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps public browser responses in the context-aware Dynamic Page Cache.
 */
final class SourceBrowserPageCachePolicy implements ResponsePolicyInterface {

  /**
   * {@inheritdoc}
   */
  public function check(Response $response, Request $request): ?string {
    // Internal Page Cache ignores campus contexts and embargo max-age. Dynamic
    // Page Cache still caches these routes with their full access metadata.
    return str_starts_with((string) $request->attributes->get('_route'), 'lehigh_islandora.source_browser')
      ? self::DENY : NULL;
  }

}
