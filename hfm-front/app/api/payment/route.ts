import { NextRequest, NextResponse } from 'next/server';
import { bridgeGet } from '@/lib/ps';
import { getSessionUser } from '@/lib/session';
import { createOrder, vivaConfigured, vivaEnv } from '@/lib/viva';
import { paypalConfigured, paypalEnv } from '@/lib/paypal';
import { amazonConfigured, amazonEnv } from '@/lib/amazonpay';
import { NO_STORE } from '@/lib/cacheContract';
import { recordProConsent } from '@/lib/proConsent';

// Paiement (état PSP + création d'ordre) : JAMAIS de cache.
export const dynamic = 'force-dynamic';

// GET -> état des PSP pour le front (affiche chaque option si configurée).
// `configured`/`mode` restent l'état Viva (carte bancaire) pour compat ascendante.
export async function GET() {
  return NextResponse.json({
    configured: vivaConfigured,
    provider: 'viva',
    mode: vivaEnv,
    paypal: { configured: paypalConfigured, mode: paypalEnv },
    amazon: { configured: amazonConfigured, mode: amazonEnv },
  }, { headers: NO_STORE });
}

// POST {id_cart} -> crée une "payment order" Viva et renvoie l'URL Smart Checkout.
export async function POST(req: NextRequest) {
  const user = await getSessionUser();
  if (!user) return NextResponse.json({ error: 'unauthenticated' }, { status: 401, headers: NO_STORE });
  if (!vivaConfigured) return NextResponse.json({ error: 'viva_not_configured' }, { status: 501, headers: NO_STORE });

  const body = await req.json().catch(() => ({}));
  const id_cart = Number(body.id_cart);
  if (!id_cart) return NextResponse.json({ error: 'missing_cart' }, { status: 400, headers: NO_STORE });
  // Locale du client (pour rediriger dans la bonne langue au retour). Sécurisée : [a-z]{2}.
  const locale = /^[a-z]{2}$/.test(String(body.locale || '')) ? String(body.locale) : 'fr';

  // Montant TTC réel calculé côté serveur (transport inclus si transporteur choisi).
  const cart = await bridgeGet('cart', { id_cart, id_customer: user.id_customer });
  // [15/12/2026] Panier déjà commandé : aucun paiement n'est ouvert dessus. Sans ce contrôle, un client
  // revenu au tunnel après une commande par virement payait le même panier par carte (GUOVSKESJ, 09/12).
  if (cart?.ordered) {
    return NextResponse.json({ error: 'cart_ordered' }, { status: 409, headers: NO_STORE });
  }
  const total = Number(cart?.totals?.total_incl_tax ?? cart?.totals?.products_incl_tax ?? 0);
  if (total <= 0) return NextResponse.json({ error: 'empty_cart' }, { status: 400, headers: NO_STORE });
  // Panier contenant un produit retiré de la vente ou interdit dans le pays de livraison : aucun
  // paiement n'est ouvert (contrôle côté serveur, le navigateur ne fait pas foi).
  if (Array.isArray(cart?.blocked_products) && cart.blocked_products.length) {
    return NextResponse.json({ error: 'cart_blocked' }, { status: 409, headers: NO_STORE });
  }
  // Numéro de médecin exigé (pays coché sur un produit du panier) : pas de paiement tant qu'il n'est
  // pas enregistré avec la case « je suis médecin » (contrôle côté serveur).
  if (cart?.pro_rule === 'medical_id' && !cart?.pro_declared) {
    return NextResponse.json({ error: 'pro_medical_required' }, { status: 409, headers: NO_STORE });
  }
  // RPPS exigé (livraison en France, produit réservé aux praticiens) : aucun paiement n'est ouvert tant
  // que le pont ne voit pas, pour ce client, un numéro RPPS vérifié dans l'Annuaire Santé
  // ([10/12/2026] contrôle côté serveur, le navigateur ne fait pas foi).
  if (cart?.rpps_required && !cart?.pro_rpps_ok) {
    return NextResponse.json({ error: 'rpps_required' }, { status: 409, headers: NO_STORE });
  }
  await recordProConsent(req.headers, id_cart, user.id_customer, locale);

  try {
    const { orderCode, checkoutUrl } = await createOrder({
      amountCents: Math.round(total * 100),
      email: user.email,
      fullName: `${user.firstname} ${user.lastname}`.trim() || 'Client',
      // merchantTrns : relu au retour/webhook pour retrouver panier + langue.
      merchantTrns: `cart:${id_cart};cust:${user.id_customer};lang:${locale}`,
      customerTrns: `Commande Hyaluronic Filler Market`,
    });
    return NextResponse.json({ order_code: orderCode, checkout_url: checkoutUrl, amount: total }, { headers: NO_STORE });
  } catch (e) {
    return NextResponse.json({ error: 'viva_error', detail: (e as Error).message }, { status: 502, headers: NO_STORE });
  }
}
