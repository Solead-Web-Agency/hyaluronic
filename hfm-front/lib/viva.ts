// Client serveur Viva Wallet — API "classique" en Basic auth (Merchant ID + API Key).
// AUCUN identifiant dédié PrestaShop / canal partenaire => PAS de commission 0,3 %.
// Cette voie ne nécessite ni Client Secret ni Source Code (contrairement au Smart Checkout v2 OAuth).
// LIVE uniquement si demandé EXPLICITEMENT (VIVA_ENV=live) : une variable absente ou mal saisie
// ne doit jamais faire encaisser de l'argent réel (ex. sur la pré-prod).
const ENV = process.env.VIVA_ENV === 'live' ? 'live' : 'demo';
const MERCHANT_ID = process.env.VIVA_MERCHANT_ID || '';
const API_KEY = process.env.VIVA_API_KEY || '';
// Source de paiement optionnelle (sinon la source par défaut du compte est utilisée).
const SOURCE_CODE = process.env.VIVA_SOURCE_CODE || '';

// Host "web" Viva (héberge l'API classique /api/* + la page de paiement /web/checkout).
const WEB = ENV === 'demo' ? 'https://demo.vivapayments.com' : 'https://www.vivapayments.com';

const BASIC = 'Basic ' + Buffer.from(`${MERCHANT_ID}:${API_KEY}`).toString('base64');

// Statuts de transaction Viva (API classique) : F = finalisée (payée), C = en compensation
// (clearing, fonds acquis), A = PRÉ-AUTORISÉE NON CAPTURÉE, E = échec, X = annulée, R = remboursée.
// `A` n'est PAS un paiement : une pré-autorisation jamais capturée expire sans fonds. On ne crée
// donc la commande « payée » que sur F/C.
export const VIVA_SUCCESS_STATUS = ['F', 'C'];
export const VIVA_FAILED_STATUS = ['E'];

// Tout passe par Merchant ID + API Key (qu'on possède déjà).
export const vivaConfigured = !!(MERCHANT_ID && API_KEY);
export const vivaEnv = ENV;

type CreateOrderArgs = {
  amountCents: number;
  email: string;
  fullName: string;
  merchantTrns: string; // ex. "cart:123;cust:45;lang:fr" (relu à la vérification)
  customerTrns: string; // libellé visible par le client
};

/** Code d'ordre Viva lu dans le texte JSON brut, chiffre pour chiffre ('' si absent ou nul). */
export function exactOrderCode(jsonText: string): string {
  const m = jsonText.match(/"OrderCode"\s*:\s*"?(\d{1,20})"?/);
  return m && !/^0+$/.test(m[1]) ? m[1] : '';
}

/** Crée une payment order (API classique, Basic auth) et renvoie l'orderCode + l'URL de paiement. */
export async function createOrder(a: CreateOrderArgs): Promise<{ orderCode: string; checkoutUrl: string }> {
  const body: Record<string, unknown> = {
    amount: a.amountCents,
    currencyCode: 978, // EUR
    customerTrns: a.customerTrns,
    merchantTrns: a.merchantTrns,
    paymentTimeout: 1800,
    requestLang: 'fr-FR',
    email: a.email,
    fullName: a.fullName,
    allowRecurring: false,
  };
  if (SOURCE_CODE) body.sourceCode = SOURCE_CODE;

  const r = await fetch(`${WEB}/api/orders`, {
    method: 'POST',
    headers: { Authorization: BASIC, 'Content-Type': 'application/json' },
    body: JSON.stringify(body),
    cache: 'no-store',
  });
  // [03/12/2026] OrderCode est un nombre à 16 chiffres ; environ un sur dix dépasse 2^53, la limite
  // des entiers exacts en JavaScript. Lu par JSON.parse il était ARRONDI (…479 devenait …480) et le
  // client était envoyé vers un ordre de paiement qui n'existe pas (panier 408890, le 03/12).
  // On le lit donc tel quel dans le TEXTE de la réponse, jamais comme un nombre.
  const text = await r.text().catch(() => '');
  let data: { Success?: boolean; ErrorText?: string } = {};
  try {
    data = JSON.parse(text);
  } catch {
    /* réponse illisible : traitée comme un échec ci-dessous */
  }
  const orderCode = exactOrderCode(text);
  if (!r.ok || !orderCode || data.Success === false) {
    throw new Error('viva_order_failed: ' + (data.ErrorText || text.slice(0, 300)));
  }
  return { orderCode, checkoutUrl: `${WEB}/web/checkout?ref=${orderCode}` };
}

