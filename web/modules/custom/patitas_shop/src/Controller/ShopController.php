<?php

namespace Drupal\patitas_shop\Controller;

use Drupal\commerce_product\Entity\ProductInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\patitas_shop\Form\AddToCartForm;
use Symfony\Component\HttpFoundation\Request;

final class ShopController extends ControllerBase {

  public static function card(ProductInterface $product): array {
    $variation = $product->getDefaultVariation();
    $price = $variation?->getPrice();
    $field = static fn(string $name, string $fallback = '') => $product->hasField($name) ? ($product->get($name)->value ?? $fallback) : $fallback;
    return [
      'id' => $product->id(),
      'title' => $product->getTitle(),
      'price' => $price ? 'S/ ' . number_format((float) $price->getNumber(), 2) : '',
      'url' => \Drupal\Core\Url::fromRoute('patitas_shop.product', ['commerce_product' => $product->id()])->toString(),
      'pet' => $field('field_pet', 'ambos'),
      'category' => $field('field_category', 'Accesorios'),
      'description' => $field('field_description'),
      'label' => $field('field_label'),
      'art' => $field('field_art', 'bowl.svg'),
      'color' => $field('field_color', 'sage'),
      'weight' => $field('field_weight'),
      'brand' => $field('field_brand'),
      'food_type' => $field('field_food_type'),
      'source_url' => $field('field_source_url'),
      'source_checked' => $field('field_source_checked'),
      'source_date' => $field('field_source_checked') ? (new \DateTimeImmutable($field('field_source_checked')))->format('d/m/Y') : '',
    ];
  }

  private function productQuery(array $filters = []) {
    $storage = $this->entityTypeManager()->getStorage('commerce_product');
    $query = $storage->getQuery()->accessCheck(TRUE)->condition('status', 1)->condition('field_category', ['Alimentos', 'Golosinas'], 'IN')->sort('product_id');
    if (!empty($filters['mascota']) && in_array($filters['mascota'], ['perros', 'gatos'], TRUE)) {
      $query->condition($query->orConditionGroup()->condition('field_pet', $filters['mascota'])->condition('field_pet', 'ambos'));
    }
    if (!empty($filters['categoria'])) {
      $query->condition('field_category', $filters['categoria']);
    }
    if (!empty($filters['marca'])) {
      $query->condition('field_brand', $filters['marca']);
    }
    if (!empty($filters['q'])) {
      $query->condition('title', $filters['q'], 'CONTAINS');
    }
    return $query;
  }

  private function products(array $filters = [], ?int $limit = NULL): array {
    $storage = $this->entityTypeManager()->getStorage('commerce_product');
    $query = $this->productQuery($filters);
    if ($limit) {
      $query->range(0, $limit);
    }
    return array_map([self::class, 'card'], array_values($storage->loadMultiple($query->execute())));
  }

  public function home(): array {
    return ['#theme' => 'patitas_home', '#products' => $this->products([], 4), '#cache' => ['tags' => ['commerce_product_list']]];
  }

  public function homeTitle(): string {
    return $this->config('system.site')->get('name') . ' · Su felicidad empieza aquí';
  }

  public function catalog(Request $request): array {
    $filters = [];
    foreach (['mascota', 'categoria', 'marca', 'q'] as $key) {
      $filters[$key] = mb_substr(trim((string) $request->query->get($key, '')), 0, 100);
    }
    $query = $this->productQuery($filters);
    $count_query = clone $query;
    $count = (int) $count_query->count()->execute();
    $pager = \Drupal::service('pager.manager')->createPager($count, 24);
    $storage = $this->entityTypeManager()->getStorage('commerce_product');
    $ids = $query->range($pager->getCurrentPage() * 24, 24)->execute();
    $products = array_map([self::class, 'card'], array_values($storage->loadMultiple($ids)));
    $all_products = $this->products();
    $categories = array_values(array_unique(array_column($all_products, 'category')));
    sort($categories);
    $brands = array_values(array_unique(array_filter(array_column($all_products, 'brand'))));
    natcasesort($brands);
    $source = $this->config('patitas_shop.catalog')->getRawData();
    if (!empty($source['checked_at'])) {
      $source['date'] = (new \DateTimeImmutable($source['checked_at']))->format('d/m/Y');
    }
    return ['#theme' => 'patitas_catalog', '#products' => $products, '#filters' => $filters, '#count' => $count, '#categories' => $categories, '#brands' => $brands, '#pager' => ['#type' => 'pager'], '#source' => $source, '#cache' => ['contexts' => ['url.query_args'], 'tags' => ['commerce_product_list', 'config:patitas_shop.catalog']]];
  }

  public function product(ProductInterface $commerce_product): array {
    $related = array_values(array_filter($this->products(['mascota' => $commerce_product->get('field_pet')->value], 5), static fn($p) => $p['id'] !== $commerce_product->id()));
    return ['#theme' => 'patitas_product', '#product' => self::card($commerce_product), '#cart_form' => $this->formBuilder()->getForm(AddToCartForm::class, $commerce_product->getDefaultVariation()), '#related' => array_slice($related, 0, 4), '#cache' => ['max-age' => 0]];
  }

  public function about(): array {
    return ['#theme' => 'patitas_about'];
  }

}
