"""Complete a demo order through Commerce's real guest checkout."""
import runpy
from pathlib import Path

helpers = runpy.run_path(str(Path(__file__).with_name('check-local.py')))
client, get, parse, post_form = [helpers[x] for x in ('client', 'get', 'parse', 'post_form')]
c = client()
p = parse(get(c, helpers['PRODUCT_URL']), 'patitas-add-to-cart')
cart, _ = post_form(c, p, {'quantity': '1', 'op': 'Añadir al carrito'})
import re
checkout = re.search(r'href="(/checkout/[^\"]+)"', cart).group(1)
page = get(c, checkout)
p = parse(page, 'commerce-checkout-flow-multistep-default')
p.fields['contact_information[email]'] = 'cliente-prueba@patitas.example'
p.fields['contact_information[email_confirm]'] = 'cliente-prueba@patitas.example'
button = p.buttons[-1]
review, url = post_form(c, p, {button['name']: button['value']})
assert url.endswith('/review'), (url, review[:500])
p = parse(review, 'commerce-checkout-flow-multistep-default')
assert 'Pago al recoger (demostración)' in review
assert 'Confirmar pedido de prueba' in review
button = p.buttons[-1]
complete, url = post_form(c, p, {button['name']: button['value']})
assert url.endswith('/complete'), url
assert 'no se realizará ningún cobro ni entrega' in complete
assert 'completion_register' not in complete
assert 'Tu carrito está vacío' in get(c, '/carrito')
print('OK: pedido de invitado completado sin cobros reales y carrito vaciado')
