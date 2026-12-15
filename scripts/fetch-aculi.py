"""Read public Acu Li product data. Never imports HTML or executable source code."""
import argparse
from concurrent.futures import ThreadPoolExecutor
from datetime import datetime
from decimal import Decimal
import hashlib
import html
import json
from pathlib import Path
import re
import urllib.parse
import urllib.request
from zoneinfo import ZoneInfo

ROOT = Path(__file__).resolve().parents[1]
API = 'https://aculi.pe/wp-json/wc/store/v1/products'
HEADERS = {'User-Agent': 'PatitasAcademicCatalog/1.0', 'Accept': 'application/json'}


def request_products(params):
    url = API + '?' + urllib.parse.urlencode(params)
    with urllib.request.urlopen(urllib.request.Request(url, headers=HEADERS), timeout=45) as response:
        data = json.load(response)
    if not isinstance(data, list):
        raise ValueError('El catálogo no devolvió una lista de productos.')
    return data


def text(value):
    return html.unescape(re.sub(r'<[^>]+>', '', value or '')).strip()


def pets(product):
    paths = ' '.join(c['link'] for c in product.get('categories', []))
    name = text(product['name']).lower()
    dog = '/perros/' in paths or bool(re.search(r'perr[oa]|canin', name))
    cat = '/gatos/' in paths or bool(re.search(r'gat[oa]|felin', name))
    return 'ambos' if dog and cat else ('perros' if dog else 'gatos' if cat else 'ambos')


def category(product):
    values = ' '.join(text(c['name']) for c in product['categories']).lower()
    name = text(product['name']).lower()
    if any(w in values + ' ' + name for w in ['juguete', 'pelota', 'torbell', 'ratón', 'raton', 'doguibol', 'lotibol', 'plumin', 'nudito', 'trompo', 'bolita', 'varita']):
        return 'Juguetes'
    if re.search(r'\b(cama|camas|descanso|manta|mantas|colchón)\b', values + ' ' + name):
        return 'Descanso'
    if any(w in values + ' ' + name for w in ['arena ', 'shampoo', 'higiene', 'aseo', 'sabanilla', 'dental', 'cepillo', 'pañito', 'ecopopó']):
        return 'Higiene'
    if any(w in values + ' ' + name for w in ['accesorio', 'collar', 'correa', 'pechera', 'arnés', 'plato', 'bebedero', 'comedero', 'corbata', 'filtro', 'paseo']):
        return 'Accesorios'
    return 'Alimentos'


def image_download(item):
    url = item['image_url']
    if urllib.parse.urlparse(url).hostname not in {'aculi.pe', 'www.aculi.pe'}:
        raise ValueError('La imagen no pertenece a Acu Li.')
    path = urllib.parse.urlparse(url).path
    ext = Path(path).suffix.lower()
    if ext not in {'.png', '.jpg', '.jpeg', '.webp'}:
        raise ValueError('Formato de imagen inesperado: ' + ext)
    filename = f"aculi-{item['source_id']}{ext}"
    target = ROOT / 'web/themes/custom/patitas/assets/products' / filename
    req = urllib.request.Request(url, headers={'User-Agent': HEADERS['User-Agent']})
    with urllib.request.urlopen(req, timeout=45) as response:
        if not response.headers.get('Content-Type', '').startswith('image/'):
            raise ValueError('La respuesta no es una imagen.')
        data = response.read(8 * 1024 * 1024 + 1)
    if len(data) > 8 * 1024 * 1024:
        raise ValueError('La imagen supera el tamaño permitido.')
    target.write_bytes(data)
    item['image_file'] = filename
    item['image_sha256'] = hashlib.sha256(data).hexdigest()
    return item


def normalize(product):
    price = product['prices']
    if product['type'] != 'simple' or price.get('price_range'):
        raise ValueError('Selecciona una presentación con precio único: ' + product['name'])
    if price['currency_code'] != 'PEN' or not product['is_in_stock'] or not product['is_purchasable']:
        raise ValueError('Producto sin precio PEN o no disponible: ' + product['name'])
    amount = Decimal(price['price']).scaleb(-int(price['currency_minor_unit']))
    if amount <= 0:
        raise ValueError('El precio debe ser mayor que cero.')
    images = product.get('images') or []
    if not images:
        raise ValueError('No hay imagen para: ' + product['name'])
    title = text(product['name'])
    measure = re.findall(r'\d+(?:[.,]\d+)?\s*(?:kg|grs?|g|ml|tabs?|und)\b', title, re.IGNORECASE)
    return {
        'source_id': product['id'], 'sku': f"ACULI-{product['id']}",
        'name': title, 'price': str(amount.quantize(Decimal('0.01'))), 'currency': 'PEN',
        'source_url': product['permalink'],
        'image_url': images[0].get('thumbnail') or images[0]['src'],
        'pet': pets(product), 'category': category(product),
        'presentation': ' · '.join(measure) if measure else 'Presentación de la ficha original',
        'source_categories': [text(c['name']) for c in product['categories']],
        'source_price_minor_unit': price['currency_minor_unit'], 'source_price_raw': price['price'],
    }


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--inspect', action='store_true')
    parser.add_argument('--ids', help='Exactly 24 comma-separated simple product IDs')
    args = parser.parse_args()
    if args.inspect:
        queries = [dict(type='simple', per_page=100, orderby='date', stock_status='instock'), dict(type='simple', per_page=100, search='juguete', stock_status='instock'), dict(type='simple', per_page=100, search='cama', stock_status='instock')]
        with ThreadPoolExecutor(max_workers=3) as pool:
            results = list(pool.map(request_products, queries))
        products = {p['id']: p for batch in results for p in batch}
        Path('/tmp/aculi-product-candidates.json').write_text(json.dumps(list(products.values()), ensure_ascii=False))
        for p in products.values():
            print(p['id'], text(p['name']), p['prices']['price'], pets(p), category(p))
        return
    ids = [int(x) for x in (args.ids or '').split(',') if x]
    if len(ids) != 24 or len(set(ids)) != 24:
        parser.error('Se requieren exactamente 24 identificadores distintos.')
    products = request_products({'include': ','.join(map(str, ids)), 'per_page': 100})
    mapping = {p['id']: p for p in products}
    if set(mapping) != set(ids):
        raise ValueError('No se pudieron verificar todos los productos seleccionados.')
    items = [normalize(mapping[i]) for i in ids]
    with ThreadPoolExecutor(max_workers=3) as pool:
        items = list(pool.map(image_download, items))
    snapshot = {'source': 'Acu Li', 'source_url': 'https://aculi.pe/', 'checked_at': datetime.now(ZoneInfo('America/Lima')).isoformat(timespec='seconds'), 'selection': '24 productos de precio único', 'products': items}
    output = ROOT / 'data/aculi-products.json'
    output.parent.mkdir(exist_ok=True)
    output.write_text(json.dumps(snapshot, ensure_ascii=False, indent=2) + '\n')
    print(f"Guardados {len(items)} productos y sus imágenes en {output}")
    for item in items:
        print(item['sku'], item['name'], 'S/', item['price'])


if __name__ == '__main__':
    main()
