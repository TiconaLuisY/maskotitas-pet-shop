"""Discover the public Acu Li food catalog and prepare a factual import snapshot."""
import argparse
from collections import Counter
from datetime import datetime
from decimal import Decimal
from concurrent.futures import ThreadPoolExecutor
import hashlib
import html
import json
from pathlib import Path
import time
import re
import urllib.error
import urllib.parse
import urllib.request
from zoneinfo import ZoneInfo

ROOT = Path(__file__).resolve().parents[1]
API = 'https://aculi.pe/wp-json/wc/store/v1/'
CACHE = ROOT / 'data/source-cache'
HEADERS = {'User-Agent': 'MaskotitasAcademicCatalog/1.0', 'Accept': 'application/json'}


def fetch(resource, params=None):
    url = API + resource + ('?' + urllib.parse.urlencode(params) if params else '')
    for attempt in range(3):
        try:
            with urllib.request.urlopen(urllib.request.Request(url, headers=HEADERS), timeout=60) as response:
                return json.load(response), dict(response.headers.items())
        except (urllib.error.URLError, TimeoutError):
            if attempt == 2:
                raise
            time.sleep(attempt + 1)


def pages(resource, params=None):
    params = dict(params or {}, per_page=100)
    first, headers = fetch(resource, params)
    total = int(next((v for k, v in headers.items() if k.lower() == 'x-wp-totalpages'), '1'))
    print(f'{resource}: {total} páginas', flush=True)
    def next_page(page):
        result, _ = fetch(resource, params | {'page': page})
        print(f'{resource}: página {page}/{total}', flush=True)
        return result
    with ThreadPoolExecutor(max_workers=3) as pool:
        rest = list(pool.map(next_page, range(2, total + 1)))
    return first + [item for batch in rest for item in batch]


def discover():
    CACHE.mkdir(parents=True, exist_ok=True)
    products = pages('products', {'orderby': 'id', 'order': 'asc'})
    categories = pages('products/categories', {'hide_empty': 'true'})
    (CACHE / 'products.json').write_text(json.dumps(products, ensure_ascii=False))
    (CACHE / 'categories.json').write_text(json.dumps(categories, ensure_ascii=False))
    print('TYPES', Counter(p['type'] for p in products))
    for c in categories:
        print('CATEGORY', c['id'], c['parent'], c['name'], c['count'], c.get('permalink', ''))
    variable = next(p for p in products if p['type'] == 'variable' and p.get('variations'))
    print('VARIABLE EXAMPLE', json.dumps({k: variable[k] for k in ('id', 'name', 'permalink', 'prices', 'attributes', 'variations', 'categories')}, ensure_ascii=False)[:10000])
    variation_id = variable['variations'][0]['id']
    for resource, params in [('products/' + str(variation_id), None), ('products', {'type': 'variation', 'per_page': 2})]:
        try:
            data, headers = fetch(resource, params)
            (CACHE / ('variation-example.json' if not params else 'variation-list-example.json')).write_text(json.dumps(data, ensure_ascii=False))
            print('VARIATION ENDPOINT', resource, json.dumps(data, ensure_ascii=False)[:6500])
        except Exception as error:
            print('VARIATION ENDPOINT', resource, type(error).__name__, str(error))


def plain(value):
    return html.unescape(re.sub(r'<[^>]+>', '', value or '')).strip()


def classify(product, taxonomy):
    roots = {979: 'gatos', 1877: 'perros'}
    kinds = {980: 'Seco', 985: 'Seco', 982: 'Húmedo', 995: 'Húmedo', 1027: 'BARF', 1228: 'BARF'}
    treats = {1201, 1203, 1544, 1596}
    generic = set(roots) | set(kinds) | treats
    paths = []
    for category in product['categories']:
        branch, seen = [], set()
        node = taxonomy.get(category['id'])
        while node and node['id'] not in seen:
            seen.add(node['id'])
            branch.insert(0, node)
            if node['id'] in roots:
                paths.append(branch)
                break
            node = taxonomy.get(node['parent'])
    if not paths:
        return None
    animals = {roots[branch[0]['id']] for branch in paths}
    brand_nodes = [next((c for c in branch if c['id'] not in generic), None) for branch in paths]
    brands = sorted({plain(c['name']) for c in brand_nodes if c}, key=str.casefold)
    if not brands:
        return None
    brand = brands[0]
    if brand in {'Dr Clauders', 'Dr. Clauder’s', 'Dr. Clauder\'s'}:
        brand = "Dr. Clauder's"
    if brand == 'Trovet Plus':
        brand = 'Trovet'
    ids = {c['id'] for path in paths for c in path}
    snack = bool(ids & treats)
    return {'brand': brand, 'pet': 'ambos' if len(animals) > 1 else next(iter(animals)), 'category': 'Golosinas' if snack else 'Alimentos', 'food_type': 'Snack' if snack else next((name for id, name in kinds.items() if id in ids), 'Alimento')}


