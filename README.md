# Maskotitas

Tienda de mascotas en **Drupal 11 + Drupal Commerce 3**, adaptada al nombre Maskotitas y al perfil proporcionado: https://www.tiktok.com/@maskotitas.pe. La tienda y su asistente se pueden desplegar juntos en una instancia EC2. La carpeta y los nombres internos de Docker/Drupal mantienen `patitas` para conservar la instalación y los datos.

La identidad visual utiliza el logotipo original proporcionado por el usuario en `web/themes/custom/patitas/assets/maskotitas-logo.png`, conservado sin alterar. La paleta de negro, blanco y verde lima (`#D5FF00`, con verde secundario `#9DE00B`) se tomó de ese logotipo y de la fotografía del letrero del local. Se aplica en `css/branding.css`, incluyendo cabecera, portada, botones, pie, chat y favicon. Los productos concretos de Maskotitas todavía no se han podido verificar desde TikTok. El usuario autorizó usar precios aproximados de otras tiendas; el catálogo contiene una selección de alimentos y golosinas de Acu Li, con fuente y fecha visibles, sin presentarse como precios oficiales de Maskotitas.

## Abrir y administrar

- Tienda: http://localhost:8088
- Catálogo: http://localhost:8088/catalogo
- Carrito: http://localhost:8088/carrito
- Administración de productos: http://localhost:8088/admin/commerce/products
- Pedidos: http://localhost:8088/admin/commerce/orders

La base de datos se conserva en el volumen Docker `patitas_database`. El catálogo actual contiene **143 productos de 57 marcas: 113 alimentos y 30 golosinas**, con nombres, fotos y precios consultados en Acu Li. La fecha exacta, marca, presentación y fichas originales se conservan en `data/aculi-foods.json`. Es una copia puntual, sin sincronización automática. Los ejemplos y productos anteriores que no forman parte de esta selección permanecen sin publicar para conservar los pedidos de prueba. El correo saliente se captura en Drupal y el único método de pago es manual, de demostración. No se producen cobros reales.

Para volver a iniciar la tienda:

```bash
docker compose up -d
```

Para entrar como administrador sin recordar la contraseña, genera un enlace temporal y ábrelo en tu navegador:

```bash
docker compose exec -T web vendor/bin/drush uli --uri=http://localhost:8088
```

Puedes establecer tu propia contraseña desde la página de tu cuenta. Para detener los contenedores conservando los datos: `docker compose stop`.

## Primera instalación en otro equipo

Requisitos del servidor: Git, Docker Engine iniciado y el complemento Docker Compose v2. PHP, Composer y MariaDB se ejecutan en contenedores. n8n y Ollama están disponibles como servicios opcionales.

```bash
git clone https://github.com/TiconaLuisY/maskotitas-pet-shop.git
cd maskotitas-pet-shop
bash scripts/setup.sh
```

El script genera `.env`, construye la imagen de Drupal con las versiones de `composer.lock`, espera a MariaDB, instala Drupal en español e importa el catálogo incluido. Muestra un enlace temporal de administración. El chat arranca con la búsqueda por reglas de Drupal. La primera ejecución necesita acceso saliente para descargar dependencias e imágenes.

### Publicar en AWS con HTTPS

Apunta un nombre DNS a la instancia EC2 y permite entrada TCP 80 y 443 en su grupo de seguridad. Si usas SSH, limita TCP 22 a las IP administrativas. Desde la misma carpeta ejecuta:

```bash
bash scripts/setup.sh --domain tienda.ejemplo.com
```

Caddy se activa con el perfil `aws`, obtiene el certificado y publica únicamente la tienda. MariaDB y Ollama quedan en la red de Compose. Para abrir el editor de n8n de manera puntual, reenvía su puerto de loopback desde tu equipo con `ssh -L 5678:127.0.0.1:5678 ubuntu@IP_DE_EC2` y abre `http://localhost:5678`. Crea la cuenta propietaria al abrir el editor por primera vez. La tienda y el chat funcionan con el editor cerrado.

Para repetir el arranque con el dominio ya guardado, ejecuta `bash scripts/setup.sh`. Para habilitar una GPU NVIDIA, instala el driver y NVIDIA Container Toolkit en EC2, detén la variante de Ollama sin GPU con `docker compose stop ollama` y ejecuta `docker compose -f compose.yaml -f docker/compose.gpu.yaml up -d ollama`.

Conserva `.env` y los volúmenes de MariaDB, archivos de Drupal, n8n y Caddy al actualizar. El modelo queda en su propio volumen y se puede volver a descargar. No uses `docker compose down -v` si deseas preservar los datos. El arranque de un clon crea la tienda de demostración con el catálogo incluido, y una instalación anterior con pedidos requiere restaurar sus volúmenes o una copia de la base y los archivos.

## Qué incluye

