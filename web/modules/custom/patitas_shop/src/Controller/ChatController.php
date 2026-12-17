<?php

namespace Drupal\patitas_shop\Controller;

use Drupal\commerce_price\Price;
use Drupal\Core\Controller\ControllerBase;
use GuzzleHttp\Exception\GuzzleException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class ChatController extends ControllerBase {

  public function token(Request $request): Response {
    $request->getSession()->set('patitas_chat_started', TRUE);
    $token = \Drupal::csrfToken()->get(\Drupal\Core\Access\CsrfRequestHeaderAccessCheck::TOKEN_KEY);
    return new Response($token, 200, [
      'Content-Type' => 'text/plain',
      'Cache-Control' => 'private, no-store',
    ]);
  }

  public function reply(Request $request): JsonResponse {
    $token = $request->headers->get('X-CSRF-Token', '');
    if (!\Drupal::csrfToken()->validate($token, \Drupal\Core\Access\CsrfRequestHeaderAccessCheck::TOKEN_KEY)) {
      return new JsonResponse(['error' => 'Vuelve a abrir el chat para iniciar una sesión válida.'], 403);
    }
    try {
      $data = json_decode($request->getContent(), TRUE, 8, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException $e) {
      return new JsonResponse(['error' => 'El mensaje no tiene un formato válido.'], 400);
    }
    $message = is_array($data) && is_string($data['message'] ?? NULL) ? trim($data['message']) : '';
    if ($message === '' || mb_strlen($message) > 600) {
      return new JsonResponse(['error' => 'Escribe un mensaje de entre 1 y 600 caracteres.'], 400);
    }
    $flood = \Drupal::service('flood');
    $identifier = $request->getClientIp();
    if (!$flood->isAllowed('patitas.chat', 15, 60, $identifier)) {
      return new JsonResponse(['error' => 'Has enviado varios mensajes. Espera un minuto para continuar.'], 429);
    }
    $flood->register('patitas.chat', 60, $identifier);
    try {
      $response = \Drupal::httpClient()->post('http://n8n:5678/webhook/patitas-catalogo-chat', [
        'connect_timeout' => 1,
        'timeout' => 9,
        'allow_redirects' => FALSE,
        'json' => ['message' => $message],
      ]);
      $result = json_decode((string) $response->getBody(), TRUE, 16, JSON_THROW_ON_ERROR);
      if (is_string($result['reply'] ?? NULL)) {
        return new JsonResponse($result);
      }
    }
    catch (GuzzleException | \JsonException) {
      // Keep the shop usable while n8n is unavailable.
    }
    return new JsonResponse($this->replyFromCatalog($message));
  }

  public function workflowReply(Request $request): JsonResponse {
    $secret = getenv('PATITAS_N8N_SECRET');
    if (!$secret || !hash_equals($secret, $request->headers->get('X-Maskotitas-Workflow', ''))) {
      return new JsonResponse(['error' => 'Acceso denegado.'], 403);
    }
    try {
      $data = json_decode($request->getContent(), TRUE, 16, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException) {
      return new JsonResponse(['error' => 'Consulta inválida.'], 400);
    }
    $message = is_string($data['message'] ?? NULL) ? trim($data['message']) : '';
    if ($message === '' || mb_strlen($message) > 600) {
      return new JsonResponse(['error' => 'Consulta inválida.'], 400);
    }
    $filters = is_array($data['filters'] ?? NULL) ? $data['filters'] : [];
    $reply = $this->replyFromCatalog($message, $filters);
    $reply['workflow'] = 'n8n';
    return new JsonResponse($reply);
  }

  private function replyFromCatalog(string $message, array $filters = []): array {
    $text = mb_strtolower($message);
    if (preg_match('/(horario|hora|abren|atienden)/u', $text)) {
      return ['reply' => 'El horario de Maskotitas todavía no está confirmado en esta demostración. Consulta su perfil de TikTok @maskotitas.pe para obtener información del negocio.', 'mode' => 'local'];
    }
    if (preg_match('/(env[ií]o|entrega|delivery|recojo)/u', $text)) {
      return ['reply' => 'En esta demostración puedes completar un pedido de prueba con recojo en tienda. No se realizan entregas ni cobros reales.', 'mode' => 'local'];
    }
    if (preg_match('/(pago|pagar|tarjeta|yape|plin)/u', $text)) {
      return ['reply' => 'Los pedidos son de prueba. Al finalizar puedes seleccionar «Pago al recoger (demostración)»; no se solicita una tarjeta ni se cobra dinero.', 'mode' => 'local'];
    }
    if (preg_match('/(juguete|pelota|cuerda|cama|arena|cepillo|collar|correa|arn[eé]s|comedero|bebedero)/u', $text)) {
      return ['reply' => 'Nuestro catálogo está enfocado en alimentos y golosinas para perros y gatos. Puedes preguntarme por una marca, comida seca o húmeda, o premios para tu mascota.', 'mode' => 'local'];
    }
    $storage = $this->entityTypeManager()->getStorage('commerce_product');
    $query = $storage->getQuery()->accessCheck(TRUE)->condition('status', 1)->condition('field_category', ['Alimentos', 'Golosinas'], 'IN')->sort('product_id');
    $pet = preg_match('/(gato|gatit|felin)/u', $text) ? 'gatos' : (preg_match('/(perro|perrit|canin|cachorro)/u', $text) ? 'perros' : NULL);
    $pet ??= $filters['pet'] ?? NULL;
    if (in_array($pet, ['perros', 'gatos'], TRUE)) {
      $query->condition($query->orConditionGroup()->condition('field_pet', $pet)->condition('field_pet', 'ambos'));
    }
    $categoryFilter = $filters['category'] ?? NULL;
    foreach (['Golosinas' => '/(golosina|snack|premio|churu|cremi)/u', 'Alimentos' => '/(alimento|comida|croqueta)/u'] as $category => $pattern) {
      if (preg_match($pattern, $text)) {
        $categoryFilter = $category;
        break;
      }
    }
    if (in_array($categoryFilter, ['Alimentos', 'Golosinas'], TRUE)) {
      $query->condition('field_category', $categoryFilter);
    }
    $all = $storage->loadMultiple($storage->getQuery()->accessCheck(TRUE)->condition('status', 1)->condition('field_category', ['Alimentos', 'Golosinas'], 'IN')->execute());
    $brands = array_values(array_unique(array_filter(array_map(static fn($p) => $p->hasField('field_brand') ? $p->get('field_brand')->value : '', $all))));
    usort($brands, static fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
    $normalize = static fn($value) => trim(preg_replace('/[^\pL\pN]+/u', ' ', str_replace(["'", '’'], '', mb_strtolower($value))));
    $brandFilter = NULL;
    $normalizedMessage = ' ' . $normalize($message) . ' ';
    foreach ($brands as $brand) {
      if (str_contains($normalizedMessage, ' ' . $normalize($brand) . ' ')) {
        $brandFilter = $brand;
        break;
      }
    }
    $modelBrand = $filters['brand'] ?? '';
    if ($brandFilter === NULL && is_string($modelBrand) && $modelBrand !== '') {
      foreach ($brands as $brand) {
        if ($normalize($brand) === $normalize($modelBrand)) {
          $brandFilter = $brand;
          break;
        }
      }
    }
    if ($brandFilter !== NULL) {
      $query->condition('field_brand', $brandFilter);
    }
    $foodType = $filters['food_type'] ?? NULL;
    if (preg_match('/\bseco|croqueta/u', $text)) {
      $foodType = 'Seco';
    }
    elseif (preg_match('/h[uú]med|pat[eé]|lata|sachet/u', $text)) {
      $foodType = 'Húmedo';
    }
    if (in_array($foodType, ['Seco', 'Húmedo'], TRUE)) {
      $query->condition('field_food_type', $foodType);
    }

    $amount = $filters['price_pen'] ?? NULL;
    $priceMode = $filters['price_mode'] ?? NULL;
    if (preg_match('~(?:\bs\s*/\.?\s*(\d{1,7}(?:[.,]\d{1,2})?)\b|\b(\d{1,7}(?:[.,]\d{1,2})?)\s*(?:sol(?:es)?|PEN)\b)~iu', $text, $match, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL)) {
      $amount = (float) str_replace(',', '.', $match[1][0] ?? $match[2][0]);
      $prefix = substr($text, 0, $match[0][1]);
      $priceMode = preg_match('/(?:hasta|m[aá]ximo(?: de)?|presupuesto(?: de)?|no m[aá]s de)\s*$/u', $prefix) ? 'max' : 'exact';
      if (preg_match('/menos de\s*$/u', $prefix)) {
        $priceMode = 'below';
      }
    }
    $budget = (is_int($amount) || is_float($amount)) && $amount >= 0 && $amount <= 9999999
      && in_array($priceMode, ['max', 'exact', 'below'], TRUE)
      ? new Price(number_format($amount, 2, '.', ''), 'PEN')
      : NULL;
    if ($budget === NULL) {
      $query->range(0, 4);
    }
    $products = [];
    foreach ($storage->loadMultiple($query->execute()) as $product) {
      if ($budget !== NULL) {
        $price = $product->getDefaultVariation()?->getPrice();
        if ($price === NULL || $price->getCurrencyCode() !== 'PEN') {
          continue;
        }
        $comparison = $price->compareTo($budget);
        $matches = match ($priceMode) {
          'exact' => $comparison === 0,
          'below' => $comparison < 0,
          default => $comparison <= 0,
        };
        if (!$matches) {
          continue;
        }
      }
      $products[] = ShopController::card($product);
      if (count($products) === 4) {
        break;
      }
    }
    $links = array_map(static fn($p) => ['label' => $p['title'] . ' · ' . $p['price'], 'url' => $p['url']], $products);
    return ['reply' => $links ? 'Estas son opciones del catálogo de muestra. Los precios son referenciales de otras tiendas, sin ser una cotización oficial de Maskotitas. Abre un producto para ver su fuente y los detalles.' : ($budget !== NULL ? 'No encontré productos que coincidan con ese precio o presupuesto.' : 'No encontré productos con esas características. Puedes consultar todo el catálogo o preguntarme por otra categoría.'), 'links' => $links, 'mode' => $filters === [] ? 'local' : 'gemini'];
  }

  public function catalog(Request $request): JsonResponse {
    $storage = $this->entityTypeManager()->getStorage('commerce_product');
    $limit = min(100, max(1, (int) $request->query->get('limit', 100)));
    $page = max(0, (int) $request->query->get('page', 0));
    $query = $storage->getQuery()->accessCheck(TRUE)->condition('status', 1)->condition('field_category', ['Alimentos', 'Golosinas'], 'IN')->sort('product_id');
    $filters = [];
    foreach (['marca' => 'field_brand', 'categoria' => 'field_category'] as $key => $field) {
      $value = mb_substr(trim((string) $request->query->get($key, '')), 0, 100);
      if ($value !== '') {
        $query->condition($field, $value);
        $filters[$key] = $value;
      }
    }
    $pet = $request->query->get('mascota', '');
    if (in_array($pet, ['perros', 'gatos'], TRUE)) {
      $query->condition($query->orConditionGroup()->condition('field_pet', $pet)->condition('field_pet', 'ambos'));
      $filters['mascota'] = $pet;
    }
    $counter = clone $query;
    $total = (int) $counter->count()->execute();
    $ids = $query->range($page * $limit, $limit)->execute();
    $products = array_map([ShopController::class, 'card'], array_values($storage->loadMultiple($ids)));
    $next = ($page + 1) * $limit < $total ? \Drupal\Core\Url::fromRoute('patitas_shop.catalog_api', [], ['query' => $filters + ['page' => $page + 1, 'limit' => $limit]])->toString() : NULL;
    return new JsonResponse(['store' => $this->config('system.site')->get('name'), 'currency' => 'PEN', 'demo' => TRUE, 'total' => $total, 'page' => $page, 'per_page' => $limit, 'next' => $next, 'products' => $products]);
  }

}
