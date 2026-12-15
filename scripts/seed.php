<?php

/** Run with: vendor/bin/drush php:script scripts/seed.php */

use Drupal\block\Entity\Block;
use Drupal\commerce_payment\Entity\PaymentGateway;
use Drupal\commerce_product\Entity\Product;
use Drupal\commerce_product\Entity\ProductVariation;
use Drupal\commerce_store\Entity\Store;
use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\user\Entity\Role;
use Drupal\commerce_price\Price;

\Drupal::service('commerce_price.currency_importer')->import('PEN');
$brand = 'Maskotitas';
$store_storage = \Drupal::entityTypeManager()->getStorage('commerce_store');
$stores = $store_storage->loadByProperties(['name' => $brand]) ?: $store_storage->loadByProperties(['name' => 'Patitas']);
$store = $stores ? reset($stores) : Store::create([
  'type' => 'online', 'name' => $brand, 'mail' => 'tienda@maskotitas.example',
  'default_currency' => 'PEN', 'timezone' => 'America/Lima', 'is_default' => TRUE,
  'address' => ['country_code' => 'PE', 'administrative_area' => 'LIM', 'locality' => 'Lima', 'address_line1' => 'Tienda de demostración'],
  'billing_countries' => ['PE'],
]);
$store->set('name', $brand);
$store->save();

$fields = [
  'field_pet' => ['Mascota', 'string'],
  'field_category' => ['Categoría', 'string'],
  'field_description' => ['Descripción para la tienda', 'string_long'],
  'field_art' => ['Archivo de ilustración', 'string'],
  'field_color' => ['Color de fondo', 'string'],
  'field_label' => ['Etiqueta destacada', 'string'],
  'field_weight' => ['Presentación', 'string'],
];
foreach ($fields as $name => [$label, $type]) {
  if (!FieldStorageConfig::loadByName('commerce_product', $name)) {
    FieldStorageConfig::create(['field_name' => $name, 'entity_type' => 'commerce_product', 'type' => $type, 'cardinality' => 1])->save();
  }
  if (!FieldConfig::loadByName('commerce_product', 'default', $name)) {
    FieldConfig::create(['field_name' => $name, 'entity_type' => 'commerce_product', 'bundle' => 'default', 'label' => $label])->save();
  }
}
$display = EntityFormDisplay::load('commerce_product.default.default');
foreach ($fields as $name => [$label, $type]) {
  $display->setComponent($name, ['type' => $type === 'string_long' ? 'string_textarea' : 'string_textfield']);
}
$display->save();

$products = [
  ['PAT-001', 'Alimento natural para perros', '79.90', 'perros', 'Alimentos', 'Nutrición para sus aventuras de cada día. Alimento seco de ejemplo para perros adultos, con pollo y arroz. Revisa siempre la etiqueta real y las necesidades de tu mascota antes de elegir un alimento.', 'dog-food.svg', 'sand', 'Para cada día', 'Bolsa · 3 kg'],
  ['PAT-002', 'Pelota de cuerda', '24.90', 'perros', 'Juguetes', 'Una pelota tejida de algodón para compartir juegos con tu perro. Úsala bajo supervisión y retírala si se deteriora. Imagen y características de demostración.', 'rope.svg', 'sage', 'A jugar', 'Talla única'],
  ['PAT-003', 'Alimento natural para gatos', '64.90', 'gatos', 'Alimentos', 'Alimento seco de ejemplo para gatos adultos, con salmón y arroz. Una opción para ilustrar el catálogo. Las necesidades nutricionales deben consultarse con un profesional veterinario.', 'cat-food.svg', 'peach', '', 'Bolsa · 1.5 kg'],
  ['PAT-004', 'Cama nube', '119.90', 'ambos', 'Descanso', 'Un rincón suave para sus mejores siestas. Cama redonda de ejemplo, con borde acolchado y base antideslizante. Comprueba las medidas para elegir el tamaño adecuado.', 'bed.svg', 'rose', 'Hora de la siesta', 'Diámetro · 60 cm'],
  ['PAT-005', 'Comedero de cerámica', '34.90', 'ambos', 'Accesorios', 'Un plato sencillo y resistente para su rutina de alimentación. Cerámica esmaltada de ejemplo, fácil de limpiar. Lávalo después de cada uso.', 'bowl.svg', 'blue', '', 'Capacidad · 500 ml'],
  ['PAT-006', 'Ratón de fieltro', '16.90', 'gatos', 'Juguetes', 'Un pequeño compañero para grandes persecuciones. Juguete de fieltro de ejemplo para gatos. Supervisa el juego y guarda el juguete si se sueltan piezas.', 'mouse.svg', 'sand', 'Para curiosos', 'Largo · 12 cm'],
  ['PAT-007', 'Arnés de paseo', '49.90', 'perros', 'Accesorios', 'Para paseos juntos y nuevas aventuras. Arnés ajustable de ejemplo, con tejido suave y cierre de seguridad. Ajusta la talla siguiendo las instrucciones del fabricante.', 'harness.svg', 'peach', '', 'Talla · M'],
  ['PAT-008', 'Manta de abrazos', '39.90', 'ambos', 'Descanso', 'Una capa extra de comodidad para descansar en casa. Manta de ejemplo, suave y lavable. Sus dimensiones son ilustrativas para este proyecto académico.', 'blanket.svg', 'sage', '', 'Medidas · 80 × 100 cm'],
];
foreach ($products as [$sku, $title, $price, $pet, $category, $description, $art, $color, $label, $weight]) {
  $existing = \Drupal::entityTypeManager()->getStorage('commerce_product_variation')->loadByProperties(['sku' => $sku]);
  if ($existing) {
    continue;
  }
  $variation = ProductVariation::create(['type' => 'default', 'sku' => $sku, 'title' => $title, 'status' => 1, 'price' => new Price($price, 'PEN')]);
  $variation->save();
  $product = Product::create([
    'type' => 'default', 'title' => $title, 'status' => 1, 'stores' => [$store], 'variations' => [$variation],
    'field_pet' => $pet, 'field_category' => $category, 'field_description' => $description,
    'field_art' => $art, 'field_color' => $color, 'field_label' => $label, 'field_weight' => $weight,
  ]);
  $product->save();
}

