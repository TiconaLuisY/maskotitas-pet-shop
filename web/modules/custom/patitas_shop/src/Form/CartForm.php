<?php

namespace Drupal\patitas_shop\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;

final class CartForm extends FormBase {

  public function getFormId(): string {
    return 'patitas_cart';
  }

  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['#cache']['max-age'] = 0;
    $form['#tree'] = TRUE;
    $form['#attributes']['class'][] = 'patitas-cart';
    $form['heading'] = ['#markup' => '<div class="page-heading"><span class="eyebrow">UN PASO MÁS CERCA DE SU FELICIDAD</span><h1>Tu carrito<span class="accent">.</span></h1><p>Revisa los favoritos de tu mejor amigo.</p></div>'];
    $carts = \Drupal::service('commerce_cart.cart_provider')->getCarts();
    $form_state->set('cart_ids', array_keys($carts));
    $has_items = FALSE;
    foreach ($carts as $cart) {
      if (!$cart->hasItems()) {
        continue;
      }
      $has_items = TRUE;
      $key = 'cart_' . $cart->id();
      $form[$key] = ['#type' => 'container', '#attributes' => ['class' => ['cart-box']]];
      $form[$key]['items'] = ['#type' => 'table', '#header' => [$this->t('Producto'), $this->t('Precio'), $this->t('Cantidad'), $this->t('Subtotal'), ''], '#tree' => TRUE, '#responsive' => TRUE];
      foreach ($cart->getItems() as $item) {
        $id = $item->id();
        $form[$key]['items'][$id]['title'] = ['#type' => 'link', '#title' => $item->getTitle(), '#url' => Url::fromRoute('patitas_shop.product', ['commerce_product' => $item->getPurchasedEntity()->getProductId()])];
        $form[$key]['items'][$id]['price'] = ['#markup' => 'S/ ' . number_format((float) $item->getUnitPrice()->getNumber(), 2)];
        $form[$key]['items'][$id]['quantity'] = ['#type' => 'number', '#title' => $this->t('Cantidad de @title', ['@title' => $item->getTitle()]), '#title_display' => 'invisible', '#default_value' => (int) $item->getQuantity(), '#min' => 1, '#max' => 100, '#step' => 1, '#size' => 3];
        $form[$key]['items'][$id]['subtotal'] = ['#markup' => 'S/ ' . number_format((float) $item->getTotalPrice()->getNumber(), 2)];
        $form[$key]['items'][$id]['remove'] = ['#type' => 'submit', '#value' => $this->t('Quitar'), '#name' => 'remove_' . $id, '#item_id' => $id, '#cart_id' => $cart->id(), '#submit' => ['::removeItem'], '#limit_validation_errors' => [], '#attributes' => ['class' => ['button--text']]];
      }
      $total = $cart->getTotalPrice();
      $form[$key]['total'] = ['#markup' => '<div class="cart-total">Total <strong>S/ ' . number_format((float) $total->getNumber(), 2) . '</strong></div>'];
      $form[$key]['checkout'] = ['#type' => 'link', '#title' => $this->t('Continuar con el pedido'), '#url' => Url::fromRoute('commerce_checkout.form', ['commerce_order' => $cart->id()]), '#attributes' => ['class' => ['button', 'button--primary']]];
    }
    if ($has_items) {
      $form['actions']['#type'] = 'actions';
      $form['actions']['submit'] = ['#type' => 'submit', '#value' => $this->t('Actualizar cantidades'), '#attributes' => ['class' => ['button', 'button--outline']]];
      $form['note'] = ['#markup' => '<p class="quiet">Tienda de demostración académica. Los pedidos no generan cobros ni entregas reales.</p>'];
    }
    else {
      $form['empty'] = ['#markup' => '<div class="empty-state"><span class="empty-paw">🐾</span><h2>Aquí caben muchas alegrías</h2><p>Tu carrito está vacío. Encuentra algo especial para tu mascota.</p><a class="button button--primary" href="/catalogo">Explorar productos →</a></div>'];
    }
    return $form;
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    foreach (\Drupal::service('commerce_cart.cart_provider')->getCarts() as $cart) {
      foreach ($cart->getItems() as $item) {
        $value = $form_state->getValue(['cart_' . $cart->id(), 'items', $item->id(), 'quantity']);
        if ($value !== NULL) {
          $item->setQuantity((string) (int) $value);
          \Drupal::service('commerce_cart.cart_manager')->updateOrderItem($cart, $item);
        }
      }
    }
    $this->messenger()->addStatus($this->t('Tu carrito está actualizado.'));
    $form_state->setRedirect('patitas_shop.cart');
  }

  public function removeItem(array &$form, FormStateInterface $form_state): void {
    $button = $form_state->getTriggeringElement();
    foreach (\Drupal::service('commerce_cart.cart_provider')->getCarts() as $cart) {
      if ((string) $cart->id() === (string) $button['#cart_id']) {
        foreach ($cart->getItems() as $item) {
          if ((string) $item->id() === (string) $button['#item_id']) {
            \Drupal::service('commerce_cart.cart_manager')->removeOrderItem($cart, $item);
          }
        }
      }
    }
    $this->messenger()->addStatus($this->t('Producto retirado del carrito.'));
    $form_state->setRedirect('patitas_shop.cart');
  }

}
