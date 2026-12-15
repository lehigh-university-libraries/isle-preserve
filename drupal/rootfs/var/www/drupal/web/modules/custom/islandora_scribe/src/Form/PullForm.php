<?php

namespace Drupal\islandora_scribe\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\islandora_scribe\Integration;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Pulls one authorized mapped page from Scribe.
 */
final class PullForm extends FormBase {

  /**
   * Constructs the pull form.
   *
   * @param \Drupal\islandora_scribe\Integration $integration
   *   The Scribe integration service.
   */
  public function __construct(private Integration $integration) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static($container->get('islandora_scribe.integration'));
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'islandora_scribe_pull';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?NodeInterface $node = NULL) {
    $options = $node ? $this->integration->pullOptionsForNode($node) : [];
    $form['#cache']['max-age'] = 0;
    if (!$options) {
      $form['image'] = ['#type' => 'hidden', '#value' => 0];
      $form['description'] = ['#markup' => $this->t('Find and import the Scribe transcription for this node, including unpublished edits.')];
      $form['scribe_image_id'] = [
        '#type' => 'number',
        '#title' => $this->t('Scribe image ID'),
        '#description' => $this->t('Required only when the matching Scribe item contains multiple images.'),
        '#min' => 1,
      ];
      $form['actions']['submit'] = ['#type' => 'submit', '#value' => $this->t('Pull transcription')];
      return $form;
    }
    $form['image'] = [
      '#type' => 'select',
      '#title' => $this->t('Page'),
      '#options' => $options,
      '#required' => TRUE,
      '#description' => $this->t('Imports the current Scribe revision, including unpublished edits.'),
    ];
    $form['actions']['submit'] = ['#type' => 'submit', '#value' => $this->t('Pull transcription')];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $node = $this->getRouteMatch()->getParameter('node');
    $imageId = (int) $form_state->getValue('image');
    if (!$node instanceof NodeInterface || !$this->integration->canPullNode($node) || ($imageId && !isset($this->integration->pullOptionsForNode($node)[$imageId]))) {
      throw new AccessDeniedHttpException();
    }
    try {
      $selected = $form_state->getValue('scribe_image_id');
      $revision = $imageId ? $this->integration->pull($imageId) : $this->integration->pullNode((int) $node->id(), $selected ? (int) $selected : NULL);
      $this->messenger()->addStatus($this->t('Imported Scribe revision @revision.', ['@revision' => $revision]));
      $form_state->setRedirect('entity.node.canonical', ['node' => $node->id()]);
    }
    catch (\Throwable $e) {
      $this->messenger()->addError($this->t('The transcription could not be imported. Check the Scribe mapping and Drupal logs.'));
      \Drupal::logger('islandora_scribe')->warning('Manual Scribe pull failed for image @image: @type.', [
        '@image' => $imageId,
        '@type' => get_class($e),
      ]);
    }
  }

}
