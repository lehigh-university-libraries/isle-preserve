<?php

declare(strict_types=1);

namespace Drupal\Tests\lehigh_islandora\Unit;

use Drupal\Core\PageCache\ResponsePolicyInterface;
use Drupal\lehigh_islandora\Cache\SourceBrowserPageCachePolicy;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Yaml\Yaml;

/**
 * Public browser routes retain campus-aware response caching and node access.
 */
#[Group('lehigh_islandora')]
final class SourceBrowserPageCachePolicyTest extends UnitTestCase {

  /**
   * Every browser route is public and bypasses context-blind page caching.
   */
  public function testPublicRoutes(): void {
    $routes = Yaml::parseFile(dirname(__DIR__, 3) . '/lehigh_islandora.routing.yml');
    $policy = new SourceBrowserPageCachePolicy();
    $response = new Response();
    $count = 0;
    foreach ($routes as $name => $route) {
      $request = new Request();
      $request->attributes->set('_route', $name);
      if (str_starts_with($name, 'lehigh_islandora.source_browser')) {
        $count++;
        $this->assertArrayNotHasKey('_role', $route['requirements']);
        $this->assertSame('access content', $route['requirements']['_permission']);
        if (isset($route['options']['parameters']['node'])) {
          $this->assertSame('node.view', $route['requirements']['_entity_access']);
        }
        $this->assertSame(ResponsePolicyInterface::DENY, $policy->check($response, $request));
      }
      else {
        $this->assertNull($policy->check($response, $request));
      }
    }
    $this->assertArrayNotHasKey('lehigh_islandora.source_browser', $routes);
    $this->assertSame(7, $count);
  }

}
