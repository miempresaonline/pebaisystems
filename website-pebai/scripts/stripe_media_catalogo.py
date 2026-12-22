#!/usr/bin/env python3
"""Catálogo de PEBAI Media en Stripe: packs, extras, descuento de lanzamiento, IVA, portal de baja y avisos (webhook).

Uso:  python website-pebai/scripts/stripe_media_catalogo.py test     (entorno de prueba, STRIPE_TEST_KEY)
      python website-pebai/scripts/stripe_media_catalogo.py live     (cuenta real, STRIPE_SECRET_KEY; solo con el OK de Daniel)

Se puede repetir: lo que ya existe no se duplica. Los precios salen de dist/api/_media_lib.php (única fuente).
Deja los identificadores y las claves en website-pebai/private/stripe.json (fuera de git y de public_html).
"""
import json, pathlib, re, secrets, sys, urllib.error, urllib.parse, urllib.request

sys.stdout.reconfigure(encoding='utf-8')
RAIZ = pathlib.Path(__file__).resolve().parents[2]
PRIV = RAIZ / 'website-pebai/private/stripe.json'
VERSION = '2026-12-16.endive'
WEB = 'https://media.pebaisystems.es'
WEBHOOK = 'https://pebaisystems.es/api/stripe-webhook.php'
EVENTOS = ['checkout.session.completed', 'checkout.session.async_payment_succeeded', 'checkout.session.async_payment_failed',
           'invoice.paid', 'invoice.payment_failed', 'customer.subscription.updated', 'customer.subscription.deleted',
           'charge.refunded', 'charge.dispute.created', 'radar.early_fraud_warning.created']

modo = sys.argv[1] if len(sys.argv) > 1 else ''
if modo not in ('test', 'live'):
    sys.exit(__doc__)
env = dict(re.findall(r'(?m)^(STRIPE\w*)=[ \t]*(.*?)[ \t]*\r?$', (RAIZ / '.env').read_text(encoding='utf-8-sig')))
clave = env.get('STRIPE_TEST_KEY' if modo == 'test' else 'STRIPE_SECRET_KEY', '')
if not re.match(rf'(sk|rk)_{modo}_', clave):
    sys.exit(f'La clave del .env no es de modo {modo}.')


def plano(d, pre=''):
    for k, v in d.items():
        k = f'{pre}[{k}]' if pre else str(k)
        if isinstance(v, dict):
            yield from plano(v, k)
        elif isinstance(v, list):
            yield from plano(dict(enumerate(v)), k)
        else:
            yield k, ('true' if v else 'false') if isinstance(v, bool) else str(v)


def api(metodo, ruta, falta_ok=False, **d):
    cuerpo = urllib.parse.urlencode(list(plano(d)))
    url = 'https://api.stripe.com/v1/' + ruta + ('?' + cuerpo if metodo == 'GET' and cuerpo else '')
    r = urllib.request.Request(url, data=cuerpo.encode() if metodo == 'POST' else None, method=metodo,
                               headers={'Authorization': 'Bearer ' + clave, 'Stripe-Version': VERSION})
    try:
        return json.load(urllib.request.urlopen(r, timeout=40))
    except urllib.error.HTTPError as e:
        err = json.load(e)['error']
        if falta_ok and e.code == 404:
            return None
        sys.exit(f'Stripe {metodo} {ruta}: {e.code} {err.get("message")}')


php = (RAIZ / 'website-pebai/dist/api/_media_lib.php').read_text(encoding='utf-8')
packs = {k: (n, int(a), int(b)) for k, n, a, b in re.findall(r"'(\w+)'\s*=> \['([^']+)', (\d+), (\d+), \d+\],", php)}
extras = {k: (n, int(p)) for k, n, p in re.findall(r"'(\w+)'\s*=> \['([^']+)', (\d+), \[", php)}
assert len(packs) == 3 and len(extras) == 6, (packs, extras)