def exact_price(product):
    price = product['prices']
    if price['currency_code'] != 'PEN' or price.get('price_range') or not price['price'] or not product['is_in_stock'] or not product['is_purchasable']:
        return None
    amount = Decimal(price['price']).scaleb(-int(price['currency_minor_unit']))
    return amount if amount > 0 else None


def normalize_food(parent, unit, classification):
    title = plain(parent['name'])
    if unit['type'] == 'variation':
        presentation = plain(unit['variation'])
        presentation = re.sub(r'^Presentaci[oó]n:\s*', '', presentation, flags=re.IGNORECASE)
        title += ' — ' + presentation
    else:
        measure = re.findall(r'\d+(?:[.,]\d+)?\s*(?:kg|grs?|g|ml|tabs?|und)\b', title, re.IGNORECASE)
        presentation = ' · '.join(measure) if measure else 'Presentación de la ficha original'
    images = unit.get('images') or parent.get('images') or []
    price = unit['prices']
    return {
        'source_id': unit['id'], 'source_parent_id': parent['id'], 'sku': f"ACULI-{unit['id']}",
        'name': title, 'price': str(exact_price(unit).quantize(Decimal('0.01'))), 'currency': 'PEN',
        'source_url': unit['permalink'],
        'image_url': (images[0].get('thumbnail') or images[0]['src']) if images else '',
        'image_original_url': images[0]['src'] if images else '',
        'presentation': presentation, **classification,
        'source_categories': [plain(c['name']) for c in parent['categories']],
        'source_price_minor_unit': price['currency_minor_unit'], 'source_price_raw': price['price'],
    }


def prepare_selection():
    products = json.loads((CACHE / 'products.json').read_text())
    taxonomy = {c['id']: c for c in json.loads((CACHE / 'categories.json').read_text())}
    units = {p['id']: p for p in json.loads((CACHE / 'variations.json').read_text())}
    candidates, excluded = [], Counter()
    for parent in products:
        classification = classify(parent, taxonomy)
        if not classification:
            continue
        if parent['type'] == 'simple':
            unit = parent if exact_price(parent) else None
        else:
            choices = [units[v['id']] for v in parent.get('variations', []) if v['id'] in units and exact_price(units[v['id']])]
            unit = min(choices, key=lambda p: (exact_price(p), p['id'])) if choices else None
        if not unit:
            excluded['sin_precio_o_no_disponible'] += 1
            continue
        candidates.append(normalize_food(parent, unit, classification))
    candidates.sort(key=lambda p: (not bool(p['image_url']), bool(re.search(r'(renal|urinari|hep[aá]t|diab[eé]t|obesity|obesidad|hipoalerg|metabolic|cachorro|kitten|senior)', p['name'], re.I)), p['source_parent_id']))
    brands = sorted({p['brand'] for p in candidates}, key=str.casefold)
    selected, selected_ids = [], set()
    for brand in brands:
        items = [p for p in candidates if p['brand'] == brand]
        for category, kind, pet in [('Alimentos', 'Seco', 'perros'), ('Alimentos', 'Seco', 'gatos'), ('Alimentos', 'Húmedo', 'perros'), ('Alimentos', 'Húmedo', 'gatos'), ('Alimentos', 'BARF', 'perros'), ('Alimentos', 'BARF', 'gatos'), ('Golosinas', 'Snack', 'perros'), ('Golosinas', 'Snack', 'gatos')]:
            match = next((p for p in items if p['category'] == category and p['food_type'] == kind and p['pet'] in (pet, 'ambos') and p['source_parent_id'] not in selected_ids), None)
            if match:
                selected.append(match)
                selected_ids.add(match['source_parent_id'])
        if not any(p['brand'] == brand for p in selected):
            selected.append(items[0])
            selected_ids.add(items[0]['source_parent_id'])
    snapshot = {'source': 'Acu Li', 'source_url': 'https://aculi.pe/', 'checked_at': datetime.now(ZoneInfo('America/Lima')).isoformat(timespec='seconds'), 'selection': 'Selección de alimentos y golosinas de todas las marcas con precio verificable y disponibilidad en la fuente', 'scope': 'foods', 'brands': brands, 'candidate_count': len(candidates), 'excluded': dict(excluded), 'products': selected}
    (ROOT / 'data/aculi-foods-draft.json').write_text(json.dumps(snapshot, ensure_ascii=False, indent=2) + '\n')
    print('SELECTION', len(selected), 'PRODUCTS;', len(brands), 'BRANDS;', Counter(p['category'] for p in selected), flush=True)
    print('BRANDS', ', '.join(brands), flush=True)


