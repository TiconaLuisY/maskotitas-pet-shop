<?php

namespace Drupal\patitas_shop\Controller;

use Drupal\Core\Controller\ControllerBase;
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
    $webhook = trim(getenv('PATITAS_CHAT_WEBHOOK') ?: '');
    if ($webhook !== '') {
      $local = getenv('PATITAS_CHAT_INTERNAL') === '1' ? $this->localReply($message) : NULL;
      if ($local !== NULL && empty($local['links'])) {
        return new JsonResponse($local);
      }
      try {
        $session = $request->getSession();
        $session->start();
        $payload = ['action' => 'sendMessage', 'chatInput' => $message, 'sessionId' => hash_hmac('sha256', $session->getId(), \Drupal\Core\Site\Settings::getHashSalt())];
        if ($local !== NULL) {
          $payload['catalog'] = array_column($local['links'], 'label');
        }
        $response = \Drupal::httpClient()->post($webhook, [
          'timeout' => 25,
          'connect_timeout' => 5,
          'allow_redirects' => FALSE,
          'json' => $payload,
        ]);
        $answer = json_decode((string) $response->getBody(), TRUE, 8, JSON_THROW_ON_ERROR);
        $text = $answer['output'] ?? $answer['text'] ?? NULL;
        if (!is_string($text) || trim($text) === '') {
          throw new \UnexpectedValueException('n8n returned no text response.');
        }
        return new JsonResponse(['reply' => mb_substr($text, 0, 4000), 'mode' => 'n8n'] + ($local === NULL ? [] : ['links' => $local['links']]));
      }
      catch (\Throwable $e) {
        \Drupal::logger('patitas_shop')->warning('El servicio de chat no respondió. Tipo de error: @type.', ['@type' => get_class($e)]);
        if ($local !== NULL) {
          return new JsonResponse($local);
        }
        return new JsonResponse(['error' => 'El chat no está disponible en este momento. Puedes explorar el catálogo o intentarlo de nuevo.'], 503);
      }
    }
    return new JsonResponse($this->localReply($message));
  }

  private function localReply(string $message): array {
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
    $query = $storage->getQuery()->accessCheck(TRUE)->condition('status', 1)->condition('field_category', ['Alimentos', 'Golosinas'], 'IN')->sort('product_id')->range(0, 4);
    $pet = preg_match('/(gato|gatit|felin)/u', $text) ? 'gatos' : (preg_match('/(perro|perrit|canin|cachorro)/u', $text) ? 'perros' : NULL);
    if ($pet) {
      $query->condition($query->orConditionGroup()->condition('field_pet', $pet)->condition('field_pet', 'ambos'));
    }
    foreach (['Golosinas' => '/(golosina|snack|premio|churu|cremi)/u', 'Alimentos' => '/(alimento|comida|croqueta)/u'] as $category => $pattern) {
      if (preg_match($pattern, $text)) {
        $query->condition('field_category', $category);
        break;
      }
    }
    $all = $storage->loadMultiple($storage->getQuery()->accessCheck(TRUE)->condition('status', 1)->condition('field_category', ['Alimentos', 'Golosinas'], 'IN')->execute());
    $brands = array_values(array_unique(array_filter(array_map(static fn($p) => $p->hasField('field_brand') ? $p->get('field_brand')->value : '', $all))));
    usort($brands, static fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
    $normalize = static fn($value) => trim(preg_replace('/[^\pL\pN]+/u', ' ', str_replace(["'", '’'], '', mb_strtolower($value))));
    foreach ($brands as $brand) {
      if (str_contains(' ' . $normalize($message) . ' ', ' ' . $normalize($brand) . ' ')) {
        $query->condition('field_brand', $brand);
        break;
      }
    }
    if (preg_match('/\bseco|croqueta/u', $text)) {
      $query->condition('field_food_type', 'Seco');
    }
    elseif (preg_match('/h[uú]med|pat[eé]|lata|sachet/u', $text)) {
      $query->condition('field_food_type', 'Húmedo');
    }
    $products = array_map([ShopController::class, 'card'], array_values($storage->loadMultiple($query->execute())));
    $links = array_map(static fn($p) => ['label' => $p['title'] . ' · ' . $p['price'], 'url' => $p['url']], $products);
    return ['reply' => $links ? 'Estas son opciones del catálogo de muestra. Los precios son referenciales de otras tiendas, sin ser una cotización oficial de Maskotitas. Abre un producto para ver su fuente y los detalles.' : 'No encontré productos con esas características. Puedes consultar todo el catálogo o preguntarme por otra categoría.', 'links' => $links, 'mode' => 'local'];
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
