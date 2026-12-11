<?php

declare(strict_types=1);

namespace Drupal\helfi_navigation\Hook;

use Drupal\Core\Entity\EntityFormInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Hook\Order\OrderAfter;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\menu_link_content\Entity\MenuLinkContent;
use Drupal\menu_ui\MenuUiUtility;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Adds the menu link published status to the node form.
 */
final class NodeFormHooks {

  use StringTranslationTrait;

  /**
   * Constructs a new instance.
   *
   * @param \Closure(): \Drupal\menu_ui\MenuUiUtility $menuUiUtility
   *   Returns the menu UI utility. The service is fetched only when needed, so
   *   kernel tests can enable this module without the menu_ui module.
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $moduleHandler
   *   The module handler.
   */
  public function __construct(
    #[Autowire(new ServiceClosureArgument(new Reference(MenuUiUtility::class, ContainerInterface::IGNORE_ON_INVALID_REFERENCE)))]
    private readonly \Closure $menuUiUtility,
    private readonly ModuleHandlerInterface $moduleHandler,
  ) {
  }

  /**
   * Implements hook_form_BASE_FORM_ID_alter() for \Drupal\node\NodeForm.
   *
   * This must run after menu_ui, which adds the menu settings to the form
   * and the submit handler that saves the menu link.
   *
   * @phpstan-param array<string, mixed> $form
   */
  #[Hook('form_node_form_alter', order: new OrderAfter(modules: ['menu_ui']))]
  public function formNodeFormAlter(array &$form, FormStateInterface $form_state, string $form_id) : void {
    // Skip if node cannot be added to navigation.
    if (!isset($form['menu'])) {
      return;
    }

    $formObject = $form_state->getFormObject();
    assert($formObject instanceof EntityFormInterface);
    $node = $formObject->getEntity();
    assert($node instanceof NodeInterface);

    $defaults = ($this->menuUiUtility)()->getMenuLinkDefaults($node) + [
      'content_translation_status' => FALSE,
    ];

    if ($defaults['entity_id']) {
      $link = MenuLinkContent::load($defaults['entity_id']);

      if ($link->hasTranslation($node->language()->getId())) {
        $link = $link->getTranslation($node->language()->getId());
      }
      $defaults['content_translation_status'] = $link->get('content_translation_status')->value;
    }

    // Allow modules to hide content_translation_status field.
    $access_results = $this->moduleHandler->invokeAll('content_translation_status_access', [$form_id]);
    $access = TRUE;

    foreach ($access_results as $result) {
      if (!$result) {
        $access = FALSE;
        break;
      }
    }

    // Show menu link's 'published' field on node edit form.
    $form['menu']['content_translation_status'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Published in the main menu'),
      '#description' => $this->t('The selection will publish the page in hel.fi’s main and mobile menu. Set the selection as Published when you choose Provide a menu link from above. The page will not show up in the main menu or mobile menu without this selection.'),
      '#default_value' => $defaults['content_translation_status'],
      '#access' => $access,
    ];
    $form['actions']['submit']['#submit'][] = [self::class, 'submitNodeForm'];
  }

  /**
   * A form submit callback for ::formNodeFormAlter().
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public static function submitNodeForm(array $form, FormStateInterface $form_state) : void {
    $formObject = $form_state->getFormObject();
    assert($formObject instanceof EntityFormInterface);

    $values = $form_state->getValue('menu');
    $node = $formObject->getEntity();
    $langCode = $node->language()->getId();

    if (!empty($values['entity_id'])) {
      if (!$link = MenuLinkContent::load($values['entity_id'])) {
        return;
      }

      if ($link->hasTranslation($langCode)) {
        $link = $link->getTranslation($langCode);
      }

      // User needs Administer menus and menu links -permission for
      // this field to exist.
      if (isset($values['content_translation_status'])) {
        $link->set('content_translation_status', $values['content_translation_status'])
          ->save();
      }
    }
  }

}
