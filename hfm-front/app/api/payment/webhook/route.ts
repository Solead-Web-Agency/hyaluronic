import { NextRequest, NextResponse } from 'next/server';
import { bridgePost } from '@/lib/ps';
import { getTransaction, getWebhookKey, VIVA_SUCCESS_STATUS } from '@/lib/viva';

// EventTypeId Viva (cf. module officiel) : 1796 = paiement créé (succès), 1798 = échec.
const EVENT_SUCCESS = 1796;
const EVENT_FAILURE = 1798;

// Vérification de l'URL par Viva : GET attendu renvoyant { "Key": "<clé>" }.
export async function GET() {
  const Key = await getWebhookKey().catch(() => '');
  return NextResponse.json({ Key });
}

export async function POST(req: NextRequest) {
  const payload = await req.json().catch(() => null);
  const eventTypeId = Number(payload?.EventTypeId ?? payload?.eventTypeId ?? 0);
  const data = payload?.EventData || payload?.eventData || payload || {};
  const transactionId = data?.TransactionId || data?.transactionId;
  if (!transactionId) return NextResponse.json({ ok: true, ignored: true });

  // On ne traite que les évènements de succès (l'échec ne crée pas de commande).
  if (eventTypeId && eventTypeId === EVENT_FAILURE) {
    return NextResponse.json({ ok: true, ignored: 'failure' });
  }

  // Ne jamais faire confiance au corps : on revérifie la transaction côté Viva.
  const tx = await getTransaction(String(transactionId));
  if (!tx.ok || !tx.statusId || !VIVA_SUCCESS_STATUS.includes(tx.statusId)) {
    return NextResponse.json({ ok: true, ignored: 'not_paid' });
  }
  const m = /cart:(\d+)/.exec(tx.merchantTrns || '');
  const id_cart = m ? Number(m[1]) : 0;
  if (!id_cart) return NextResponse.json({ ok: true, ignored: 'no_cart' });

  const order = await bridgePost('checkout', {
    action: 'order',
    id_cart,
    paid: 1,
    payment_method: 'Carte bancaire (Viva Wallet)',
    transaction_id: String(transactionId),
    // Langue du client, scellée dans le paiement au départ (merchantTrns « …;lang:es ») : la commande
    // créée par la notification part dans sa langue, comme au retour du client.
    ...(/lang:([a-z]{2})/.exec(tx.merchantTrns || '') ? { locale: /lang:([a-z]{2})/.exec(tx.merchantTrns || '')![1] } : {}),
    // Montant encaissé (EUR, cf. return/route.ts) -> garde-fou montant côté bridge.
    amount_paid: tx.amount,
  }).catch(() => null);
  // [30/11/2026] Paiement encaissé mais commande non créée : on répond en ERREUR pour que Viva renvoie
  // la notification plus tard (avant, on répondait « ok » et l'échec passait inaperçu). Le bridge a
  // déjà alerté la boutique ; une transaction déjà rattachée à une autre commande n'est pas rejouée.
  if (!order?.ok && order?.error !== 'transaction_already_used') {
    console.error(`[viva webhook] paiement encaissé SANS commande : panier ${id_cart}, transaction ${transactionId}, erreur ${order?.error ?? 'bridge injoignable'}`);
    return NextResponse.json({ ok: false, error: order?.error ?? 'bridge_unreachable' }, { status: 500 });
  }
  return NextResponse.json({ ok: true, event: eventTypeId || EVENT_SUCCESS });
}