/** Récupère une transaction (API classique, Basic auth) pour vérifier le paiement. */
export async function getTransaction(transactionId: string): Promise<{
  ok: boolean;
  statusId?: string;
  amount?: number;
  merchantTrns?: string;
  orderCode?: string;
  raw: unknown;
}> {
  const r = await fetch(`${WEB}/api/transactions/${encodeURIComponent(transactionId)}`, {
    headers: { Authorization: BASIC },
    cache: 'no-store',
  });
  const text = await r.text().catch(() => '');
  let data: any = {}; // eslint-disable-line @typescript-eslint/no-explicit-any
  try {
    data = JSON.parse(text);
  } catch {
    /* réponse illisible */
  }
  if (!r.ok) return { ok: false, raw: data };
  // L'API classique renvoie une ENVELOPPE : { ErrorCode, ErrorText, Success, Transactions: [ {...} ] }
  // (cf. module officiel modules/vivawallet/controllers/front/success.php). Une transaction
  // inconnue répond HTTP 200 avec ErrorCode 404 et Transactions vide. Lire StatusId à la racine
  // (ancien code) donnait toujours `undefined` -> tout paiement CB finissait en « non confirmé ».
  // Repli sur la racine si un jour la réponse n'est plus enveloppée.
  const errorCode = Number(data?.ErrorCode ?? 0);
  const list: unknown[] = Array.isArray(data?.Transactions) ? data.Transactions : [];
  const t = (list.find(
    (x) => String((x as { TransactionId?: string })?.TransactionId || '').toLowerCase() === transactionId.toLowerCase()
  ) ?? list[0] ?? (data?.StatusId ? data : null)) as Record<string, unknown> | null;
  if (errorCode !== 0 || !t) return { ok: false, raw: data };
  const amount = Number(t.Amount);
  return {
    ok: true,
    statusId: typeof t.StatusId === 'string' ? t.StatusId : undefined,
    amount: Number.isFinite(amount) ? amount : undefined,
    merchantTrns: typeof t.MerchantTrns === 'string' ? t.MerchantTrns : undefined,
    // Jamais le nombre arrondi par JSON.parse (cf. createOrder) : le code exact, lu dans le texte.
    orderCode: exactOrderCode(text) || undefined,
    raw: data,
  };
}

/** Clé de vérification du webhook : Viva GET notre URL et attend { "Key": "<clé>" }. */
let webhookKeyCache: string | null = null;
export async function getWebhookKey(): Promise<string> {
  if (process.env.VIVA_WEBHOOK_KEY) return process.env.VIVA_WEBHOOK_KEY;
  if (webhookKeyCache) return webhookKeyCache;
  if (!vivaConfigured) return '';
  const r = await fetch(`${WEB}/api/messages/config/token`, {
    headers: { Authorization: BASIC },
    cache: 'no-store',
  });
  const data = await r.json().catch(() => ({}));
  webhookKeyCache = data?.Key || '';
  return webhookKeyCache as string;
}

/** Remboursement (total/partiel) — API classique, Basic auth. */
export async function refundTransaction(transactionId: string, amountCents: number): Promise<{ ok: boolean; data: unknown }> {
  const r = await fetch(`${WEB}/api/transactions/${encodeURIComponent(transactionId)}?amount=${amountCents}`, {
    method: 'DELETE',
    headers: { Authorization: BASIC, Accept: 'application/json' },
    cache: 'no-store',
  });
  const data = await r.json().catch(() => ({}));
  return { ok: r.ok, data };
}
