<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_navigation\Kernel\Hook;

use Drupal\Core\Form\FormState;
use Drupal\helfi_navigation\Hook\NodeFormHooks;
use Drupal\menu_link_content\Entity\MenuLinkContent;
use Drupal\menu_link_content\MenuLinkContentInterface;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\Tests\helfi_navigation\Kernel\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the node form hooks.
 */
#[Group('helfi_navigation')]
#[RunTestsInSeparateProcesses]
class NodeFormHooksTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'field',
    'filter',
    'text',
    'node',
    'menu_ui',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp() : void {
    parent::setUp();

    $this->installEntitySchema('node');
    $this->installConfig(['filter', 'node']);
    $this->installSchema('node', ['node_access']);

    NodeType::create([
      'type' => 'page',
      'name' => 'Page',
      'third_party_settings' => [
        'menu_ui' => [
          'available_menus' => ['main'],
          'parent' => 'main:',
        ],
      ],
    ])->save();
    NodeType::create([
      'type' => 'article',
      'name' => 'Article',
      'third_party_settings' => [
        'menu_ui' => [
          'available_menus' => [],
          'parent' => '',
        ],
      ],
    ])->save();

    $this->setUpCurrentUser(permissions: [
      'administer menu',
      'administer nodes',
      'bypass node access',
    ]);
  }

  /**
   * Creates a node with a link in the main menu.
   *
   * @param bool $published
   *   Whether the menu link is published.
   *
   * @return array{\Drupal\node\NodeInterface, \Drupal\menu_link_content\MenuLinkContentInterface}
   *   The node and the menu link.
   */
  private function createNodeWithMenuLink(bool $published) : array {
    $node = Node::create(['type' => 'page', 'title' => 'Page', 'langcode' => 'en']);
    $node->save();

    $link = MenuLinkContent::create([
      'title' => 'Page',
      'link' => ['uri' => 'entity:node/' . $node->id()],
      'menu_name' => 'main',
      'langcode' => 'en',
      'content_translation_status' => $published,
    ]);
    $link->save();

    return [$node, $link];
  }

  /**
   * Builds the node edit form.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node.
   *
   * @return array<string, mixed>
   *   The form.
   */
  private function buildNodeForm(NodeInterface $node) : array {
    return $this->container->get('entity.form_builder')->getForm($node);
  }

  /**
   * Tests that the published checkbox is added to the menu settings.
   */
  public function testFormAlter() : void {
    [$node] = $this->createNodeWithMenuLink(TRUE);
    $form = $this->buildNodeForm($node);

    $this->assertArrayHasKey('content_translation_status', $form['menu']);
    $this->assertEquals('checkbox', $form['menu']['content_translation_status']['#type']);
    $this->assertEquals(1, $form['menu']['content_translation_status']['#default_value']);
    $this->assertTrue($form['menu']['content_translation_status']['#access']);

    // The submit handler must run after the menu_ui handler that saves the
    // menu link.
    $submit = $form['actions']['submit']['#submit'];
    $this->assertSame([NodeFormHooks::class, 'submitNodeForm'], end($submit));
    $this->assertLessThan(
      array_search([NodeFormHooks::class, 'submitNodeForm'], $submit, TRUE),
      array_search('menu_ui_form_node_form_submit', $submit, TRUE),
    );

    // A node without a menu link defaults to unpublished.
    $node = Node::create(['type' => 'page', 'title' => 'Page 2']);
    $node->save();
    $form = $this->buildNodeForm($node);
    $this->assertFalse($form['menu']['content_translation_status']['#default_value']);
  }

  /**
   * Tests that nothing is added when the node can't be added to a menu.
   */
  public function testFormAlterWithoutMenu() : void {
    $node = Node::create(['type' => 'article', 'title' => 'Article']);
    $node->save();
    $form = $this->buildNodeForm($node);

    $this->assertArrayNotHasKey('content_translation_status', $form['menu'] ?? []);
  }

  /**
   * Tests that the submit callback saves the published status.
   */
  public function testSubmit() : void {
    [$node, $link] = $this->createNodeWithMenuLink(FALSE);

    $formObject = $this->container->get('entity_type.manager')
      ->getFormObject('node', 'default')
      ->setEntity($node);
    $formState = (new FormState())->setFormObject($formObject);

    // Nothing is saved without a menu link.
    $formState->setValue('menu', ['entity_id' => 0, 'content_translation_status' => 1]);
    NodeFormHooks::submitNodeForm([], $formState);
    $formState->setValue('menu', ['entity_id' => 999, 'content_translation_status' => 1]);
    NodeFormHooks::submitNodeForm([], $formState);
    $this->assertEquals(0, $this->reloadLink($link)->get('content_translation_status')->value);

    $formState->setValue('menu', ['entity_id' => $link->id(), 'content_translation_status' => 1]);
    NodeFormHooks::submitNodeForm([], $formState);
    $this->assertEquals(1, $this->reloadLink($link)->get('content_translation_status')->value);
  }

  /**
   * Reloads the given menu link.
   *
   * @param \Drupal\menu_link_content\MenuLinkContentInterface $link
   *   The menu link.
   *
   * @return \Drupal\menu_link_content\MenuLinkContentInterface
   *   The reloaded menu link.
   */
  private function reloadLink(MenuLinkContentInterface $link) : MenuLinkContentInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('menu_link_content');
    $storage->resetCache([$link->id()]);
    $reloaded = $storage->load($link->id());
    $this->assertInstanceOf(MenuLinkContentInterface::class, $reloaded);
    return $reloaded;
  }

}
