<?php

namespace Drupal\Tests\lehigh_islandora\Unit;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\lehigh_islandora\EventSubscriber\RedirectCollections;
use Drupal\node\Entity\Node;
use Drupal\Tests\UnitTestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Tests the optional journal browser redirect.
 *
 * @group lehigh_islandora
 */
final class JournalBrowserRedirectTest extends UnitTestCase {

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    \Drupal::unsetContainer();
    parent::tearDown();
  }

  /**
   * The switch defaults to off and redirects eligible nodes when enabled.
   */
  public function testRedirectSwitch(): void {
    require_once dirname(__DIR__, 3) . '/src/EventSubscriber/RedirectCollections.php';
    $source = $this->createMock(Node::class);
    $source->method('id')->willReturn('42');
    $issue = $this->createMock(Node::class);
    $issue->method('id')->willReturn('43');
    $page = $this->createMock(Node::class);
    $page->method('id')->willReturn('44');
    $unrelated = $this->createMock(Node::class);
    $unrelated->method('id')->willReturn('45');

    $repository = new class($source) {

      public function __construct(private Node $source) {}

      /**
       * Returns enabled sources.
       */
      public function getSources(): array {
        return [$this->source];
      }

      /**
       * Checks source membership.
       */
      public function isDescendantOf(Node $node, Node $source): bool {
        return in_array($node->id(), ['43', '44'], TRUE);
      }

      /**
       * Returns selectable issues.
       */
      public function getIssueSummaries(Node $node): array {
        return [43 => []];
      }

    };
    $resolver = new class {

      /**
       * Resolves an issue for a node.
       */
      public function getIssueId(Node $node, array $issues): ?int {
        return 43;
      }

    };
    $generator = new class {

      /**
       * Builds the browser URL.
       */
      public function generateFromRoute($route, $parameters, $options, $collect): string {
        return '/pfaffs?' . http_build_query($options['query']);
      }

    };
    $container = new ContainerBuilder();
    $container->set('lehigh_islandora.journal_browser.repository', $repository);
    $container->set('lehigh_islandora.source_browser.target_resolver', $resolver);
    $container->set('url_generator', $generator);
    \Drupal::setContainer($container);

    $method = new \ReflectionMethod(RedirectCollections::class, 'redirectToBrowser');
    $kernel = $this->createMock(HttpKernelInterface::class);
    foreach ([NULL, FALSE, 0, '0', TRUE, 1, '1'] as $enabled) {
      $config = $this->createMock(ImmutableConfig::class);
      $config->method('get')->with('redirect_nodes')->willReturn($enabled);
      $factory = $this->createMock(ConfigFactoryInterface::class);
      $factory->method('get')->with('lehigh_islandora.journal_browser')->willReturn($config);
      $subscriber = new RedirectCollections($factory);
      foreach ([
        [$source, '/node/42', '/pfaffs?source=42'],
        [$issue, '/node/43?pageNumber=2', '/pfaffs?source=42&issue=43&pageNumber=2'],
        [$page, '/node/44', '/pfaffs?source=42&issue=43&page=44'],
        [$unrelated, '/node/45', NULL],
      ] as [$node, $path, $expected]) {
        $event = new RequestEvent($kernel, Request::create($path), HttpKernelInterface::MAIN_REQUEST);
        $method->invoke($subscriber, $event, $node);
        self::assertSame($enabled ? $expected : NULL, $event->getResponse()?->headers->get('Location'));
      }
    }
  }

}
