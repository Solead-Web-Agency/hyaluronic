import { NextRequest, NextResponse } from 'next/server';
import { bridgeGet } from '@/lib/ps';
import { getSessionUser } from '@/lib/session';
import { updateCheckoutSession } from '@/lib/amazonpay';
import { locales, defaultLocale } from '@/lib/i18n-config';
import { recordProConsent } from '@/lib/proConsent';

const BASE = process.env.PUBLIC_BASE_URL || 'http://localhost:3000';

// Amazon renvoie ici après le login acheteur : ?amazonCheckoutSessionId=...&cart=..&lang=..
// On fixe le montant (AuthorizeWithCapture) + l'URL de résultat, puis on redirige vers Amazon pour confirmation.
export async function GET(req: NextRequest) {
  const sp = req.nextUrl.searchParams;
  const sessionId = sp.get('amazonCheckoutSessionId');
  const id_cart = Number(sp.get('cart') || 0);
  const langParam = sp.get('lang') || '';
  const lang = (locales as readonly string[]).includes(langParam) ? langParam : defaultLocale;
  const fail = () => NextResponse.redirect(`${BASE}/${lang}/checkout?amazon_failed=1`, { status: 303 });

  if (!sessionId || !id_cart) return fail();
  const user = await getSessionUser();
  if (!user) return fail();

  const cart = await bridgeGet('cart', { id_cart, id_customer: user.id_customer }).catch(() => null);
  const total = Number(cart?.totals?.total_incl_tax ?? cart?.totals?.products_incl_tax ?? 0);
  // [15/12/2026] Panier déjà commandé : aucun paiement n'est ouvert dessus. Sans ce contrôle, un client
  // revenu au tunnel après une commande par virement payait le même panier par carte (GUOVSKESJ, 09/12).
  if (cart?.ordered) {
    return NextResponse.redirect(`${BASE}/${lang}/checkout`, { status: 303 });
  }
  if (total <= 0) return fail();
  // Produit retiré de la vente ou interdit dans le pays de livraison : aucun paiement n'est ouvert.
  if (Array.isArray(cart?.blocked_products) && cart.blocked_products.length) {
    return NextResponse.redirect(`${BASE}/${lang}/checkout`, { status: 303 });
  }
  // Numéro de médecin exigé (pays coché sur un produit du panier) : pas de paiement tant qu'il n'est
  // pas enregistré avec la case « je suis médecin » (contrôle côté serveur).
  if (cart?.pro_rule === 'medical_id' && !cart?.pro_declared) {
    return NextResponse.redirect(`${BASE}/${lang}/checkout`, { status: 303 });
  }
  // RPPS exigé (livraison en France) : pas de paiement sans numéro RPPS vérifié dans l'Annuaire Santé
  // ([10/12/2026] contrôle côté serveur). Retour au tunnel, qui demande le numéro.
  if (cart?.rpps_required && !cart?.pro_rpps_ok) {
    return NextResponse.redirect(`${BASE}/${lang}/checkout`, { status: 303 });
  }
  await recordProConsent(req.headers, id_cart, user.id_customer, lang);

  const resultUrl = `${BASE}/api/payment/amazon/return?cart=${id_cart}&lang=${lang}`;
  const upd = await updateCheckoutSession(sessionId, total, resultUrl, id_cart).catch(() => null);
  if (!upd?.ok || !upd.redirectUrl) return fail();
  return NextResponse.redirect(upd.redirectUrl, { status: 303 });
}
