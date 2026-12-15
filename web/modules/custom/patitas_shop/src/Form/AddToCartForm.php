<?php

namespace Drupal\patitas_shop\Form;

use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;

final class AddToCartForm extends FormBase {

  public function getFormId(): string {
    return 'patitas_add_to_cart';
  }

  public function buildForm(array $form, FormStateInterface $form_state, ?ProductVariationInterface $variation = NULL): array {
    if (!$variation || !$variation->isPublished()) {
      return $form;
    }
    $form_state->set('variation_id', $variation->id());
    $form['quantity'] = ['#type' => 'number', '#title' => $this->t('Cantidad'), '#default_value' => 1, '#min' => 1, '#max' => 20, '#step' => 1, '#required' => TRUE];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = ['#type' => 'submit', '#value' => $this->t('Añadir al carrito'), '#attributes' => ['class' => ['button', 'button--primary']]];
    return $form;
  }

  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $q = filter_var($form_state->getValue('quantity'), FILTER_VALIDATE_INT);
    if ($q === FALSE || $q < 1 || $q > 20) {
      $form_state->setErrorByName('quantity', $this->t('Elige entre 1 y 20 unidades.'));
    }
    $variation = \Drupal::entityTypeManager()->getStorage('commerce_product_variation')->load($form_state->get('variation_id'));
    if (!$variation || !$variation->isPublished() || !$variation->getProduct()->access('view')) {
      $form_state->setErrorByName('quantity', $this->t('Este producto ya no está disponible.'));
    }
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $variation = \Drupal::entityTypeManager()->getStorage('commerce_product_variation')->load($form_state->get('variation_id'));
    $stores = $variation->getProduct()->getStores();
    $store = reset($stores);
    $provider = \Drupal::service('commerce_cart.cart_provider');
    $cart = $provider->getCart('default', $store) ?: $provider->createCart('default', $store);
    \Drupal::service('commerce_cart.cart_manager')->addEntity($cart, $variation, (string) $form_state->getValue('quantity'));
    $this->messenger()->addStatus($this->t('@title se añadió a tu carrito.', ['@title' => $variation->getProduct()->getTitle()]));
    $form_state->setRedirect('patitas_shop.cart');
  }

}
