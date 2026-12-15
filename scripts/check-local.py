"""Exercise the real anonymous storefront against an already installed local site."""
import http.cookiejar
import json
import re
import urllib.error
import urllib.parse
import urllib.request
from html.parser import HTMLParser
from html import unescape
from decimal import Decimal
from pathlib import Path

BASE = 'http://127.0.0.1:8088'


class FormParser(HTMLParser):
    def __init__(self, form_id):
        super().__init__()
        self.form_id, self.active, self.fields, self.action = form_id, False, {}, ''
        self.buttons = []

    def handle_starttag(self, tag, attrs):
        a = dict(attrs)
        if tag == 'form':
            self.active = a.get('id') == self.form_id
            if self.active:
                self.action = a.get('action', '')
        if self.active and tag == 'input' and a.get('name'):
            if a.get('type') in ('submit', 'button'):
                self.buttons.append(a)
            elif a.get('type') not in ('checkbox', 'radio') or 'checked' in a:
                self.fields[a['name']] = a.get('value', '')

    def handle_endtag(self, tag):
        if tag == 'form':
            self.active = False


def client():
    return urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))


def get(c, path):
    with c.open(BASE + path) as response:
        assert response.status == 200, (path, response.status)
        return response.read().decode()


def post_form(c, parser, extras=None):
    data = parser.fields | (extras or {})
    with c.open(BASE + parser.action, urllib.parse.urlencode(data).encode()) as response:
        return response.read().decode(), response.url


def parse(text, form_id):
    p = FormParser(form_id)
    p.feed(text)
    assert p.fields, f'Form missing: {form_id}'
    return p


c = client()
public = json.loads(get(c, '/patitas/catalogo.json'))
active_products = public['products']
next_page = public.get('next')
seen_pages = set()
while next_page:
    assert next_page not in seen_pages, 'Repeated API page'
    seen_pages.add(next_page)
    following = json.loads(get(c, next_page))
    active_products.extend(following['products'])
    next_page = following.get('next')
assert len(active_products) == public.get('total', len(active_products))
first = active_products[0]
PRODUCT_URL = first['url']
TITLE = first['title']
PRICE = Decimal(first['price'].removeprefix('S/ ').replace(',', ''))
data_dir = Path(__file__).resolve().parents[1] / 'data'
snapshot_path = data_dir / ('aculi-foods.json' if (data_dir / 'aculi-foods.json').exists() else 'aculi-products.json')
if snapshot_path.exists():
    snapshot = json.loads(snapshot_path.read_text())
    expected = {p['source_url']: p for p in snapshot['products']}
    assert len(active_products) == len(expected)
    for actual in active_products:
        item = expected[actual['source_url']]
        price = Decimal(item['source_price_raw']) / Decimal(10) ** item['source_price_minor_unit']
        assert actual['title'] == item['name']
        assert actual['price'] == f'S/ {price:,.2f}', (actual['title'], actual['price'], price)
        assert actual['art'] == item['image_file']
        assert actual['source_checked'] == snapshot['checked_at']
        if snapshot.get('scope') == 'foods':
            assert actual['brand'] == item['brand']
            assert actual['category'] in ('Alimentos', 'Golosinas')
            assert actual['food_type'] == item['food_type']
    if snapshot.get('scope') == 'foods':
        assert set(snapshot['brands']) == {p['brand'] for p in active_products}
    print(f"OK: {len(active_products)} nombres, precios, presentaciones, fotos y fuentes coinciden con Acu Li")
home = get(c, '/')
assert 'hero-copy' in home and home.count('class="product-card"') == 4
assert f'src="/themes/custom/patitas/assets/products/{first["art"]}"' in home
assert len(re.findall(r'<h1[ >]', home)) == 1, 'Duplicated page heading'
catalog = get(c, '/catalogo')
assert catalog.count('class="product-card"') == min(24, len(active_products))
if len(active_products) > 24:
    second = get(c, '/catalogo?page=1')
    ids1 = set(re.findall(r'href="(/tienda/producto/\d+)"', catalog))
    ids2 = set(re.findall(r'href="(/tienda/producto/\d+)"', second))
    assert len(ids1) == len(ids2) == 24 and ids1.isdisjoint(ids2)
