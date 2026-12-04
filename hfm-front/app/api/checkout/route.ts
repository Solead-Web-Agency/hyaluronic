import { NextRequest, NextResponse } from 'next/server';
import { bridgeGet, bridgePost } from '@/lib/ps';
import { getSessionUser } from '@/lib/session';
import { NO_STORE } from '@/lib/cacheContract';
import { visitorIp } from '@/lib/geoip';
import { detectLocale, knownIdLang } from '@/lib/requestLocale';

// Tunnel de commande : nécessite une session. L'id_customer est injecté côté serveur ;
// le bridge vérifie ensuite l'appartenance du panier + client+adresse+transporteur avant validateOrder().
// Données par-utilisateur + mutation : JAMAIS de cache.
export const dynamic = 'force-dynamic';

// Actions AUTORISÉES depuis le tunnel client. Les opérations privilégiées (marquer une commande
// payée, rembourser) ne transitent JAMAIS par ici : elles sont appelées en direct par les routes
// serveur vérifiées (retours PSP -> action 'order' + paid ; /api/payment/refund -> 'refund-order').
const CLIENT_ACTIONS = new Set(['set-address', 'set-carrier', 'voucher', 'pro-declaration', 'pro-medical', 'gls-relay', 'order']);

export async function GET(req: NextRequest) {
  const sp = req.nextUrl.searchParams;
  const params: Record<string, string | number> = {};
  // postcode / city : recherche de points relais GLS (action gls-relays).
  for (const k of ['action', 'id_cart', 'id_lang', 'id_currency', 'cart_token', 'postcode', 'city']) {
    const v = sp.get(k);
    if (v) params[k] = v;
  }
  // Langue de la page (libellés des transporteurs, etc.).
  const idLang = knownIdLang(req);
  if (idLang && !params.id_lang) params.id_lang = idLang;
  const user = await getSessionUser();
  if (user) params.id_customer = user.id_customer;
  return NextResponse.json(await bridgeGet('checkout', params), { headers: NO_STORE });
}

export async function POST(req: NextRequest) {
  const user = await getSessionUser();
  const body = await req.json().catch(() => ({}));
  const action = String(body.action || '');
  // Seule action ouverte sans connexion : le code promo sur un panier INVITÉ (lien « reprendre mon
  // panier » des e-mails de relance : la réduction doit s'appliquer dès l'arrivée, demande du
  // 30/11/2026). Le pont vérifie le jeton du panier (cart_token) ; sans jeton valide, il refuse.
  const guestVoucher = !user && action === 'voucher' && typeof body.cart_token === 'string' && body.cart_token !== '';
  if (!user && !guestVoucher) return NextResponse.json({ error: 'unauthenticated' }, { status: 401, headers: NO_STORE });
  // Allowlist : tout ce qui n'est pas une action client explicite est refusé (dont 'refund-order',
  // réservé à l'admin via /api/payment/refund).
  if (!CLIENT_ACTIONS.has(action)) {
    return NextResponse.json({ error: 'forbidden_action' }, { status: 403, headers: NO_STORE });
  }
  // Le statut de paiement et la référence PSP ne viennent JAMAIS du client : on les retire.
  // L'id_customer est imposé par la session (toute valeur cliente est écrasée).
  const forwarded: Record<string, unknown> = { ...body };
  if (user) forwarded.id_customer = user.id_customer;
  else delete forwarded.id_customer;
  delete forwarded.paid;
  delete forwarded.transaction_id;
  // Déclaration pro : l'IP du client (preuve d'acceptation) est lue ici, jamais fournie par le navigateur.
  delete forwarded.client_ip;
  // IP (posée par notre serveur, jamais celle envoyée par le navigateur) + langue : preuve de la
  // déclaration professionnelle, affichée en back-office sur la fiche commande.
  if (action === 'pro-declaration' || action === 'pro-medical' || action === 'order') {
    forwarded.client_ip = visitorIp(req.headers);
  }
  // Langue du client : celle envoyée par la page, sinon celle de la page d'où part l'appel. Le pont
  // crée la commande dans cette langue (confirmation, facture) et y aligne le panier.
  const locale = detectLocale(req, forwarded.locale);
  if (locale) {
    forwarded.locale = locale;
    if (!Number(forwarded.id_lang)) forwarded.id_lang = knownIdLang(req, locale);
  } else {
    delete forwarded.locale;
  }
  return NextResponse.json(await bridgePost('checkout', forwarded), { headers: NO_STORE });
}
