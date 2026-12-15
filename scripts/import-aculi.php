<?php

/** Import the verified snapshot with drush php:script scripts/import-aculi.php. */

use Drupal\commerce_price\Price;
use Drupal\commerce_product\Entity\Product;
use Drupal\commerce_product\Entity\ProductVariation;
use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;

$root = dirname(DRUPAL_ROOT);
$file = is_file($root . '/data/aculi-foods.json') ? '/data/aculi-foods.json' : '/data/aculi-products.json';
$snapshot = json_decode(file_get_contents($root . $file), TRUE, 32, JSON_THROW_ON_ERROR);
$foods_only = ($snapshot['scope'] ?? '') === 'foods';
if (empty($snapshot['products'])) {
  throw new RuntimeException('No se puede importar un catálogo vacío.');
}
$seen = [];
foreach ($snapshot['products'] as $item) {
  if (isset($seen[$item['sku']]) || !preg_match('/^ACULI-\d+$/', $item['sku']) || $item['currency'] !== 'PEN' || !preg_match('/^\d+\.\d{2}$/', $item['price']) || (float) $item['price'] <= 0) {
    throw new RuntimeException('Identificador, moneda o precio inválido.');
  }
  if ($foods_only && (!in_array($item['category'], ['Alimentos', 'Golosinas'], TRUE) || empty($item['brand']))) {
    throw new RuntimeException('La selección de alimentos requiere marca y categoría válidas.');
  }
  if (parse_url($item['source_url'], PHP_URL_HOST) !== 'aculi.pe' || (!preg_match('/^aculi-\d+\.(png|jpe?g|webp)$/', $item['image_file']) && $item['image_file'] !== 'product-placeholder.svg')) {
    throw new RuntimeException('Fuente o nombre de imagen inválido.');
  }
  $image = DRUPAL_ROOT . '/themes/custom/patitas/assets/products/' . $item['image_file'];
  if (!is_file($image) || hash_file('sha256', $image) !== $item['image_sha256']) {
    throw new RuntimeException('No se ha verificado la imagen de ' . $item['name']);
  }
  $seen[$item['sku']] = TRUE;
}
$stores = \Drupal::entityTypeManager()->getStorage('commerce_store')->loadByProperties(['name' => \Drupal::config('system.site')->get('name')]);
$store = reset($stores);
if (!$store) {
  throw new RuntimeException('Primero debes configurar la tienda Patitas.');
}

$transaction = NULL;
try {
  foreach (['field_source_url' => 'Ficha de referencia (Acu Li)', 'field_source_checked' => 'Fecha de consulta del precio', 'field_brand' => 'Marca', 'field_food_type' => 'Tipo de alimento'] as $name => $label) {
    if (!FieldStorageConfig::loadByName('commerce_product', $name)) {
      FieldStorageConfig::create(['field_name' => $name, 'entity_type' => 'commerce_product', 'type' => 'string', 'cardinality' => 1, 'settings' => ['max_length' => $name === 'field_source_url' ? 2048 : 100]])->save();
    }
    if (!FieldConfig::loadByName('commerce_product', 'default', $name)) {
      FieldConfig::create(['field_name' => $name, 'entity_type' => 'commerce_product', 'bundle' => 'default', 'label' => $label])->save();
    }
    $display = EntityFormDisplay::load('commerce_product.default.default');
    $display->setComponent($name, ['type' => 'string_textfield'])->save();
  }
  $transaction = \Drupal::database()->startTransaction();
  $variation_storage = \Drupal::entityTypeManager()->getStorage('commerce_product_variation');
  $count = 0;
  foreach ($snapshot['products'] as $item) {
    $existing = $variation_storage->loadByProperties(['sku' => $item['sku']]);
    $variation = $existing ? reset($existing) : ProductVariation::create(['type' => 'default', 'sku' => $item['sku']]);
    $variation->setPrice(new Price($item['price'], 'PEN'))->setPublished();
    $variation->save();
    $product = $variation->getProduct() ?: Product::create(['type' => 'default', 'stores' => [$store], 'variations' => [$variation]]);
    $pet = ['perros' => 'perros', 'gatos' => 'gatos', 'ambos' => 'perros y gatos'][$item['pet']];
    $description = match ($item['category']) {
      'Alimentos' => 'Alimento ' . (isset($item['food_type']) && $item['food_type'] !== 'Alimento' ? mb_strtolower($item['food_type']) . ' ' : '') . 'para ' . $pet . '.',
      'Golosinas' => 'Golosina o premio para ' . $pet . '.',
      'Juguetes' => 'Juguete para ' . $pet . '.',
      'Higiene' => 'Producto de higiene y cuidado para ' . $pet . '.',
      default => 'Accesorio para ' . $pet . '.',
    };
    if ($item['presentation'] !== 'Presentación de la ficha original') {
      $description .= ' Presentación: ' . $item['presentation'] . '.';
    }
    $description .= ' Consulta la ficha de referencia para conocer los detalles y las indicaciones del fabricante.';
    $color = ['Alimentos' => 'sand', 'Juguetes' => 'sage', 'Higiene' => 'blue', 'Accesorios' => 'peach'][$item['category']] ?? 'sand';
    $product->setTitle($item['name'])->setPublished();
    foreach ([
      'field_pet' => $item['pet'], 'field_category' => $item['category'], 'field_description' => $description,
      'field_art' => $item['image_file'], 'field_color' => $color, 'field_label' => '', 'field_weight' => $item['presentation'] === 'Presentación de la ficha original' ? '' : $item['presentation'],
      'field_source_url' => $item['source_url'], 'field_source_checked' => $snapshot['checked_at'],
      'field_brand' => $item['brand'] ?? '', 'field_food_type' => $item['food_type'] ?? '',
    ] as $field => $value) {
      $product->set($field, $value);
    }
    $product->save();
    $count++;
  }
  // Keep previous examples and replaced products for old orders and admin review.
  $managed = $variation_storage->getQuery()->accessCheck(FALSE);
  $managed->condition($managed->orConditionGroup()->condition('sku', 'PAT-', 'STARTS_WITH')->condition('sku', 'ACULI-', 'STARTS_WITH'));
  foreach ($variation_storage->loadMultiple($managed->execute()) as $variation) {
    if (isset($seen[$variation->getSku()])) {
      continue;
    }
    $product = $variation->getProduct();
    if ($product && $product->isPublished()) {
      $product->setUnpublished()->save();
    }
  }
  \Drupal::configFactory()->getEditable('patitas_shop.catalog')->set('source_name', 'Acu Li')->set('source_url', $snapshot['source_url'])->set('checked_at', $snapshot['checked_at'])->set('product_count', $count)->set('brand_count', count($snapshot['brands'] ?? []))->set('scope', $snapshot['scope'] ?? 'general')->save();
  unset($transaction);
  echo "Importación terminada: $count productos de Acu Li con precios PEN y fotos verificadas. Los ejemplos anteriores quedaron sin publicar.\n";
}
catch (\Throwable $e) {
  if ($transaction) {
    $transaction->rollBack();
  }
  throw $e;
}
