import { NextRequest, NextResponse } from 'next/server';
import { bridgeGet } from '@/lib/ps';
import { getSessionUser } from '@/lib/session';
import { createOrder, paypalConfigured } from '@/lib/paypal';
import { recordProConsent } from '@/lib/proConsent';

const BASE = process.env.PUBLIC_BASE_URL || 'http://localhost:3000';

// POST {id_cart, locale} -> crée une commande PayPal et renvoie l'URL d'approbation.
export async function POST(req: NextRequest) {
  const user = await getSessionUser();
  if (!user) return NextResponse.json({ error: 'unauthenticated' }, { status: 401 });
  if (!paypalConfigured) return NextResponse.json({ error: 'paypal_not_configured' }, { status: 501 });

  const body = await req.json().catch(() => ({}));
  const id_cart = Number(body.id_cart);
  if (!id_cart) return NextResponse.json({ error: 'missing_cart' }, { status: 400 });
  const locale = /^[a-z]{2}$/.test(String(body.locale || '')) ? String(body.locale) : 'fr';

  // Montant TTC réel calculé côté serveur (transport inclus si transporteur choisi).
  const cart = await bridgeGet('cart', { id_cart, id_customer: user.id_customer });
  const total = Number(cart?.totals?.total_incl_tax ?? cart?.totals?.products_incl_tax ?? 0);
  // [15/12/2026] Panier déjà commandé : aucun paiement n'est ouvert dessus. Sans ce contrôle, un client
  // revenu au tunnel après une commande par virement payait le même panier par carte (GUOVSKESJ, 09/12).
  if (cart?.ordered) {
    return NextResponse.json({ error: 'cart_ordered' }, { status: 409 });
  }
  if (total <= 0) return NextResponse.json({ error: 'empty_cart' }, { status: 400 });
  // Produit retiré de la vente ou interdit dans le pays de livraison : aucun paiement n'est ouvert.
  if (Array.isArray(cart?.blocked_products) && cart.blocked_products.length) {
    return NextResponse.json({ error: 'cart_blocked' }, { status: 409 });
  }
  // Numéro de médecin exigé (pays coché sur un produit du panier) : pas de paiement tant qu'il n'est
  // pas enregistré avec la case « je suis médecin » (contrôle côté serveur).
  if (cart?.pro_rule === 'medical_id' && !cart?.pro_declared) {
    return NextResponse.json({ error: 'pro_medical_required' }, { status: 409 });
  }
  // RPPS exigé (livraison en France, produit réservé aux praticiens) : aucun paiement n'est ouvert tant
  // que le pont ne voit pas, pour ce client, un numéro RPPS vérifié dans l'Annuaire Santé
  // ([10/12/2026] contrôle côté serveur, le navigateur ne fait pas foi).
  if (cart?.rpps_required && !cart?.pro_rpps_ok) {
    return NextResponse.json({ error: 'rpps_required' }, { status: 409 });
  }
  await recordProConsent(req.headers, id_cart, user.id_customer, locale);

  try {
    const { orderId, approveUrl } = await createOrder({
      amountEUR: total,
      // custom_id : relu à la capture pour retrouver panier + langue (max 127 car).
      customId: `cart:${id_cart};cust:${user.id_customer};lang:${locale}`,
      returnUrl: `${BASE}/api/payment/paypal/return`,
      cancelUrl: `${BASE}/${locale}/checkout?paypal_cancel=1`,
      description: 'Commande Hyaluronic Filler Market',
    });
    return NextResponse.json({ order_id: orderId, checkout_url: approveUrl, amount: total });
  } catch (e) {
    return NextResponse.json({ error: 'paypal_error', detail: (e as Error).message }, { status: 502 });
  }
}