- Tema propio responsive, con portada, categorías y página de presentación.
- Catálogo de alimentos y golosinas con filtros por mascota, categoría, marca y nombre, y 24 productos por página.
- Fichas de producto, cantidades y carrito gestionado por Commerce.
- Checkout de invitado y pago manual de demostración.
- Panel de Drupal para editar los productos y consultar pedidos.
- Asistente de Maskotitas con consultas básicas a los productos publicados y preguntas frecuentes.
- Asistente de búsqueda por reglas en Drupal y flujo opcional de n8n con Ollama.

## Catálogo de Acu Li

Se identificaron las ramas de alimentos, snacks y sazonadores para perros y gatos mediante las categorías y su jerarquía. Se eligieron alimentos secos, húmedos, BARF y golosinas de cada marca que tenía productos disponibles con precio verificable. Los productos veterinarios, suplementos, juguetes, accesorios e higiene de otras ramas no forman parte de la selección.

Cuando un producto tenía varios tamaños, se consultó el precio individual de una presentación disponible y se añadió el tamaño a su nombre. No se utiliza un rango de precios como si todas las bolsas costaran lo mismo. Los importes se convirtieron usando `currency_minor_unit`. Cada ficha enlaza a su fuente y fecha de consulta. La selección no pretende reproducir todos los productos de la fuente.

- `data/aculi-foods.json`: nombres, importes PEN, marcas, presentaciones, categorías, fuentes y comprobación de las imágenes.
- `scripts/fetch-foods.py`: consulta pública de productos, categorías y precios de variantes; selección de todas las marcas disponibles y descarga de imágenes. No importa HTML ni descripciones comerciales.
- `scripts/import-aculi.php`: importación reproducible por SKU; prioriza `aculi-foods.json` y conserva sin publicar los productos administrados que se retiran del catálogo.
- `data/source-cache/`: respuestas originales para revisar la procedencia; es una carpeta de trabajo excluida de Git.

Para reimportar la copia guardada: `docker compose exec -T web vendor/bin/drush php:script scripts/import-aculi.php`.

Para renovar la selección: `python3 scripts/fetch-foods.py --discover --variations --select --download`. Después ejecuta la importación y `docker compose exec -T web vendor/bin/drush cr`. Se conserva un resumen de marcas y exclusiones en la copia de datos. Las imágenes no disponibles usan un marcador explícito; la selección actual tiene fotos para todos los productos.

## Chat con n8n

El navegador llama a Drupal. Por defecto, Drupal responde con preguntas frecuentes y filtra los productos publicados por mascota, categoría, marca o tipo de alimento.

Para activar la IA incluida, configura `PATITAS_CHAT_WEBHOOK=http://n8n:5678/webhook/maskotitas-chat` en `.env` y ejecuta:

```bash
docker compose --profile ai up -d n8n
docker compose up -d web
```

Se descarga el modelo definido en Compose y se importa el flujo durante el primer arranque. Con n8n habilitado, Drupal le envía el mensaje y hasta cuatro coincidencias del catálogo. El flujo incluido llama a Ollama en `http://ollama:11434` y devuelve un objeto JSON con `output`. Drupal añade los enlaces a las fichas. Las respuestas predefinidas, las consultas sin coincidencias y los errores del modelo se atienden con el buscador local.

El flujo incluido se importa automáticamente en una instancia nueva de n8n. Puedes abrirlo en el editor con el nombre **Maskotitas · Asistente Ollama**. Para usar un flujo externo que solo espera el contrato original de Chat Trigger, define `PATITAS_CHAT_INTERNAL=0` y `PATITAS_CHAT_WEBHOOK=https://...` en `.env`. Para volver a la búsqueda por reglas, deja `PATITAS_CHAT_WEBHOOK=` y ejecuta `docker compose up -d web`. Puedes detener los servicios de IA con `docker compose --profile ai stop n8n ollama ollama-model`.

La API `/patitas/catalogo.json` devuelve los productos publicados. Admite `marca`, `categoria` y `mascota`, con un máximo de 100 productos por página. Usa `next` para recorrer más resultados. El chat del navegador requiere un token CSRF y limita los mensajes por IP.

El repositorio incluye el [flujo importable](n8n/maskotitas-chat.json) y el [guion anterior del asistente](n8n/asistente.md).

## Estructura

- `web/themes/custom/patitas`: diseño, plantillas, estilos, chat y recursos visuales.
- `web/modules/custom/patitas_shop`: catálogo, carrito y controlador del chat.
- `scripts/seed.php`: contenido inicial; no reemplaza productos existentes con el mismo SKU.
- `docker/settings.php`: configuración basada en variables de entorno.
- `compose.yaml`: Drupal, MariaDB, n8n, Ollama y el proxy HTTPS opcional para AWS.

Las fotos de perro y gato se descargaron de Unsplash: [perro](https://images.unsplash.com/photo-1552053831-71594a27632d) y [gato](https://images.unsplash.com/photo-1573865526739-10659fec78a5). Las ilustraciones SVG de productos se crearon para este proyecto y pueden regenerarse con `node scripts/generate-assets.mjs`.
