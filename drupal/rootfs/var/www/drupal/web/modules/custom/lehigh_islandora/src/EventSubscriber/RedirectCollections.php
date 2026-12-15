<?php

declare(strict_types=1);

namespace Drupal\lehigh_islandora\EventSubscriber;

use Drupal\Core\Url;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\node\Entity\Node;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Redirect collections to their View.
 */
final class RedirectCollections implements EventSubscriberInterface {

  /**
   * Constructs the redirect subscriber.
   */
  public function __construct(private ConfigFactoryInterface $configFactory) {}

  /**
   * Redirect collections to their View.
   *
   * @param \Symfony\Component\HttpKernel\Event\RequestEvent $event
   *   The event to process.
   */
  public function rc(RequestEvent $event) : void {
    $request = $event->getRequest();
    // See if we're dealing with a canonical node request.
    $path = $request->getPathInfo();
    $regex = '/^\/node\/\d+$/';
    if (preg_match($regex, $path)) {
      // Don't redirect REST CUD requests.
      if (!$request->isMethod('GET')) {
        return;
      }

      // Don't redirect ?_format= requests.
      $format = $request->query->get('_format');
      if ($format) {
        return;
      }

      // Get the node ID from the path.
      $path = ltrim($path, '/');
      $path_parts = explode('/', $path);
      if (isset($path_parts[1]) && is_numeric($path_parts[1])) {
        $nid = (int) $path_parts[1];
      }
      else {
        return;
      }

      // If this is a collection, redirect it to the view.
      $node = Node::load($nid);
      if (!$node || !$event->isMainRequest() || !$node->access('view')) {
        return;
      }
      $this->redirectToBrowser($event, $node);
      if ($event->hasResponse()) {
        return;
      }
      if (lehigh_site_support_identify_collection($node, TRUE)) {
        $url = Url::fromRoute('view.browse.main', ['node' => $node->id()]);
        $redirect = new RedirectResponse($url->toString());
        $event->setResponse($redirect);
      }
    }
  }

  /**
   * Redirects enabled collections and their descendants to the Pfaffs browser.
   */
  private function redirectToBrowser(RequestEvent $event, Node $node): void {
    if (!$this->configFactory->get('lehigh_islandora.journal_browser')->get('redirect_nodes')) {
      return;
    }

    $request = $event->getRequest();
    $repository = \Drupal::service('lehigh_islandora.journal_browser.repository');
    $targets = \Drupal::service('lehigh_islandora.source_browser.target_resolver');
    foreach ($repository->getSources() as $source) {
      if ($source->id() !== $node->id() && !$repository->isDescendantOf($node, $source)) {
        continue;
      }
      $query = ['source' => $source->id()];
      if ($source->id() !== $node->id()) {
        $issue_id = $targets->getIssueId($node, $repository->getIssueSummaries($source));
        if (!$issue_id) {
          continue;
        }
        $query['issue'] = $issue_id;
        if ($issue_id !== (int) $node->id()) {
          $query['page'] = $node->id();
        }
        $page_number = $request->query->get('pageNumber');
        if (is_scalar($page_number) && ctype_digit((string) $page_number)) {
          $query['pageNumber'] = $page_number;
        }
      }
      // With no Location fragment, browsers retain the incoming cdmzoom hash.
      $url = Url::fromRoute('lehigh_islandora.source_browser_landing', [], ['query' => $query]);
      $event->setResponse(new RedirectResponse($url->toString()));
      return;
    }
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      KernelEvents::REQUEST => [
        ['rc'],
      ],
    ];
  }

}