def download_selected():
    snapshot = json.loads((ROOT / 'data/aculi-foods-draft.json').read_text())
    def download(item):
        target = ROOT / 'web/themes/custom/patitas/assets/products'
        errors = []
        for url in dict.fromkeys([item['image_url'], item['image_original_url']]):
            if not url:
                continue
            parsed = urllib.parse.urlparse(url)
            ext = Path(parsed.path).suffix.lower()
            if parsed.hostname != 'aculi.pe' or ext not in {'.png', '.jpg', '.jpeg', '.webp'}:
                continue
            filename = f"aculi-{item['source_id']}{ext}"
            try:
                dest = target / filename
                if not dest.exists():
                    with urllib.request.urlopen(urllib.request.Request(url, headers=HEADERS), timeout=30) as response:
                        if not response.headers.get('Content-Type', '').startswith('image/'):
                            raise ValueError('La respuesta no es una imagen')
                        content = response.read(8 * 1024 * 1024 + 1)
                    if len(content) > 8 * 1024 * 1024:
                        raise ValueError('La imagen supera 8 MB')
                    dest.write_bytes(content)
                    dest.chmod(0o644)
                item['image_file'] = filename
                item['image_sha256'] = hashlib.sha256(dest.read_bytes()).hexdigest()
                return item
            except Exception as error:
                errors.append(str(error))
        dest = target / 'product-placeholder.svg'
        item['image_file'] = dest.name
        item['image_sha256'] = hashlib.sha256(dest.read_bytes()).hexdigest()
        item['image_unavailable'] = True
        print('IMAGEN NO DISPONIBLE', item['sku'], '; '.join(errors), flush=True)
        return item
    with ThreadPoolExecutor(max_workers=3) as pool:
        snapshot['products'] = list(pool.map(download, snapshot['products']))
    snapshot['missing_images'] = sum(bool(p.get('image_unavailable')) for p in snapshot['products'])
    output = ROOT / 'data/aculi-foods.json'
    output.write_text(json.dumps(snapshot, ensure_ascii=False, indent=2) + '\n')
    print(f'Lista la selección: {len(snapshot["products"])} productos de {len(snapshot["brands"])} marcas. Fotos no disponibles: {snapshot["missing_images"]}.', flush=True)


if __name__ == '__main__':
    parser = argparse.ArgumentParser()
    parser.add_argument('--discover', action='store_true')
    parser.add_argument('--variations', action='store_true')
    parser.add_argument('--select', action='store_true')
    parser.add_argument('--download', action='store_true')
    args = parser.parse_args()
    if args.discover:
        discover()
    if args.variations:
        data = pages('products', {'type': 'variation', 'orderby': 'id', 'order': 'asc'})
        CACHE.mkdir(parents=True, exist_ok=True)
        (CACHE / 'variations.json').write_text(json.dumps(data, ensure_ascii=False))
        print(f'Guardadas {len(data)} presentaciones con sus precios individuales.', flush=True)
    if args.select:
        prepare_selection()
    if args.download:
        download_selected()