precios, cupones = {}, {}
for tipo, cosas in (('pack', packs), ('extra', extras)):
    for k, v in cosas.items():
        pid, nombre = f'media_{tipo}_{k}', ('PEBAI Media · Pack ' if tipo == 'pack' else 'PEBAI Media · ') + v[0]
        if not api('GET', 'products/' + pid, falta_ok=True):
            api('POST', 'products', id=pid, name=nombre, statement_descriptor='PEBAI MEDIA', metadata={'marca': 'media', 'tipo': tipo, 'clave': k})
        else:
            api('POST', 'products/' + pid, name=nombre, statement_descriptor='PEBAI MEDIA')
        hay = api('GET', 'prices', lookup_keys=[pid], active=True)['data']
        if not hay or hay[0]['unit_amount'] != v[1] * 100:
            hay = [api('POST', 'prices', product=pid, currency='eur', unit_amount=v[1] * 100, recurring={'interval': 'month'},
                       tax_behavior='exclusive', lookup_key=pid, transfer_lookup_key=True)]
        precios[k] = hay[0]['id']
        if tipo == 'pack':
            quita = (v[1] - v[2]) * 100
            cid = f'media_{k}_lanzamiento_{quita // 100}'
            if not api('GET', 'coupons/' + cid, falta_ok=True):
                api('POST', 'coupons', id=cid, name='Fundador: 3 primeros meses', amount_off=quita, currency='eur',
                    duration='repeating', duration_in_months=3, applies_to={'products': [pid]})
            cupones[k] = cid

iva = next((t for t in api('GET', 'tax_rates', active=True, limit=100)['data'] if t['percentage'] == 21 and not t['inclusive']), None) \
    or api('POST', 'tax_rates', display_name='IVA', percentage=21, inclusive=False, country='ES', jurisdiction='ES', tax_type='vat')

portal = next((p for p in api('GET', 'billing_portal/configurations', active=True, limit=100)['data'] if p['metadata'].get('marca') == 'media'), None)
if not portal:
    portal = api('POST', 'billing_portal/configurations', metadata={'marca': 'media'}, login_page={'enabled': True},
                 business_profile={'headline': 'PEBAI Media · tu suscripción', 'privacy_policy_url': WEB + '/privacidad.html', 'terms_of_service_url': WEB + '/condiciones.html'},
                 default_return_url=WEB + '/',
                 features={'customer_update': {'enabled': True, 'allowed_updates': ['email', 'address', 'tax_id', 'name', 'phone']},
                           'invoice_history': {'enabled': True}, 'payment_method_update': {'enabled': True},
                           'subscription_cancel': {'enabled': True, 'mode': 'at_period_end',
                                                   'cancellation_reason': {'enabled': True, 'options': ['too_expensive', 'missing_features', 'switched_service', 'unused', 'low_quality', 'other']}}})

# Formas de pago: tarjeta, Apple Pay, Google Pay, Link y domiciliación. Las que Stripe añade por su cuenta, fuera.
formas = next(c for c in api('GET', 'payment_method_configurations', limit=100)['data'] if c['is_default'])
quiero = {'card': 'on', 'apple_pay': 'on', 'google_pay': 'on', 'link': 'on', 'sepa_debit': 'on'}
cambios = {k: {'display_preference': {'preference': quiero.get(k, 'off')}} for k, v in formas.items()
           if isinstance(v, dict) and 'display_preference' in v and v['display_preference']['value'] != quiero.get(k, 'off') and v['display_preference'].get('overridable') is not False}
if cambios:
    api('POST', 'payment_method_configurations/' + formas['id'], **cambios)

datos = json.loads(PRIV.read_text(encoding='utf-8')) if PRIV.is_file() else {'activo': False, 'token_prueba': secrets.token_hex(12)}
antes = datos.get(modo, {})
hook = next((w for w in api('GET', 'webhook_endpoints', limit=100)['data'] if w['url'] == WEBHOOK), None)
secreto = antes.get('webhook')
if hook and not secreto:
    sys.exit('El webhook ya existe pero falta su secreto en private/stripe.json: bórralo en Stripe y repite.')
if not hook:
    hook = api('POST', 'webhook_endpoints', url=WEBHOOK, enabled_events=EVENTOS, api_version=VERSION, description='PEBAI Media: altas, cobros y bajas')
    secreto = hook['secret']

datos[modo] = {'clave': clave, 'webhook': secreto, 'precios': precios, 'cupones': cupones, 'iva': iva['id'],
               'portal': portal['id'], 'portal_url': portal['login_page']['url']}
PRIV.write_text(json.dumps(datos, ensure_ascii=False, indent=1), encoding='utf-8')
print(f'{modo}: {len(precios)} precios, {len(cupones)} descuentos, IVA {iva["percentage"]} %, portal y webhook listos → private/stripe.json')