if (!PaymentGateway::load('demo_pickup')) {
  PaymentGateway::create([
    'id' => 'demo_pickup', 'label' => 'Pago al recoger (demostración)', 'plugin' => 'manual',
    'configuration' => ['display_label' => 'Pago al recoger (demostración)', 'instructions' => ['value' => 'Pedido de prueba confirmado. No se cobra dinero ni se realizan entregas.', 'format' => 'plain_text'], 'mode' => 'n/a', 'collect_billing_information' => FALSE],
    'status' => TRUE, 'conditions' => [], 'conditionOperator' => 'AND',
  ])->save();
}
\Drupal::configFactory()->getEditable('commerce_order.commerce_order_type.default')->set('sendReceipt', FALSE)->save();
$flow = \Drupal::configFactory()->getEditable('commerce_checkout.commerce_checkout_flow.default');
$flow->set('configuration.panes.login.step', '_disabled')
  ->set('configuration.panes.completion_register.step', '_disabled')
  ->set('configuration.panes.completion_message.message.value', '¡Gracias por tu pedido! Tu número de pedido es [commerce_order:order_number]. Esta es una demostración académica: no se realizará ningún cobro ni entrega.')
  ->set('configuration.panes.completion_message.message.format', 'plain_text')
  ->save();
foreach (['anonymous', 'authenticated'] as $role_id) {
  $role = Role::load($role_id);
  foreach (['access content', 'view commerce_product', 'access checkout'] as $permission) {
    $role->grantPermission($permission);
  }
  $role->save();
}

\Drupal::service('theme_installer')->install(['patitas']);
\Drupal::configFactory()->getEditable('system.theme')->set('default', 'patitas')->save();
foreach (['patitas_content' => 'system_main_block', 'patitas_messages' => 'system_messages_block', 'patitas_tabs' => 'local_tasks_block'] as $id => $plugin) {
  if (!Block::load($id)) {
    Block::create(['id' => $id, 'theme' => 'patitas', 'region' => 'content', 'plugin' => $plugin, 'weight' => $plugin === 'system_main_block' ? 0 : -10, 'settings' => ['label_display' => FALSE], 'status' => TRUE])->save();
  }
}
foreach (\Drupal::entityTypeManager()->getStorage('block')->loadByProperties(['theme' => 'patitas']) as $block) {
  if (!in_array($block->id(), ['patitas_content', 'patitas_messages', 'patitas_tabs'], TRUE)) {
    $block->disable()->save();
  }
}
\Drupal::configFactory()->getEditable('system.site')->set('name', $brand)->set('slogan', 'Su felicidad empieza aquí')->set('page.front', '/inicio')->save();
\Drupal::configFactory()->getEditable('system.date')->set('timezone.default', 'America/Lima')->save();
\Drupal::configFactory()->getEditable('system.performance')->set('css.preprocess', FALSE)->set('js.preprocess', FALSE)->save();
\Drupal::configFactory()->getEditable('user.settings')->set('register', 'admin_only')->save();
echo "$brand está configurada: tienda PEN y pedidos de demostración.\n";