cats = get(c, '/catalogo?mascota=gatos')
cat_products = [p for p in active_products if p['pet'] in ('gatos', 'ambos')]
assert cats.count('class="product-card"') == min(24, len(cat_products))
if snapshot_path.exists():
    assert 'Precios de referencia consultados' in catalog
    if snapshot.get('scope') == 'foods':
        for brand in snapshot['brands']:
            assert f'value="{brand}"' in unescape(catalog)
        brand_name = 'Royal Canin'
        brand_page = get(c, '/catalogo?' + urllib.parse.urlencode({'marca': brand_name}))
        brand_products = [p for p in active_products if p['brand'] == brand_name]
        assert brand_page.count('class="product-card"') == min(24, len(brand_products))
        shown = set(re.findall(r'href="(/tienda/producto/\d+)"', brand_page))
        assert shown <= {p['url'] for p in brand_products}
        treats = get(c, '/catalogo?categoria=Golosinas')
        treat_products = [p for p in active_products if p['category'] == 'Golosinas']
        assert treats.count('class="product-card"') == min(24, len(treat_products))
        assert get(c, '/catalogo?categoria=Higiene').count('class="product-card"') == 0
        print(f"OK: {len(snapshot['brands'])} marcas, filtros de marca y golosinas, paginación sin duplicados")
none = get(c, '/catalogo?q=no-existe-este-producto')
assert 'Aún no encontramos ese favorito' in none
print('OK: portada, recursos y filtros del catálogo')

product = get(c, PRODUCT_URL)
if first.get('source_url'):
    assert first['source_url'] in product and first['source_date'] in product
p = parse(product, 'patitas-add-to-cart')
cart, url = post_form(c, p, {'quantity': '2', 'op': 'Añadir al carrito'})
assert url.endswith('/carrito'), url
assert f'S/ {PRICE * 2:,.2f}' in cart and TITLE in cart
assert '2 productos' in cart
other = get(client(), '/carrito')
assert 'Tu carrito está vacío' in other
print('OK: añadir al carrito, precio del servidor y separación entre visitantes')

p = parse(cart, 'patitas-cart')
quantity = next(k for k in p.fields if k.endswith('[quantity]'))
cart, _ = post_form(c, p, {quantity: '3', 'op': 'Actualizar cantidades'})
assert f'S/ {PRICE * 3:,.2f}' in cart, 'Quantity did not update'
assert '3 productos' in cart
checkout = re.search(r'href="(/checkout/[^\"]+)"', cart).group(1)
checkout_page = get(c, checkout)
assert 'commerce-checkout-flow' in checkout_page
assert 'contact_information' in checkout_page
print('OK: actualizar cantidad y acceder al checkout de invitado')

token = get(c, '/session/token')
request = urllib.request.Request(BASE + '/patitas/chat', json.dumps({'message': 'Alimento para gatos'}).encode(), {'Content-Type': 'application/json', 'X-CSRF-Token': token})
with c.open(request) as response:
    answer = json.load(response)
assert answer['mode'] == 'local' and answer['links']
allowed_labels = {p['title'] + ' · ' + p['price'] for p in cat_products if p['category'] == 'Alimentos'}
assert all(x['label'] in allowed_labels for x in answer['links'])
if snapshot.get('scope') == 'foods':
    request = urllib.request.Request(BASE + '/patitas/chat', json.dumps({'message': '¿Tienes golosinas Churu para gatos?'}).encode(), {'Content-Type': 'application/json', 'X-CSRF-Token': token})
    with c.open(request) as response:
        answer = json.load(response)
    labels = {p['title'] + ' · ' + p['price'] for p in cat_products if p['brand'] == 'Churu' and p['category'] == 'Golosinas'}
    assert answer['links'] and all(link['label'] in labels for link in answer['links'])
    print('OK: el chat encuentra golosinas de una marca concreta')
try:
    c.open(urllib.request.Request(BASE + '/patitas/chat', b'{"message":"hola"}', {'Content-Type': 'application/json'}))
    raise AssertionError('CSRF token was not enforced')
except urllib.error.HTTPError as error:
    assert error.code == 403
assert public['currency'] == 'PEN'
print('OK: chat consulta datos reales, token CSRF y API pública del catálogo')

p = parse(cart, 'patitas-cart')
remove = next(b for b in p.buttons if b.get('name', '').startswith('remove_'))
cart, _ = post_form(c, p, {remove['name']: remove['value']})
assert 'Tu carrito está vacío' in cart
print('OK: retirar producto del carrito')
print('Todas las comprobaciones pasaron. El carrito de prueba quedó vacío.')
