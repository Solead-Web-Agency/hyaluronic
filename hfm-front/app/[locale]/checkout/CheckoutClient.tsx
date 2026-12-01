'use client';

import { useCallback, useEffect, useMemo, useState, useRef } from 'react';
import { useTranslations, useLocale } from 'next-intl';
import { Link } from '@/i18n/navigation';
import { useRouter } from '@/i18n/navigation';
import { useStore } from '../../store';
import { fmt } from '@/lib/cardModel';
import { trackPurchase, trackAdsConversion, type EcItem } from '@/lib/gtm';
import AddressForm, { type Address, prettyCountry } from '../../components/AddressForm';
import { useCountries } from '@/lib/useCountries';
import AmazonPayButton from '../../components/AmazonPayButton';

type Carrier = {
  id_carrier: number;
  name: string;
  delay: string;
  price_incl_tax: number;
  price_excl_tax: number;
  logo: string | null;
  // Transporteur « Relais GLS » : un point relais doit être choisi (bridge lib/gls_relay.php).
  gls_relay?: boolean;
};

type GlsRelay = {
  id: string;
  name: string;
  street: string;
  postcode: string;
  city: string;
  distance_km?: number;
};

type Totals = {
  products_excl_tax: number;
  products_incl_tax: number;
  shipping_incl_tax: number;
  total_excl_tax: number;
  total_incl_tax: number;
  total_discounts?: number;
  // Détail TVA (bridge cart.php::cartTotals) — absents si bridge plus ancien.
  shipping_excl_tax?: number;
  discounts_excl_tax?: number;
  tax_total?: number;
  tax_lines?: { rate: number; base: number; amount: number }[];
};

// Coordonnées de paiement hors-ligne (virement / chèque), renvoyées par le bridge à la
// confirmation quand la commande est en attente de règlement. Lues côté PS depuis la config
// (ps_wirepayment / ps_checkpayment) — jamais codées en dur.
type PayInstructions = {
  wire: { owner: string; details: string; address: string; reservation_days: number };
  cheque: { payee: string; address: string };
};

// Hors ligne : virement uniquement (le chèque n'est plus proposé, demande client 10/2026).
const PAYMENTS = ['Virement bancaire'];
// Rouge des messages bloquants (contraste AA sur fond clair).
const MISSING_RED = '#B42318';
const VIVA_PAYMENT = 'Carte bancaire (Viva Wallet)';
const PAYPAL_PAYMENT = 'PayPal';
const AMAZON_PAYMENT = 'Amazon Pay';

// Règle B1 (exonération de TVA) : la mention n'est affichée que pour une livraison HORS France
// (Corse et Monaco = territoire de TVA française) ET (n° de TVA validé OU pays hors UE).
const FR_VAT_TERRITORY = new Set(['FR', 'cos', 'MC']);
const EU_ISO = new Set(['AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR', 'DE', 'GR', 'HU', 'IE', 'IT', 'LV', 'LT', 'LU', 'MT', 'NL', 'PL', 'PT', 'RO', 'SK', 'SI', 'ES', 'SE']);
// E-mail : contrôle de forme minimal côté front (le bridge revalide).
const EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/;
// RPPS = 11 chiffres, ADELI = 9 chiffres.
const RPPS_RE = /^(\d{9}|\d{11})$/;
// Bloc « montant HT en gros + soit X € TTC dessous » (règle M2).
const ttcLine: React.CSSProperties = { display: 'block', fontSize: '11px', fontWeight: 500, color: '#8A8170', marginTop: '2px', whiteSpace: 'nowrap' };
const errText: React.CSSProperties = { display: 'block', fontSize: '12px', color: MISSING_RED, marginTop: '6px', lineHeight: 1.45 };
const fieldLabel: React.CSSProperties = { display: 'block', fontSize: '11px', fontWeight: 700, letterSpacing: '.08em', textTransform: 'uppercase', color: '#8A8170', marginBottom: '6px' };

const stepBadge = (n: number, active: boolean): React.CSSProperties => ({
  width: '24px',
  height: '24px',
  borderRadius: '50%',
  background: active ? '#434343' : '#C9C2AF',
  color: '#fff',
  fontSize: '12px',
  fontWeight: 700,
  display: 'flex',
  alignItems: 'center',
  justifyContent: 'center',
  flex: 'none',
});

const cardStyle: React.CSSProperties = {
  background: '#fff',
  border: '1px solid #ECEAE3',
  borderRadius: '8px',
  padding: '24px',
};

const titleStyle: React.CSSProperties = {
  fontFamily: "'Spectral',serif",
  fontSize: '18px',
  color: '#2B2B2B',
};

// ---------- Logos des moyens de paiement (images officielles dans public/pay/) ----------
const CardLogos: React.ReactElement = (
  <span style={{ display: 'inline-flex', flexWrap: 'wrap', gap: '5px', flex: '0 1 auto', alignItems: 'center' }}>
    <img src="/pay/visa.svg" alt="Visa" loading="lazy" decoding="async" height={23} style={{ height: '23px', width: 'auto', display: 'block' }} />
    <img src="/pay/mastercard.svg" alt="Mastercard" loading="lazy" decoding="async" height={23} style={{ height: '23px', width: 'auto', display: 'block' }} />
    <img src="/pay/cb.svg" alt="CB" loading="lazy" decoding="async" height={23} style={{ height: '23px', width: 'auto', display: 'block' }} />
    {/* Portefeuilles proposés par la page de paiement Viva (même moyen « carte bancaire »). */}
    <img src="/pay/applepay.svg" alt="Apple Pay" loading="lazy" decoding="async" height={23} style={{ height: '23px', width: 'auto', display: 'block' }} />
    <img src="/pay/googlepay.svg" alt="Google Pay" loading="lazy" decoding="async" height={23} style={{ height: '23px', width: 'auto', display: 'block' }} />
    <img src="/pay/samsungpay.svg" alt="Samsung Pay" loading="lazy" decoding="async" height={23} style={{ height: '23px', width: 'auto', display: 'block' }} />
  </span>
);
const PaypalLogo: React.ReactElement = (
  <img src="/pay/paypal.svg" alt="PayPal" style={{ height: '22px', width: 'auto', display: 'block', flex: 'none' }} />
);
const AmazonLogo: React.ReactElement = (
  <img src="/pay/amazonpay.png" alt="Amazon Pay" style={{ height: '20px', width: 'auto', display: 'block', flex: 'none' }} />
);
const BankIcon: React.ReactElement = (
  <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="#55606F" strokeWidth={1.6} strokeLinecap="round" strokeLinejoin="round" style={{ flex: 'none' }} aria-hidden="true"><path d="M3 21h18M5 21V10M19 21V10M9 21v-7h6v7M3 10l9-6 9 6z" /></svg>
);
const ChequeIcon: React.ReactElement = (
  <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="#55606F" strokeWidth={1.6} strokeLinecap="round" strokeLinejoin="round" style={{ flex: 'none' }} aria-hidden="true"><rect x="3" y="6" width="18" height="12" rx="2" /><path d="M7 11h7M7 14h4M16.4 13.6l1.1 1.1 2-2.2" /></svg>
);
// Fallback transporteur sans logo (colis)
const ParcelIcon: React.ReactElement = (
  <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#9AA391" strokeWidth={1.5} strokeLinecap="round" strokeLinejoin="round" aria-hidden="true"><path d="M3 8l9-5 9 5v8l-9 5-9-5z" /><path d="M3 8l9 5 9-5M12 13v8" /></svg>
);

export default function CheckoutClient() {
  const { cart, customer, authReady, refreshCart, guestCheckout, updateLine, removeLine } = useStore();
  const router = useRouter();
  const t = useTranslations('checkout');
  const tCart = useTranslations('cart');
  const tc = useTranslations('common');
  const locale = useLocale();

  const paymentLabel = (p: string) =>
    p === 'Virement bancaire' ? t('paymentTransfer') : p === 'Chèque' ? t('paymentCheck') : p;

  const [addresses, setAddresses] = useState<Address[]>([]);
  const [selAddress, setSelAddress] = useState<number | null>(null);
  const [showAddrForm, setShowAddrForm] = useState(false);
  const [editAddr, setEditAddr] = useState<Address | null>(null);

  const [carriers, setCarriers] = useState<Carrier[]>([]);
  const [selCarrier, setSelCarrier] = useState<number | null>(null);
  const [loadingCarriers, setLoadingCarriers] = useState(false);
  // Point relais GLS (transporteur « Relais GLS »).
  const [glsRelays, setGlsRelays] = useState<GlsRelay[]>([]);
  const [glsSelected, setGlsSelected] = useState<GlsRelay | null>(null);
  const [glsLoading, setGlsLoading] = useState(false);
  const [glsErr, setGlsErr] = useState<string | null>(null);
  const [glsPostcode, setGlsPostcode] = useState('');
  const [glsCity, setGlsCity] = useState('');

  // Mode invité (commande sans compte)
  const [guestEmail, setGuestEmail] = useState('');
  const [guestFirst, setGuestFirst] = useState('');
  const [guestLast, setGuestLast] = useState('');
  const [guestBusy, setGuestBusy] = useState(false);
  const [guestErr, setGuestErr] = useState<string | null>(null);
  const [enteredAsGuest, setEnteredAsGuest] = useState(false); // identité saisie en invité → propose « Modifier »
  const [editIdentity, setEditIdentity] = useState(false); // rouvre le formulaire pour modifier les coordonnées invité
  // Erreurs par champ du formulaire invité (affichées sous le champ, focus sur le premier).
  const [guestFieldErr, setGuestFieldErr] = useState<{ first?: string; last?: string; email?: string }>({});
  // Récapitulatif repliable en haut de page (mobile).
  const [mobSumOpen, setMobSumOpen] = useState(false);
  // id_country -> code ISO (pour la règle d'affichage de l'exonération de TVA).
  // Pays (lecture partagée avec le formulaire d'adresse, lib/useCountries.ts) : codes ISO, et noms
  // dans la langue de la page pour afficher les adresses enregistrées.
  const countryList = useCountries();
  const countryIso = useMemo(() => {
    const m: Record<number, string> = {};
    for (const c of countryList) m[c.id_country] = c.iso_code;
    return m;
  }, [countryList]);
  const countryName = useMemo(() => {
    const m: Record<number, string> = {};
    for (const c of countryList) m[c.id_country] = c.name;
    return m;
  }, [countryList]);

  const [payment, setPayment] = useState<string>(PAYMENTS[0]);
  const [acceptedTerms, setAcceptedTerms] = useState(false); // CGV + politique de confidentialité (obligatoire)
  const [totals, setTotals] = useState<Totals | null>(null);

  // RPPS / ADELI — requis seulement si le panier contient un produit réservé praticiens.
  const [rpps, setRpps] = useState('');
  const [rppsInfo, setRppsInfo] = useState<{ nom?: string; prenom?: string; profession?: string } | null>(null);
  const [rppsChecking, setRppsChecking] = useState(false);
  const [rppsSoftNote, setRppsSoftNote] = useState(false); // numéro accepté mais non rapproché au registre
  // Deux voies pour les produits réservés praticiens : numéro RPPS, OU attestation "pro" (moins de friction).
  const [rppsMode, setRppsMode] = useState<'number' | 'pro'>('number');
  const [attestation, setAttestation] = useState(false);
  const [proDoc, setProDoc] = useState<{ name: string; data: string } | null>(null);
  const [rppsValidated, setRppsValidated] = useState(false); // déjà validé pour ce compte / cet email
  const [editPro, setEditPro] = useState(false); // rouvrir le formulaire malgré une validation existante
  const rppsNeeded = cart.rpps_required;
  const rppsValid = RPPS_RE.test(rpps.trim()); // RPPS 11 chiffres ou ADELI 9 chiffres
  // Exigence satisfaite : déjà validé (compte/email) OU numéro RPPS valide OU attestation cochée.
  const rppsSatisfied = rppsValidated || (rppsMode === 'pro' ? attestation : rppsValid);
  const PRO_CONTACT_EMAIL = 'sales@hyaluronicfillermarket.com';

  // Règle « produits réservés aux pros » du pays de livraison (bridge lib/pro_rules.php) :
  // RPPS (France) / déclaration sur l'honneur + double validation (reste de l'Europe) / interdit.
  const proRule = cart.pro_rule;
  const proProducts = cart.pro_products ?? [];
  const declNeeded = proRule === 'declaration' && proProducts.length > 0;
  const proForbidden = proRule === 'forbidden' && proProducts.length > 0;
  // Numéro de médecin (pays coché sur un produit du panier, hors France — bridge RULE_MEDICAL) :
  // numéro OBLIGATOIRE (non vérifié) ET case « je suis médecin » OBLIGATOIRE. Jamais le mot « RPPS ».
  const medNeeded = proRule === 'medical_id' && proProducts.length > 0;
  const showProCard = rppsNeeded || declNeeded || proForbidden || medNeeded;
  const [medNumber, setMedNumber] = useState('');
  const [medChecked, setMedChecked] = useState(false);
  // Numéro enregistré côté serveur pour ce panier (null = rien d'enregistré).
  const [medSaved, setMedSaved] = useState<string | null>(null);
  const [medErr, setMedErr] = useState<string | null>(null);
  const medInitCart = useRef<number | null>(null);
  const medAttestText = t('medAttest');
  // Reprise à l'ouverture : numéro déjà enregistré sur ce panier (case cochée), sinon le dernier
  // numéro saisi par ce client, à confirmer en cochant la case.
  useEffect(() => {
    if (!medNeeded || !cart.id_cart || medInitCart.current === cart.id_cart) return;
    medInitCart.current = cart.id_cart;
    const known = cart.pro_medical_number ?? '';
    setMedNumber(known);
    setMedChecked(cart.pro_declared && !!known);
    setMedSaved(cart.pro_declared && known ? known : null);
  }, [medNeeded, cart.id_cart, cart.pro_medical_number, cart.pro_declared]);
  // Enregistrement automatique dès que le numéro est saisi ET la case cochée (et retrait si la case
  // est décochée) : le serveur a ainsi toujours la déclaration AVANT tout départ vers le paiement.
  useEffect(() => {
    if (!medNeeded || !cart.id_cart) return;
    const number = medNumber.trim();
    const complete = medChecked && number.length >= 3;
    if (complete ? medSaved === number : medSaved === null) return;
    const idCartNow = cart.id_cart;
    const timer = setTimeout(async () => {
      try {
        const r = await fetch('/api/checkout', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ action: 'pro-medical', id_cart: idCartNow, attested: complete ? 1 : 0, pro_number: number, locale, declaration_text: medAttestText }),
        });
        const d = await r.json().catch(() => ({}));
        if (!r.ok || !d.ok) throw new Error(String(d.error || r.status));
        setMedErr(null);
        setMedSaved(complete ? number : null);
      } catch {
        setMedErr(t('declError'));
      }
    }, 500);
    return () => clearTimeout(timer);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [medNeeded, cart.id_cart, medNumber, medChecked, medSaved, locale]);
  const medOk = medChecked && medSaved !== null && medSaved === medNumber.trim();
  const [profession, setProfession] = useState('');
  const [proNumber, setProNumber] = useState('');
  const [taxNumber, setTaxNumber] = useState('');
  const [declOpen, setDeclOpen] = useState(false); // pop-up de double validation
  const [declChecked, setDeclChecked] = useState(false);
  const [declBusy, setDeclBusy] = useState(false);
  const [declErr, setDeclErr] = useState<string | null>(null);
  const [declEdit, setDeclEdit] = useState(false);
  const declared = cart.pro_declared && !declEdit;

  const confirmDeclaration = async () => {
    if (!declChecked || !cart.id_cart) return;
    setDeclBusy(true);
    setDeclErr(null);
    try {
      const r = await fetch('/api/checkout', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          action: 'pro-declaration',
          id_cart: cart.id_cart,
          profession: profession.trim(),
          pro_number: proNumber.trim(),
          tax_number: taxNumber.trim(),
          double_validation: 1,
          locale,
          declaration_text: t('declText'),
        }),
      });
      const d = await r.json().catch(() => ({}));
      if (!r.ok || !d.ok) throw new Error(String(d.error || r.status));
      setDeclOpen(false);
      setDeclEdit(false);
      await refreshCart();
    } catch {
      setDeclErr(t('declError'));
    } finally {
      setDeclBusy(false);
    }
  };

  // Enregistre l'attestation pro (+ justificatif optionnel) sur le client, façon set-rpps.
  const submitProAttestation = async () => {
    try {
      await fetch('/api/customer', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'set-pro-attestation', attestation: 1, ...(proDoc ? { doc_name: proDoc.name, doc_data: proDoc.data } : {}) }),
      });
    } catch {
      /* ignore — la commande reste possible, vérif back-office */
    }
  };

  // Lit un fichier choisi en base64 (pour l'envoyer au bridge via JSON).
  const onProDocChange = (file: File | null) => {
    if (!file) { setProDoc(null); return; }
    const reader = new FileReader();
    reader.onload = () => setProDoc({ name: file.name, data: String(reader.result || '') });
    reader.readAsDataURL(file);
  };

  // Rapprochement INFORMATIF au registre (n'empêche jamais la commande : la validité
  // est confirmée en back-office). On affiche le praticien si trouvé.
  const verifyRppsField = async () => {
    const v = rpps.trim();
    setRppsInfo(null);
    setRppsSoftNote(false);
    if (!v) return;
    // Format invalide (ex. « 123 ») : message clair sous le champ, sans appel au bridge.
    if (!RPPS_RE.test(v)) {
      setRppsErr(t('rppsInvalid'));
      return;
    }
    setRppsChecking(true);
    try {
      const r = await fetch('/api/customer', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'set-rpps', rpps: v }),
      });
      const d = await r.json();
      if (d.ok) {
        setRppsErr(null);
        if (d.practitioner) setRppsInfo(d.practitioner);
        else setRppsSoftNote(true); // non trouvé au registre -> vérifié ensuite par l'équipe
      } else if (d.error === 'invalid_rpps' || d.detail?.error === 'invalid_rpps') {
        setRppsErr(t('rppsInvalid')); // refusé par le bridge (format RPPS/ADELI invalide)
      }
    } catch {
      /* silencieux */
    } finally {
      setRppsChecking(false);
    }
  };

  const [placing, setPlacing] = useState(false);
  const [orderErr, setOrderErr] = useState<string | null>(null);
  const [rppsErr, setRppsErr] = useState<string | null>(null);
  const [confirmation, setConfirmation] = useState<{ reference: string; id_order: number; total_paid: number; paid?: boolean; items?: EcItem[]; method?: string; instructions?: PayInstructions | null } | null>(null);
  // Paiement encaissé mais commande pas encore enregistrée (retour *_pending du prestataire).
  const [paidPending, setPaidPending] = useState(false);

  // Snapshot des lignes panier, à écrire AVANT toute redirection PSP : au retour, la page est
  // rechargée et le panier déjà converti -> sans ça le purchase GA4 partirait sans items.
  // Clé fixe (un seul checkout en vol) : on l'écrit à chaque départ et on la purge à chaque issue,
  // pour qu'un paiement abandonné ne laisse jamais ses items contaminer la commande suivante.
  const stashPendingItems = () => {
    try {
      const pending: EcItem[] = cart.products.map((l) => ({
        id: l.id_product,
        name: l.name,
        price: l.unit_price_incl_tax,
        quantity: l.quantity,
      }));
      localStorage.setItem('hfm_pending_items', JSON.stringify(pending));
    } catch {
      /* localStorage indisponible : le purchase partira sans items détaillés */
    }
  };
  const clearPendingItems = () => {
    try {
      localStorage.removeItem('hfm_pending_items');
    } catch {
      /* ignore */
    }
  };

  // GA4 purchase + conversion Google Ads à la confirmation. Dédup par référence (évite le
  // double-comptage sur un rafraîchissement de la page de retour paiement viva/paypal/amazon).
  useEffect(() => {
    if (!confirmation?.reference) return;
    const k = 'hfm_purchase_' + confirmation.reference;
    // localStorage peut lever (Safari « bloquer les cookies », politique d'entreprise, extension) :
    // on NE laisse JAMAIS la dédup faire échouer l'envoi. En cas d'indisponibilité on tire quand
    // même (une conversion en double vaut mieux qu'une conversion perdue — et Google dédoublonne
    // de toute façon sur transaction_id).
    let alreadySent = false;
    try {
      alreadySent = !!localStorage.getItem(k);
    } catch {
      /* stockage indisponible : on tire, quitte à doublonner (Google dédoublonne par transaction_id) */
    }
    if (alreadySent) return;

    trackPurchase({ reference: confirmation.reference, value: confirmation.total_paid, items: confirmation.items });
    // Conversion Google Ads en direct (parité ancien site, indépendant du conteneur GTM).
    // UNIQUEMENT si la commande est ENCAISSÉE : l'ancien module ne taguait que les commandes
    // `valid` -> un virement/chèque en attente de paiement n'a JAMAIS généré de conversion.
    // Sans ce garde, le Smart Bidding enchérit sur du CA qui peut ne jamais rentrer.
    // transaction_id = id_order numérique (parité stricte avec l'ancien module).
    if (confirmation.paid) {
      trackAdsConversion({ transactionId: confirmation.id_order, value: confirmation.total_paid });
    }

    // Marque APRÈS envoi : si l'écriture échoue, le tracking est déjà parti.
    try {
      localStorage.setItem(k, '1');
    } catch {
      /* ignore */
    }
  }, [confirmation]);

  // Code promo
  const [voucherCode, setVoucherCode] = useState('');
  const [voucherDiscount, setVoucherDiscount] = useState<number>(0);
  const [voucherMsg, setVoucherMsg] = useState<{ kind: 'ok' | 'err'; text: string } | null>(null);
  const [applyingVoucher, setApplyingVoucher] = useState(false);

  // Paiement CB (Viva Wallet) — affiché si le PSP est configuré côté serveur.
  const [cardConfigured, setCardConfigured] = useState(false);
  const [cardMode, setCardMode] = useState<string>('live');
  const [cardError, setCardError] = useState<string | null>(null);
  // PayPal — affiché si configuré côté serveur.
  const [paypalConfigured, setPaypalConfigured] = useState(false);
  // Amazon Pay — affiché si configuré côté serveur.
  const [amazonConfigured, setAmazonConfigured] = useState(false);

  const idCart = cart.id_cart;

  // Charge les adresses du client.
  const loadAddresses = useCallback(() => {
    fetch('/api/customer?action=addresses')
      .then((r) => (r.ok ? r.json() : { addresses: [] }))
      .then((d) => {
        const list: Address[] = d.addresses ?? [];
        setAddresses(list);
        if (!list.length) setShowAddrForm(true);
      })
      .catch(() => {});
  }, []);

  useEffect(() => {
    if (customer) loadAddresses();
  }, [customer, loadAddresses]);


  // Changement d'IDENTITÉ en cours de tunnel (e-mail invité modifié -> nouvelle fiche invitée) :
  // le bridge rattache le panier au nouveau client et remet son adresse à zéro, et les adresses de
  // l'ancienne fiche ne lui appartiennent plus. On repart donc d'une sélection vide, sinon le
  // bouton Commander resterait actif sur une adresse/un transporteur périmés (`cart_incomplete`,
  // voire débit CB sans commande).
  const prevCustomerId = useRef<number | null>(null);
  useEffect(() => {
    const id = customer?.id_customer ?? null;
    if (prevCustomerId.current !== null && id !== prevCustomerId.current) {
      setSelAddress(null);
      setSelCarrier(null);
      setCarriers([]);
      setAddresses([]);
    }
    prevCustomerId.current = id;
  }, [customer?.id_customer]);

  // Préremplit le statut "pro" si déjà validé pour ce compte OU cet email (anti-friction).
  useEffect(() => {
    if (!customer) return;
    let alive = true;
    fetch('/api/customer?action=me')
      .then((r) => (r.ok ? r.json() : null))
      .then((d) => {
        if (!alive) return;
        const c = d?.customer;
        if (!c) return;
        // Réinitialise selon le statut RÉEL du client courant (email actuel) — sinon le "déjà validé"
        // resterait collé après un changement d'email vers une adresse jamais validée.
        setRpps(c.rpps ? String(c.rpps) : '');
        setAttestation(!!c.pro_attestation);
        setRppsMode(c.rpps ? 'number' : c.pro_attestation ? 'pro' : 'number');
        setRppsValidated(!!c.rpps_validated);
        setEditPro(false);
      })
      .catch(() => {});
    return () => {
      alive = false;
    };
  }, [customer]);

  // Recharge les totaux (incl. transport) depuis le panier.
  const reloadTotals = useCallback(async () => {
    if (!idCart) return;
    try {
      // cart_token = preuve d'appartenance d'un panier INVITÉ (stocké par le store à côté de
      // l'id_cart) : sans lui, le bridge refuse la lecture du panier invité.
      const token = typeof window !== 'undefined' ? localStorage.getItem('cart_token') : null;
      const r = await fetch(
        `/api/cart?id_cart=${idCart}${token ? `&cart_token=${encodeURIComponent(token)}` : ''}`
      );
      const d = await r.json();
      if (d.totals) setTotals(d.totals as Totals);
    } catch {
      /* ignore */
    }
  }, [idCart]);

  useEffect(() => {
    reloadTotals();
  }, [reloadTotals]);

  // Modif quantité / suppression d'un produit depuis le récapitulatif. On rafraîchit les totaux
  // ET la liste des transporteurs (leurs tarifs dépendent du contenu du panier).
  const changeQty = async (id_product: number, quantity: number) => {
    if (quantity < 1) return;
    await updateLine(id_product, quantity);
    await Promise.all([reloadTotals(), loadCarriers()]);
  };
  const removeProduct = async (id_product: number) => {
    await removeLine(id_product);
    await Promise.all([reloadTotals(), loadCarriers()]);
  };

  // Config paiement : détecte si le PSP CB (Viva Wallet) est activé côté serveur.
  useEffect(() => {
    let alive = true;
    fetch('/api/payment')
      .then((r) => (r.ok ? r.json() : { configured: false }))
      .then((d) => {
        if (!alive) return;
        const vivaOk = !!d.configured;
        const ppOk = !!d.paypal?.configured;
        const azOk = !!d.amazon?.configured;
        setCardConfigured(vivaOk);
        setCardMode(d.mode || 'live');
        setPaypalConfigured(ppOk);
        setAmazonConfigured(azOk);
        // Sélection par défaut préférée : CB > PayPal > Amazon Pay > (virement/chèque), sans écraser un choix manuel.
        // Arrivée depuis le bouton Amazon Pay de la fiche produit (?pay=amazon) : Amazon Pay présélectionné.
        const wantsAmazon = azOk && new URLSearchParams(window.location.search).get('pay') === 'amazon';
        setPayment((cur) => (cur === PAYMENTS[0] ? (wantsAmazon ? AMAZON_PAYMENT : vivaOk ? VIVA_PAYMENT : ppOk ? PAYPAL_PAYMENT : azOk ? AMAZON_PAYMENT : cur) : cur));
      })
      .catch(() => {});
    return () => {
      alive = false;
    };
  }, []);

  // Amazon Pay : le bouton SDK redirige directement (sans passer par placeOrder). La commande
  // est créée au RETOUR serveur, qui lit le RPPS / l'attestation STOCKÉS → on les persiste ici.
  // (Le numéro RPPS est déjà enregistré au blur du champ ; ici on couvre l'attestation pro.)
  useEffect(() => {
    if (payment === AMAZON_PAYMENT && rppsNeeded && rppsMode === 'pro' && attestation) {
      submitProAttestation();
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [payment, attestation, rppsMode, rppsNeeded]);

  // Amazon Pay : le bouton SDK redirige SANS passer par placeOrder -> le snapshot des lignes n'y
  // serait jamais écrit, et le purchase du retour lirait un stash périmé laissé par un paiement
  // précédent (items d'une AUTRE commande). On le réécrit donc dès qu'Amazon est sélectionné.
  useEffect(() => {
    if (payment === AMAZON_PAYMENT && cart.products.length) {
      stashPendingItems();
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [payment, cart.products]);

  // Retour depuis Viva : /api/payment/return a vérifié + créé la commande, puis nous a
  // redirigés vers /{langue}/checkout avec le résultat en query (viva_paid / viva_failed).
  useEffect(() => {
    if (typeof window === 'undefined') return;
    const params = new URLSearchParams(window.location.search);
    const clean = () => window.history.replaceState({}, '', window.location.pathname);
    if (params.get('viva_failed')) {
      setOrderErr(t('paymentNotConfirmed'));
      clearPendingItems();
      clean();
      return;
    }
    if (params.get('viva_cancel')) {
      setOrderErr(t('paymentCancelled'));
      clearPendingItems();
      clean();
      return;
    }
    if (params.get('paypal_failed')) {
      setOrderErr(t('paymentNotConfirmed'));
      clearPendingItems();
      clean();
      return;
    }
    if (params.get('paypal_cancel')) {
      setOrderErr(t('paymentCancelled'));
      clearPendingItems();
      clean();
      return;
    }
    if (params.get('amazon_failed')) {
      setOrderErr(t('paymentNotConfirmed'));
      clearPendingItems();
      clean();
      return;
    }
    if (params.get('viva_pending') || params.get('paypal_pending') || params.get('amazon_pending')) {
      // Paiement ENCAISSÉ mais commande pas encore enregistrée (incident côté boutique, déjà alertée) :
      // écran « paiement bien reçu », sans bouton de paiement, pour que le client ne paie pas deux fois.
      clearPendingItems();
      setPaidPending(true);
      localStorage.removeItem('id_cart');
      refreshCart();
      window.scrollTo({ top: 0 });
      clean();
      return;
    }
    if (params.get('viva_paid') || params.get('paypal_paid') || params.get('amazon_paid')) {
      // Items GA4 stashés avant la redirection PSP (best effort).
      let items: EcItem[] | undefined;
      try {
        const raw = localStorage.getItem('hfm_pending_items');
        if (raw) items = JSON.parse(raw) as EcItem[];
      } catch {
        /* ignore */
      }
      clearPendingItems();
      setConfirmation({
        reference: params.get('ref') || '',
        id_order: Number(params.get('order') || 0),
        total_paid: Number(params.get('total') || 0),
        // Retour PSP `*_paid` = paiement réellement capté -> conversion Ads légitime.
        paid: true,
        items,
      });
      localStorage.removeItem('id_cart');
      refreshCart();
      window.scrollTo({ top: 0 });
      clean();
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  // Applique un code promo, puis rafraîchit le panier et les totaux.
  const applyVoucher = async () => {
    const code = voucherCode.trim();
    if (!idCart || !code || applyingVoucher) return;
    setApplyingVoucher(true);
    setVoucherMsg(null);
    try {
      // cart_token : preuve d'appartenance du panier invité — le code promo s'applique sans connexion.
      const cartToken = typeof window !== 'undefined' ? localStorage.getItem('cart_token') : null;
      const r = await fetch('/api/checkout', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'voucher', id_cart: idCart, code, ...(cartToken ? { cart_token: cartToken } : {}) }),
      });
      const d = await r.json();
      if (!r.ok || !d.ok) {
        const err = d.error || d.detail?.error || d.detail || 'invalid_voucher';
        setVoucherMsg({ kind: 'err', text: err === 'voucher_not_applicable' ? t('voucherNotApplicable') : t('voucherInvalid') });
        return;
      }
      const discount = Number(d.discount) || 0;
      setVoucherDiscount(discount);
      setVoucherMsg({ kind: 'ok', text: discount ? t('voucherDiscount', { amount: fmt(discount) }) : t('voucherApplied') });
      await refreshCart();
      await reloadTotals();
    } catch {
      setVoucherMsg({ kind: 'err', text: t('voucherInvalid') });
    } finally {
      setApplyingVoucher(false);
    }
  };

  // Code promo transmis par l'URL (?code=…, lien de relance panier) : pré-rempli puis appliqué
  // une seule fois dès que le panier existe ; le bridge refuse un code invalide.
  const urlCodeDone = useRef(false);
  useEffect(() => {
    if (urlCodeDone.current || !idCart || typeof window === 'undefined') return;
    const code = new URLSearchParams(window.location.search).get('code') ?? '';
    if (!/^[A-Za-z0-9-]{1,40}$/.test(code)) return;
    urlCodeDone.current = true;
    setVoucherCode(code);
    setPendingUrlCode(code);
  }, [idCart]);
  const [pendingUrlCode, setPendingUrlCode] = useState<string | null>(null);
  useEffect(() => {
    if (!pendingUrlCode || voucherCode !== pendingUrlCode) return;
    setPendingUrlCode(null);
    void applyVoucher();
    // applyVoucher lit voucherCode : on attend que l'état soit à jour avant de l'appeler.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [pendingUrlCode, voucherCode]);

  // Charge les transporteurs (après qu'une adresse soit posée sur le panier).
  const loadCarriers = useCallback(async () => {
    if (!idCart) return;
    setLoadingCarriers(true);
    try {
      const r = await fetch(`/api/checkout?action=shipping&id_cart=${idCart}`);
      const d = await r.json();
      setCarriers(d.carriers ?? []);
      setGlsSelected(d.gls_relay ?? null);
    } catch {
      setCarriers([]);
    } finally {
      setLoadingCarriers(false);
    }
  }, [idCart]);

  // Points relais GLS proches de l'adresse de livraison (ou du code postal / de la ville saisis).
  const searchGlsRelays = async (postcode = '', city = '') => {
    if (!idCart) return;
    setGlsLoading(true);
    setGlsErr(null);
    try {
      const qs = new URLSearchParams({ action: 'gls-relays', id_cart: String(idCart), ...(postcode ? { postcode, city } : {}) });
      const r = await fetch(`/api/checkout?${qs}`);
      const d = await r.json();
      setGlsRelays(d.relays ?? []);
      if (d.selected) setGlsSelected(d.selected);
      if (d.error === 'invalid_postcode') setGlsErr(t('glsRelayInvalidPostcode'));
      else if (d.error && d.error !== 'not_found') setGlsErr(t('glsRelayError'));
      else if (!(d.relays ?? []).length) setGlsErr(t('glsRelayNone'));
    } catch {
      setGlsRelays([]);
      setGlsErr(t('glsRelayError'));
    } finally {
      setGlsLoading(false);
    }
  };

  const chooseGlsRelay = async (relay: GlsRelay) => {
    if (!idCart) return;
    setGlsErr(null);
    try {
      const r = await fetch('/api/checkout', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'gls-relay', id_cart: idCart, relay_id: relay.id }),
      });
      const d = await r.json();
      if (!d.ok) throw new Error(d.error);
      setGlsSelected(d.relay ?? relay);
    } catch {
      setGlsErr(t('glsRelayError'));
    }
  };

  // DHL présélectionné par défaut (demande client) : « DHL Express » en priorité, sinon le premier
  // transporteur DHL proposé pour l'adresse. L'audit du 27/10 suggère le moins cher : décision HMD
  // en attente. Ne s'applique que tant qu'aucun transporteur n'est choisi : un choix manuel du
  // client n'est jamais écrasé.
  const defaultCarrier = (list: Carrier[]): Carrier | undefined => {
    const norm = (n: string) => n.trim().toLowerCase();
    return list.find((c) => norm(c.name) === 'dhl express') ?? list.find((c) => /\bdhl\b/i.test(c.name));
  };

  // Sélection d'une adresse -> set-address puis (re)chargement des transporteurs.
  const chooseAddress = async (id_address: number) => {
    if (!idCart) return;
    setSelAddress(id_address);
    setSelCarrier(null);
    setCarriers([]);
    try {
      await fetch('/api/checkout', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'set-address', id_cart: idCart, id_address_delivery: id_address }),
      });
      await loadCarriers();
      await reloadTotals();
      // Le pays de livraison change les produits autorisés (règles par pays) : panier rafraîchi.
      await refreshCart();
    } catch {
      /* ignore */
    }
  };

  // Sélection d'un transporteur -> set-carrier puis maj des totaux.
  const chooseCarrier = async (id_carrier: number) => {
    if (!idCart) return;
    setSelCarrier(id_carrier);
    try {
      const r = await fetch('/api/checkout', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'set-carrier', id_cart: idCart, id_carrier }),
      });
      await r.json();
      await reloadTotals();
      // Relais GLS : on propose tout de suite les points relais autour de l'adresse de livraison.
      if (carriers.find((c) => c.id_carrier === id_carrier)?.gls_relay) void searchGlsRelays();
    } catch {
      /* ignore */
    }
  };

  useEffect(() => {
    if (selCarrier || !selAddress || !carriers.length) return;
    const dhl = defaultCarrier(carriers);
    if (dhl) void chooseCarrier(dhl.id_carrier);
    // chooseCarrier/defaultCarrier sont recréés à chaque rendu : on ne réagit qu'aux données.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [carriers, selCarrier, selAddress]);

  const onAddressCreated = (list: Address[], id_address: number) => {
    setAddresses(list);
    setShowAddrForm(false);
    setEditAddr(null);
    chooseAddress(id_address);
  };

  // Suppression d'une adresse (soft-delete côté PrestaShop).
  const deleteAddress = async (id_address: number) => {
    try {
      const r = await fetch('/api/customer', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'delete-address', id_address }),
      });
      const d = await r.json();
      if (d.deleted) {
        setAddresses(d.addresses ?? []);
        if (selAddress === id_address) setSelAddress(null);
      }
    } catch {
      /* ignore */
    }
  };

  // Finalise la commande côté serveur (POST order) — partagé offline + Stripe.
  const finalizeOrder = async (paymentMethod: string) => {
    const trimmedRpps = rpps.trim();
    const pro = rppsNeeded && rppsMode === 'pro';
    if (pro) await submitProAttestation();
    const r = await fetch('/api/checkout', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ action: 'order', id_cart: idCart, locale, payment_method: paymentMethod, ...(pro ? { pro_attestation: 1 } : trimmedRpps ? { rpps: trimmedRpps } : {}) }),
    });
    const d = await r.json();
    if (!r.ok || !d.ok) {
      const err = d.detail?.error || d.detail || d.error || 'cart_incomplete';
      if (err === 'rpps_required') {
        setRppsErr(t('rppsRequiredError'));
        return false;
      }
      if (err === 'invalid_rpps') {
        setRppsErr(t('rppsInvalid'));
        return false;
      }
      setOrderErr(err);
      return false;
    }
    // Snapshot des lignes AVANT vidage du panier -> items GA4 du purchase (prix TTC, cohérent view_item).
    const purchaseItems: EcItem[] = cart.products.map((l) => ({
      id: l.id_product,
      name: l.name,
      price: l.unit_price_incl_tax,
      quantity: l.quantity,
    }));
    // `paid` vient du bridge (état « Paiement accepté » uniquement) : virement/chèque -> false,
    // donc pas de conversion Ads tant que l'argent n'est pas encaissé (parité ancien module).
    // `instructions` = coordonnées virement/chèque renvoyées par le bridge (null si encaissé) ;
    // `method` = le moyen retenu, pour choisir le bloc à afficher sur l'écran de confirmation.
    setConfirmation({ reference: d.reference, id_order: d.id_order, total_paid: d.total_paid, paid: !!d.paid, items: purchaseItems, method: paymentMethod, instructions: (d.payment_instructions as PayInstructions) ?? null });
    // Chemin offline : pas de redirection, les items viennent directement d'ici. On purge quand
    // même le stash (posé au début de placeOrder) pour ne rien laisser traîner.
    clearPendingItems();
    localStorage.removeItem('id_cart');
    await refreshCart();
    window.scrollTo({ top: 0 });
    return true;
  };

  const placeOrder = async () => {
    if (!idCart || !selAddress || !selCarrier) return;
    if (rppsNeeded && !rppsSatisfied) {
      setRppsErr(t(rppsMode === 'pro' ? 'attestationRequired' : 'rppsInvalid'));
      if (rppsMode === 'number') document.getElementById('rpps')?.focus();
      return;
    }
    // Numéro saisi mais mal formé (même facultatif) : on le signale au lieu de l'envoyer.
    if ((!rppsNeeded || rppsMode === 'number') && rpps.trim() && !rppsValid) {
      setRppsErr(t('rppsInvalid'));
      document.getElementById('rpps')?.focus();
      return;
    }
    setPlacing(true);
    setOrderErr(null);
    setRppsErr(null);
    setCardError(null);
    try {
      // Snapshot des lignes AVANT toute redirection PSP -> items GA4 relus au retour.
      stashPendingItems();
      // Chemin carte bancaire (Viva Wallet) : on crée l'order puis on REDIRIGE vers Smart Checkout.
      if (cardConfigured && payment === VIVA_PAYMENT) {
        // La commande Viva est créée plus tard côté serveur (/api/payment/return), qui lit
        // le RPPS / l'attestation STOCKÉS : on les enregistre donc AVANT de rediriger.
        if (rppsNeeded && rppsMode === 'pro') {
          await submitProAttestation();
        } else {
          const trimmedRpps = rpps.trim();
          if (trimmedRpps) {
            try {
              await fetch('/api/customer', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'set-rpps', rpps: trimmedRpps }),
              });
            } catch {
              /* ignore — la validation finale a lieu côté serveur au retour */
            }
          }
        }
        const pr = await fetch('/api/payment', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ id_cart: idCart, locale }),
        });
        const pay = await pr.json();
        if (pay.error === 'cart_blocked') {
          await refreshCart();
          return;
        }
        if (pay.error === 'pro_medical_required') {
          setOrderErr('pro_medical_required');
          return;
        }
        if (!pr.ok || !pay.checkout_url) {
          setCardError(t('cardUnavailable'));
          return;
        }
        window.location.href = pay.checkout_url;
        return;
      }

      // Chemin PayPal : on stocke le RPPS / l'attestation (relus côté serveur au retour) puis on redirige.
      if (paypalConfigured && payment === PAYPAL_PAYMENT) {
        if (rppsNeeded && rppsMode === 'pro') {
          await submitProAttestation();
        } else {
          const trimmedRpps = rpps.trim();
          if (trimmedRpps) {
            try {
              await fetch('/api/customer', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'set-rpps', rpps: trimmedRpps }),
              });
            } catch {
              /* ignore — validation finale côté serveur au retour */
            }
          }
        }
        const pr = await fetch('/api/payment/paypal', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ id_cart: idCart, locale }),
        });
        const pay = await pr.json();
        if (pay.error === 'cart_blocked') {
          await refreshCart();
          return;
        }
        if (pay.error === 'pro_medical_required') {
          setOrderErr('pro_medical_required');
          return;
        }
        if (!pr.ok || !pay.checkout_url) {
          setOrderErr(t('cardUnavailable'));
          return;
        }
        window.location.href = pay.checkout_url;
        return;
      }

      // Chemin offline (Virement / Chèque) — commande immédiate "en préparation".
      await finalizeOrder(payment);
    } catch {
      setOrderErr('network_error');
    } finally {
      setPlacing(false);
    }
  };

  // ---------- États bloquants ----------
  // Identité invité — créée DANS le tunnel (étape 1), sans page-portail bloquante.
  const submitGuest = async (e: React.FormEvent) => {
    e.preventDefault();
    setGuestErr(null);
    // Validation par champ : message sous le champ concerné, focus sur le premier en erreur.
    const errs: { first?: string; last?: string; email?: string } = {};
    if (!guestFirst.trim()) errs.first = t('fieldRequired');
    if (!guestLast.trim()) errs.last = t('fieldRequired');
    if (!guestEmail.trim()) errs.email = t('fieldRequired');
    else if (!EMAIL_RE.test(guestEmail.trim())) errs.email = t('guestInvalidEmail');
    const focusFirst = (e: typeof errs) => {
      const first = e.first ? 'guest-first' : e.last ? 'guest-last' : e.email ? 'guest-email' : null;
      if (first) requestAnimationFrame(() => document.getElementById(first)?.focus());
    };
    setGuestFieldErr(errs);
    if (errs.first || errs.last || errs.email) {
      focusFirst(errs);
      return;
    }
    setGuestBusy(true);
    const res = await guestCheckout({ email: guestEmail.trim(), firstname: guestFirst.trim(), lastname: guestLast.trim() });
    setGuestBusy(false);
    if (!res.ok) {
      // Erreurs du bridge rattachées au champ quand c'est possible, sinon message général.
      const fe: typeof errs =
        res.error === 'email_already_exists' ? { email: t('guestEmailExists') }
        : res.error === 'invalid_email' ? { email: t('guestInvalidEmail') }
        : res.error === 'invalid_name' ? { first: t('guestInvalidName') }
        : {};
      if (fe.first || fe.email) {
        setGuestFieldErr(fe);
        focusFirst(fe);
      } else {
        setGuestErr(res.error === 'rate_limited' ? tc('rateLimited') : tc('networkError'));
      }
    } else {
      setEnteredAsGuest(true);
      setEditIdentity(false);
    }
  };
  const gInput: React.CSSProperties = { height: '46px', padding: '0 14px', border: '1px solid #E2DECF', borderRadius: '6px', fontFamily: "'Hanken Grotesk',sans-serif", fontSize: '14px', outline: 'none', background: '#fff', width: '100%', boxSizing: 'border-box', color: '#34352F' };

  if (!authReady) {
    return <main className="hfm-wrap" style={{ maxWidth: '620px', margin: '0 auto', padding: '90px 28px', textAlign: 'center', color: '#8A8170' }}>{t('loading')}</main>;
  }


  if (paidPending) {
    return (
      <main data-screen-label="Paiement reçu" className="hfm-wrap" style={{ maxWidth: '620px', margin: '0 auto', padding: '90px 28px', textAlign: 'center' }}>
        <div style={{ width: '72px', height: '72px', borderRadius: '50%', background: '#3F7256', color: '#fff', fontSize: '34px', display: 'flex', alignItems: 'center', justifyContent: 'center', margin: '0 auto' }}>✓</div>
        <h1 style={{ fontFamily: "'Spectral',serif", fontWeight: 400, fontSize: 'clamp(25px,3.6vw,34px)', color: '#2B2B2B', margin: '26px 0 0' }}>{t('paidPendingTitle')}</h1>
        <p style={{ fontSize: '15px', lineHeight: 1.6, color: '#55606F', margin: '14px 0 0' }}>{t('paidPendingBody')}</p>
      </main>
    );
  }

  if (confirmation) {
    // Encart « où régler » : affiché seulement pour un paiement hors-ligne (virement / chèque)
    // dont les coordonnées ont été renvoyées par le bridge (commande en attente de règlement).
    const inst = confirmation.instructions;
    const isWire = confirmation.method === 'Virement bancaire';
    const isCheque = confirmation.method === 'Chèque';
    const showPayInfo = !!inst && (isWire || isCheque);
    // Découpe une valeur multi-lignes (IBAN/BIC, adresse) en lignes propres.
    const multiline = (s: string) => s.split('\n').map((l) => l.trim()).filter(Boolean);
    const payLabel: React.CSSProperties = { fontSize: '11px', fontWeight: 700, letterSpacing: '.03em', textTransform: 'uppercase', color: '#8A8170', margin: '0 0 3px' };
    const payValue: React.CSSProperties = { fontSize: '14.5px', color: '#2B2B2B', lineHeight: 1.5, fontWeight: 600 };
    return (
      <main data-screen-label="Confirmation" className="hfm-wrap" style={{ maxWidth: '620px', margin: '0 auto', padding: '90px 28px', textAlign: 'center' }}>
        <div style={{ width: '72px', height: '72px', borderRadius: '50%', background: '#3F7256', color: '#fff', fontSize: '34px', display: 'flex', alignItems: 'center', justifyContent: 'center', margin: '0 auto' }}>✓</div>
        <h1 style={{ fontFamily: "'Spectral',serif", fontWeight: 400, fontSize: 'clamp(25px,3.6vw,34px)', color: '#2B2B2B', margin: '26px 0 0' }}>{t('confirmedTitle', { reference: confirmation.reference })}</h1>
        <p style={{ fontSize: '15px', color: '#55606F', margin: '14px 0 0' }}>{t.rich('confirmedBody', { id: confirmation.id_order, reference: confirmation.reference, amount: fmt(confirmation.total_paid), b: (c) => <b style={{ color: '#434343' }}>{c}</b> })}</p>
        {showPayInfo && inst ? (
          <div style={{ textAlign: 'left', background: '#FAFAF7', border: '1px solid #E2DECF', borderRadius: '10px', padding: '20px 22px', margin: '26px 0 0' }}>
            <div style={{ display: 'flex', alignItems: 'center', gap: '10px', marginBottom: '16px' }}>
              {isCheque ? ChequeIcon : BankIcon}
              <span style={{ fontFamily: "'Spectral',serif", fontSize: '17px', color: '#2B2B2B' }}>{isCheque ? t('payChequeTitle') : t('payWireTitle')}</span>
            </div>
            <div style={{ marginBottom: '13px' }}>
              <div style={payLabel}>{t('payAmountLabel')}</div>
              <div style={{ ...payValue, fontFamily: "'Hanken Grotesk',sans-serif", fontSize: '18px', fontWeight: 700, color: '#434343' }}>{fmt(confirmation.total_paid)} €</div>
            </div>
            {isWire ? (
              <>
                <div style={{ marginBottom: '13px' }}><div style={payLabel}>{t('payOwnerLabel')}</div><div style={payValue}>{inst.wire.owner}</div></div>
                <div style={{ marginBottom: '13px' }}><div style={payLabel}>{t('payDetailsLabel')}</div><div style={payValue}>{multiline(inst.wire.details).map((l, i) => <div key={i}>{l}</div>)}</div></div>
                <div style={{ marginBottom: '13px' }}><div style={payLabel}>{t('payBankLabel')}</div><div style={payValue}>{multiline(inst.wire.address).map((l, i) => <div key={i}>{l}</div>)}</div></div>
              </>
            ) : (
              <>
                <div style={{ marginBottom: '13px' }}><div style={payLabel}>{t('payChequeOrderLabel')}</div><div style={payValue}>{inst.cheque.payee.trim()}</div></div>
                <div style={{ marginBottom: '13px' }}><div style={payLabel}>{t('payChequeAddressLabel')}</div><div style={payValue}>{multiline(inst.cheque.address).map((l, i) => <div key={i}>{l}</div>)}</div></div>
              </>
            )}
            <div style={{ marginTop: '4px', padding: '11px 13px', background: 'rgba(140,198,63,0.08)', border: '1px solid rgba(155,209,89,.5)', borderRadius: '7px', fontSize: '12.5px', lineHeight: 1.55, color: '#4B6A1E' }}>
              {t.rich(isCheque ? 'payChequeReference' : 'payWireReference', { reference: confirmation.reference, b: (c) => <b>{c}</b> })}
            </div>
            {isWire && inst.wire.reservation_days > 0 ? (
              <div style={{ marginTop: '10px', fontSize: '12px', color: '#8A8170', lineHeight: 1.5 }}>{t('payReservation', { days: inst.wire.reservation_days })}</div>
            ) : null}
          </div>
        ) : null}
        <div style={{ display: 'flex', gap: '12px', justifyContent: 'center', marginTop: '30px' }}>
          <button onClick={() => router.push('/catalogue')} style={{ fontFamily: "'Hanken Grotesk',sans-serif", fontSize: '14px', fontWeight: 600, color: '#fff', background: 'linear-gradient(135deg,rgba(150,206,75,.95),rgba(116,176,51,.92))', border: '1px solid rgba(255,255,255,.42)', boxShadow: '0 12px 26px -10px rgba(116,176,51,.55)', borderRadius: '999px', padding: '14px 26px', cursor: 'pointer' }}>{t('continueShopping')}</button>
          <button onClick={() => router.push('/')} style={{ fontFamily: "'Hanken Grotesk',sans-serif", fontSize: '14px', fontWeight: 600, color: '#5E8E1F', background: 'rgba(140,198,63,0.08)', border: '1px solid rgba(155,209,89,.7)', borderRadius: '999px', padding: '14px 26px', cursor: 'pointer' }}>{tc('home')}</button>
        </div>
      </main>
    );
  }

  // (Plus de page-portail invité : l'identité invité est collectée DANS le tunnel, en étape 1.)

  if (!cart.products.length) {
    return (
      <main data-screen-label="Commande" className="hfm-wrap" style={{ maxWidth: '620px', margin: '0 auto', padding: '90px 28px', textAlign: 'center' }}>
        <h1 style={{ fontFamily: "'Spectral',serif", fontWeight: 400, fontSize: 'clamp(24px,3.4vw,32px)', color: '#2B2B2B', margin: 0 }}>{t('emptyTitle')}</h1>
        <p style={{ fontSize: '15px', color: '#55606F', margin: '14px 0 28px' }}>{t('emptyLead')}</p>
        <Link href="/catalogue" style={{ display: 'inline-block', fontFamily: "'Hanken Grotesk',sans-serif", fontSize: '15px', fontWeight: 600, color: '#fff', background: 'linear-gradient(135deg,rgba(150,206,75,.95),rgba(116,176,51,.92))', border: '1px solid rgba(255,255,255,.42)', boxShadow: '0 12px 26px -10px rgba(116,176,51,.55)', borderRadius: '999px', padding: '15px 30px', cursor: 'pointer' }}>{tc('seeCatalogue')}</Link>
      </main>
    );
  }

  // Totaux affichés : transport + TTC global dès qu'un transporteur est choisi.
  const subtotalHT = totals?.products_excl_tax ?? cart.total_excl_tax;
  const shipping = selCarrier ? (totals?.shipping_incl_tax ?? 0) : null;
  const grandTTC = selCarrier ? (totals?.total_incl_tax ?? cart.total_incl_tax) : (totals?.products_incl_tax ?? cart.total_incl_tax);
  // Remise : préfère le total réel du panier, sinon le retour de l'API voucher.
  const discount = (totals?.total_discounts ?? 0) || voucherDiscount;
  // Récap tout en HT + TVA détaillée. Avant le choix du transporteur, la livraison n'est pas comptée :
  // on ventile alors la TVA des seuls produits.
  const shippingHT = selCarrier ? (totals?.shipping_excl_tax ?? null) : null;
  const fmtRate = (r: number) => new Intl.NumberFormat(locale, { maximumFractionDigits: 1 }).format(r);
  const taxRows: { rate: number | null; base: number | null; amount: number }[] = (() => {
    const totalTax = selCarrier
      ? (totals?.tax_total ?? Math.max(0, grandTTC - (totals?.total_excl_tax ?? grandTTC)))
      : Math.max(0, (totals?.products_incl_tax ?? 0) - (totals?.products_excl_tax ?? 0));
    const lines = (totals?.tax_lines ?? []).filter((l) => l.base > 0);
    const linesSum = lines.reduce((a, l) => a + l.amount, 0);
    // Ventilation fiable seulement avec transporteur choisi, sans remise, et si la somme colle au total.
    if (selCarrier && lines.length && !(discount > 0) && Math.abs(linesSum - totalTax) < 0.02) {
      return lines.map((l) => ({ rate: l.rate, base: l.base, amount: l.amount }));
    }
    if (!selCarrier && lines.length === 1 && !(discount > 0)) {
      return [{ rate: lines[0].rate, base: totals?.products_excl_tax ?? null, amount: totalTax }];
    }
    return [{ rate: null, base: null, amount: totalTax }];
  })();
  const taxExempt = !!totals && taxRows.every((l) => l.amount === 0) && subtotalHT > 0;
  // B1 : mention « Exonération de TVA appliquée » UNIQUEMENT si une adresse de livraison hors de
  // France est choisie ET (n° de TVA validé OU pays hors UE). Sans adresse : aucune mention.
  const selAddr = addresses.find((a) => a.id_address === selAddress) ?? null;
  const selIso = selAddr ? countryIso[selAddr.id_country] ?? '' : '';
  const showVatExempt =
    taxExempt && !!selAddr && !!selIso && !FR_VAT_TERRITORY.has(selIso) && (!!selAddr.vat_valid || !EU_ISO.has(selIso));
  // Total HT affiché = total TTC − TVA affichée (cohérent ligne à ligne avec le récapitulatif).
  const taxSum = taxRows.reduce((a, l) => a + l.amount, 0);
  const grandHT = Math.max(0, grandTTC - taxSum);
  const shippingTTC = shipping;
  const itemCount = cart.products.reduce((a, l) => a + l.quantity, 0);
  // Produits interdits dans le pays de livraison (règles par pays) : commande impossible.
  const blockedItems = cart.blocked_products ?? [];
  // Retirés de la vente depuis leur ajout au panier / interdits dans le pays de livraison.
  const offSaleItems = blockedItems.filter((b) => b.reason === 'off_sale');
  const countryBlockedItems = blockedItems.filter((b) => b.reason !== 'off_sale');
  // Exigence « pro » remplie pour le pays de livraison (RPPS, déclaration confirmée, pas d'interdiction).
  const proOk = (!rppsNeeded || rppsSatisfied) && (!declNeeded || declared) && (!medNeeded || medOk) && !proForbidden;
  // Relais GLS : un point relais doit être choisi.
  const glsNeeded = !!carriers.find((c) => c.id_carrier === selCarrier)?.gls_relay;
  const glsOk = !glsNeeded || !!glsSelected;
  const canOrder = !!selAddress && !!selCarrier && !!payment && !placing && proOk && glsOk && acceptedTerms && !blockedItems.length;

  // Montant « HT en gros + soit X € TTC dessous » (règle M2), aligné à droite.
  const htTtc = (ht: number, ttc: number, strong = true) => (
    <span style={{ textAlign: 'right', flex: 'none' }}>
      <span style={{ color: '#1B2433', fontWeight: strong ? 600 : 500, whiteSpace: 'nowrap' }}>{fmt(ht)} € {t('excl')}</span>
      <span style={ttcLine}>{tc('inclTaxShort', { amount: fmt(ttc) })}</span>
    </span>
  );
  const rowStyle: React.CSSProperties = { display: 'flex', justifyContent: 'space-between', alignItems: 'flex-start', gap: '12px', fontSize: '13px', color: '#55606F', marginTop: '6px' };
  const TotalsRows = (
    <>
      <div style={{ ...rowStyle, marginTop: 0 }}><span>{t('subtotalExcl')}</span>{htTtc(subtotalHT, totals?.products_incl_tax ?? cart.total_incl_tax)}</div>
      {discount > 0 ? <div style={{ ...rowStyle, color: '#3F7256' }}><span>{t('discount')}</span><span style={{ fontWeight: 600, whiteSpace: 'nowrap' }}>−{fmt(totals?.discounts_excl_tax ?? discount)} €{totals?.discounts_excl_tax != null ? ` ${t('excl')}` : ''}</span></div> : null}
      <div style={rowStyle}>
        <span>{t('shipping')}</span>
        {shippingTTC === null ? (
          <span style={{ color: '#8A8170', fontWeight: 600 }}>{t('shippingToCalculate')}</span>
        ) : shippingTTC ? (
          htTtc(shippingHT ?? shippingTTC, shippingTTC)
        ) : (
          <span style={{ color: '#3F7256', fontWeight: 600 }}>{t('shippingFree')}</span>
        )}
      </div>
      <div style={rowStyle}><span style={{ fontWeight: 600, color: '#34352F' }}>{t('totalExcl')}</span><span style={{ color: '#1B2433', fontWeight: 700, whiteSpace: 'nowrap' }}>{fmt(grandHT)} € {t('excl')}</span></div>
      {/* Détail de la TVA (demande client) : par taux tant qu'aucune remise ne fausse la ventilation,
          sinon TVA globale exacte. */}
      {taxRows.map((l, i) => (
        <div key={i} style={rowStyle}>
          <span>{l.rate === null ? t('vat') : t('vatRate', { rate: fmtRate(l.rate) })}{l.base !== null ? <span style={{ color: '#9A9A9A' }}> · {t('vatBase', { base: fmt(l.base) })}</span> : null}</span>
          <span style={{ color: '#1B2433', fontWeight: 600, whiteSpace: 'nowrap' }}>{fmt(l.amount)} €</span>
        </div>
      ))}
      {showVatExempt ? <div style={{ fontSize: '11.5px', color: '#3F7256', marginTop: '4px' }}>{t('vatExempt')}</div> : null}
      <div style={{ display: 'flex', justifyContent: 'space-between', gap: '12px', fontSize: '17px', marginTop: '12px', paddingTop: '12px', borderTop: '1px solid #E7E3DA' }}><span style={{ fontWeight: 600, color: '#2B2B2B' }}>{t('totalIncl')}</span><span style={{ fontFamily: "'Hanken Grotesk',sans-serif", fontWeight: 700, color: '#434343', whiteSpace: 'nowrap' }}>{fmt(grandTTC)} €</span></div>
    </>
  );

  const ShieldBadge = (
    <span style={{ ...stepBadge(0, true), background: '#434343' }} aria-hidden="true">
      <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="#fff" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d="M12 2l8 4v6c0 5-3.5 8.5-8 10-4.5-1.5-8-5-8-10V6z" /></svg>
    </span>
  );
  const proList = (
    <ul style={{ margin: '8px 0 0', paddingLeft: '18px', fontSize: '12.5px', lineHeight: 1.6, color: '#34352F' }}>
      {proProducts.map((p) => <li key={p.id_product}>{p.name}{p.quantity > 1 ? ` ×${p.quantity}` : ''}</li>)}
    </ul>
  );
  const ProForbiddenBlock = (
    <div role="alert" style={{ padding: '12px 14px', background: 'rgba(180,35,24,.06)', border: '1px solid rgba(180,35,24,.25)', borderRadius: '7px', fontSize: '12.5px', color: MISSING_RED, lineHeight: 1.5 }}>
      <b>{t('proForbidden')}</b>
      {proList}
    </div>
  );
  const proInput: React.CSSProperties = { width: '100%', boxSizing: 'border-box', height: '44px', padding: '0 12px', fontFamily: "'Hanken Grotesk',sans-serif", fontSize: '13.5px', color: '#34352F', background: '#fff', border: '1px solid #E2DECF', borderRadius: '6px', outline: 'none' };
  const proLabel: React.CSSProperties = { display: 'block', fontSize: '11px', fontWeight: 700, letterSpacing: '.04em', textTransform: 'uppercase', color: '#6E7585', marginBottom: '6px' };
  const DeclarationBlock = declared ? (
    <div style={{ display: 'flex', gap: '10px', alignItems: 'flex-start', padding: '12px 14px', background: 'rgba(63,114,86,.08)', border: '1px solid rgba(63,114,86,.25)', borderRadius: '7px' }}>
      <span style={{ color: '#3F7256', fontSize: '14px', lineHeight: 1.3, flex: 'none' }} aria-hidden="true">✓</span>
      <span style={{ flex: 1, fontSize: '12.5px', lineHeight: 1.5, color: '#34352F' }}>
        {t('declDone')}
        <button type="button" onClick={() => { setDeclEdit(true); setDeclChecked(false); }} style={{ marginLeft: '8px', background: 'none', border: 'none', padding: 0, color: '#5E8E1F', fontSize: '12.5px', fontWeight: 600, cursor: 'pointer', textDecoration: 'underline' }}>{t('rppsModify')}</button>
      </span>
    </div>
  ) : (
    <>
      <div style={{ padding: '12px 14px', background: 'rgba(196,160,46,.10)', border: '1px solid rgba(196,160,46,.35)', borderRadius: '7px' }}>
        <b style={{ fontSize: '12.5px', color: '#34352F' }}>{t('declIntro')}</b>
        {proList}
      </div>
      <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit,minmax(170px,1fr))', gap: '12px', marginTop: '14px' }}>
        <label><span style={proLabel}>{t('declProfession')}</span><input value={profession} maxLength={128} onChange={(e) => setProfession(e.target.value)} style={proInput} /></label>
        <label><span style={proLabel}>{t('declProNumber')}</span><input value={proNumber} maxLength={64} onChange={(e) => setProNumber(e.target.value)} style={proInput} /></label>
        <label><span style={proLabel}>{t('declTaxNumber')}</span><input value={taxNumber} maxLength={64} onChange={(e) => setTaxNumber(e.target.value)} style={proInput} /></label>
      </div>
      <button type="button" onClick={() => { setDeclChecked(false); setDeclErr(null); setDeclOpen(true); }} style={{ marginTop: '14px', height: '44px', padding: '0 22px', borderRadius: '999px', color: '#fff', background: 'linear-gradient(135deg,rgba(150,206,75,.95),rgba(116,176,51,.92))', border: '1px solid rgba(255,255,255,.42)', fontFamily: "'Hanken Grotesk',sans-serif", fontSize: '14px', fontWeight: 600, cursor: 'pointer' }}>{t('declContinue')}</button>
    </>
  );
  const MedicalBlock = (
    <>
      <div style={{ padding: '12px 14px', background: 'rgba(196,160,46,.10)', border: '1px solid rgba(196,160,46,.35)', borderRadius: '7px' }}>
        <b style={{ fontSize: '12.5px', color: '#34352F' }}>{t('medIntro')}</b>
        {proList}
      </div>
      <label style={{ display: 'block', marginTop: '14px', maxWidth: '380px' }}>
        <span style={proLabel}>{t('medNumberLabel')}<span style={{ color: '#A8503A' }}> *</span></span>
        <input
          id="med-number"
          value={medNumber}
          maxLength={64}
          autoComplete="off"
          aria-required="true"
          onChange={(e) => { setMedNumber(e.target.value); if (medErr) setMedErr(null); }}
          style={proInput}
        />
      </label>
      <div style={{ fontSize: '12px', color: '#6E7585', marginTop: '6px', lineHeight: 1.5 }}>{t('medNumberHelp')}</div>
      <label style={{ display: 'flex', gap: '10px', alignItems: 'flex-start', marginTop: '14px', cursor: 'pointer' }}>
        <input type="checkbox" checked={medChecked} onChange={(e) => { setMedChecked(e.target.checked); if (medErr) setMedErr(null); }} style={{ marginTop: '2px', width: '16px', height: '16px', flex: 'none', accentColor: '#5E8E1F' }} />
        <span style={{ fontSize: '12.5px', lineHeight: 1.55, color: '#34352F' }}>{medAttestText}<span style={{ color: '#A8503A' }}> *</span></span>
      </label>
      {medErr ? (
        <div role="alert" style={{ fontSize: '12px', color: MISSING_RED, marginTop: '10px' }}>{medErr}</div>
      ) : medOk ? (
        <div style={{ fontSize: '12px', color: '#3F7256', marginTop: '10px', fontWeight: 600 }}>✓ {t('medSaved')}</div>
      ) : null}
    </>
  );
  const DeclarationModal = declOpen ? (
    <div role="dialog" aria-modal="true" aria-labelledby="decl-title" onClick={() => !declBusy && setDeclOpen(false)} style={{ position: 'fixed', inset: 0, zIndex: 1000, background: 'rgba(27,36,51,.45)', display: 'flex', alignItems: 'center', justifyContent: 'center', padding: '16px' }}>
      <div onClick={(e) => e.stopPropagation()} style={{ background: '#fff', borderRadius: '10px', maxWidth: '520px', width: '100%', maxHeight: '90vh', overflowY: 'auto', padding: '24px', boxShadow: '0 24px 60px -20px rgba(0,0,0,.35)' }}>
        <div id="decl-title" style={{ display: 'flex', alignItems: 'center', gap: '10px', fontSize: '16px', fontWeight: 700, color: '#1B2433' }}>{ShieldBadge}{t('declModalTitle')}</div>
        {proList}
        <label style={{ display: 'flex', gap: '10px', alignItems: 'flex-start', marginTop: '16px', cursor: 'pointer' }}>
          <input type="checkbox" checked={declChecked} onChange={(e) => setDeclChecked(e.target.checked)} style={{ marginTop: '2px', width: '16px', height: '16px', flex: 'none', accentColor: '#5E8E1F' }} />
          <span style={{ fontSize: '12.5px', lineHeight: 1.55, color: '#34352F' }}>{t('declText')}</span>
        </label>
        {declErr ? <div style={{ fontSize: '12px', color: MISSING_RED, marginTop: '10px' }}>{declErr}</div> : null}
        <div style={{ display: 'flex', justifyContent: 'flex-end', gap: '10px', marginTop: '20px', flexWrap: 'wrap' }}>
          <button type="button" onClick={() => setDeclOpen(false)} disabled={declBusy} style={{ height: '42px', padding: '0 18px', borderRadius: '999px', background: '#fff', border: '1px solid #E2DECF', color: '#34352F', fontSize: '13px', fontWeight: 600, cursor: 'pointer' }}>{t('rppsModify')}</button>
          <button type="button" onClick={confirmDeclaration} disabled={!declChecked || declBusy} style={{ height: '42px', padding: '0 20px', borderRadius: '999px', color: '#fff', background: 'linear-gradient(135deg,rgba(150,206,75,.95),rgba(116,176,51,.92))', border: '1px solid rgba(255,255,255,.42)', fontSize: '13px', fontWeight: 600, cursor: !declChecked || declBusy ? 'not-allowed' : 'pointer', opacity: !declChecked || declBusy ? 0.5 : 1 }}>{declBusy ? '…' : t('declConfirm')}</button>
        </div>
      </div>
    </div>
  ) : null;
  // Message bloquant « pro » du récapitulatif (le premier qui s'applique).
  const proNotice = proForbidden ? t('proForbidden') : rppsNeeded && !rppsSatisfied ? t('rppsRequiredNotice') : declNeeded && !declared ? t('declRequired') : medNeeded && !medOk ? t('medRequired') : null;

  // Choix du point relais GLS (sous le transporteur « Relais GLS » sélectionné).
  const GlsRelayPicker = (
    <div style={{ background: '#FAFAF7', border: '1px solid #E2DECF', borderRadius: '7px', padding: '14px 16px' }}>
      <div style={{ fontSize: '12.5px', fontWeight: 700, color: '#34352F', marginBottom: '10px' }}>{t('glsRelayTitle')}</div>
      {glsSelected ? (
        <div style={{ display: 'flex', gap: '10px', alignItems: 'flex-start', padding: '10px 12px', marginBottom: '12px', background: 'rgba(63,114,86,.08)', border: '1px solid rgba(63,114,86,.25)', borderRadius: '7px', fontSize: '12.5px', color: '#34352F', lineHeight: 1.45 }}>
          <span style={{ color: '#3F7256', flex: 'none' }} aria-hidden="true">✓</span>
          <span><b>{glsSelected.name}</b><br />{glsSelected.street}, {glsSelected.postcode} {glsSelected.city}</span>
        </div>
      ) : (
        <div style={{ fontSize: '12px', color: MISSING_RED, fontWeight: 600, marginBottom: '10px' }}>{t('glsRelayRequired')}</div>
      )}
      <form onSubmit={(e) => { e.preventDefault(); void searchGlsRelays(glsPostcode.trim(), glsCity.trim()); }} style={{ display: 'flex', gap: '8px', flexWrap: 'wrap', alignItems: 'flex-end', marginBottom: '10px' }}>
        <div style={{ flex: '1 1 110px', minWidth: 0 }}>
          <label htmlFor="gls-postcode" style={fieldLabel}>{t('glsRelayPostcode')}</label>
          <input id="gls-postcode" value={glsPostcode} onChange={(e) => setGlsPostcode(e.target.value)} autoComplete="postal-code" style={{ width: '100%', boxSizing: 'border-box', height: '38px', padding: '0 10px', fontSize: '13px', border: '1px solid #E2DECF', borderRadius: '6px', background: '#fff' }} />
        </div>
        <div style={{ flex: '2 1 150px', minWidth: 0 }}>
          <label htmlFor="gls-city" style={fieldLabel}>{t('glsRelayCity')}</label>
          <input id="gls-city" value={glsCity} onChange={(e) => setGlsCity(e.target.value)} autoComplete="address-level2" style={{ width: '100%', boxSizing: 'border-box', height: '38px', padding: '0 10px', fontSize: '13px', border: '1px solid #E2DECF', borderRadius: '6px', background: '#fff' }} />
        </div>
        <button type="submit" disabled={glsLoading || !glsPostcode.trim()} style={{ height: '38px', padding: '0 14px', borderRadius: '6px', background: 'rgba(140,198,63,0.1)', border: '1px solid rgba(155,209,89,.7)', color: '#5E8E1F', fontSize: '13px', fontWeight: 600, cursor: glsLoading || !glsPostcode.trim() ? 'not-allowed' : 'pointer', opacity: glsLoading || !glsPostcode.trim() ? 0.5 : 1 }}>{t('glsRelaySearch')}</button>
      </form>
      {glsLoading ? <div style={{ fontSize: '12.5px', color: '#8A8170' }}>{tc('loading')}</div> : null}
      {glsErr ? <div style={{ fontSize: '12px', color: MISSING_RED, marginBottom: '8px' }}>{glsErr}</div> : null}
      {!glsLoading && glsRelays.length ? (
        <div role="radiogroup" aria-label={t('glsRelayTitle')} style={{ display: 'flex', flexDirection: 'column', gap: '8px', maxHeight: '300px', overflowY: 'auto' }}>
          {glsRelays.map((r) => {
            const on = glsSelected?.id === r.id;
            return (
              <button key={r.id} type="button" role="radio" aria-checked={on} onClick={() => chooseGlsRelay(r)} style={{ textAlign: 'left', cursor: 'pointer', background: on ? 'rgba(140,198,63,0.08)' : '#fff', border: on ? '1.5px solid #434343' : '1px solid #E2DECF', borderRadius: '7px', padding: '10px 12px', display: 'flex', gap: '10px', alignItems: 'flex-start' }}>
                <span style={{ marginTop: '2px', width: '13px', height: '13px', borderRadius: '50%', border: on ? '4.5px solid #434343' : '1.5px solid #C9C2AF', flex: 'none' }} />
                <span style={{ flex: 1, minWidth: 0, fontSize: '12.5px', lineHeight: 1.4, color: '#34352F' }}>
                  <b>{r.name}</b><br />
                  <span style={{ color: '#6E7585' }}>{r.street}, {r.postcode} {r.city}</span>
                </span>
                {r.distance_km != null ? <span style={{ fontSize: '11.5px', color: '#8A8170', flex: 'none' }}>{t('glsRelayDistance', { km: r.distance_km.toLocaleString(locale, { maximumFractionDigits: 1 }) })}</span> : null}
              </button>
            );
          })}
        </div>
      ) : null}
    </div>
  );

  return (
    <main data-screen-label="Commande" className="hfm-wrap" style={{ maxWidth: '1180px', margin: '0 auto', padding: '34px 28px 70px' }}>
      {/* Mise en page : 2 colonnes ; sous 720 px, une colonne + récapitulatif repliable en haut. */}
      <style>{`.hfm-co-grid{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:40px;align-items:start}.hfm-co-mobsum{display:none}.hfm-co-grid input,.hfm-co-grid select{scroll-margin-top:150px}@media (max-width:719px){.hfm-co-grid{grid-template-columns:minmax(0,1fr);gap:28px}.hfm-co-mobsum{display:block}}`}</style>
      <nav aria-label="breadcrumb" style={{ fontSize: '12.5px', color: '#9A9A9A', marginBottom: '18px' }}><Link href="/" style={{ cursor: 'pointer' }}>{tc('home')}</Link>  /  <span aria-current="page">{t('breadcrumb')}</span></nav>
      <h1 style={{ fontFamily: "'Spectral',serif", fontWeight: 400, fontSize: 'clamp(25px,3.6vw,34px)', color: '#2B2B2B', margin: '0 0 28px' }}>{t('finalize')}</h1>
      {/* Récapitulatif repliable (mobile uniquement, M7) : mêmes données que le récapitulatif du bas. */}
      <div className="hfm-co-mobsum" style={{ background: '#fff', border: '1px solid #ECEAE3', borderRadius: '8px', marginBottom: '22px', overflow: 'hidden' }}>
        <button
          type="button"
          onClick={() => setMobSumOpen((o) => !o)}
          aria-expanded={mobSumOpen}
          aria-controls="hfm-co-mobsum-body"
          style={{ width: '100%', display: 'flex', alignItems: 'center', gap: '10px', padding: '14px 16px', background: 'transparent', border: 'none', cursor: 'pointer', textAlign: 'left', fontFamily: "'Hanken Grotesk',sans-serif" }}
        >
          <span style={{ flex: 1, minWidth: 0, fontSize: '13.5px', color: '#34352F', lineHeight: 1.35 }}>
            <b style={{ fontWeight: 700 }}>{t('mobileSummaryTitle')}</b>
            <span style={{ color: '#8A8170' }}> · {t('itemCount', { count: itemCount })}</span>
          </span>
          <span style={{ flex: 'none', fontSize: '14px', fontWeight: 700, color: '#434343', whiteSpace: 'nowrap' }}>{fmt(grandTTC)} € {t('incl')}</span>
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true" style={{ flex: 'none', color: '#5E8E1F', transition: 'transform .2s ease', transform: mobSumOpen ? 'rotate(180deg)' : 'none' }}><path d="M6 9l6 6 6-6" /></svg>
        </button>
        {mobSumOpen ? (
          <div id="hfm-co-mobsum-body" style={{ borderTop: '1px solid #ECEAE3', padding: '14px 16px 16px' }}>
            <div style={{ display: 'flex', flexDirection: 'column', gap: '10px', marginBottom: '14px' }}>
              {cart.products.map((ci) => (
                <div key={ci.id_product} style={{ display: 'flex', gap: '10px', alignItems: 'flex-start' }}>
                  <span style={{ width: '40px', height: '40px', flex: 'none', borderRadius: '6px', overflow: 'hidden', background: '#F7F6F2', border: '1px solid #ECEAE3', display: 'block' }}>
                    {ci.image ? <img src={ci.image} alt="" style={{ width: '100%', height: '100%', objectFit: 'cover', display: 'block' }} /> : null}
                  </span>
                  <span style={{ flex: 1, minWidth: 0, fontSize: '12.5px', color: '#34352F', lineHeight: 1.35 }}>{ci.name}<span style={{ color: '#8A8170' }}> × {ci.quantity}</span></span>
                  <span style={{ fontSize: '12.5px' }}>{htTtc(ci.total_excl_tax, ci.total_incl_tax)}</span>
                </div>
              ))}
            </div>
            <div style={{ borderTop: '1px solid #E7E3DA', paddingTop: '12px' }}>{TotalsRows}</div>
          </div>
        ) : null}
      </div>
      <div className="hfm-co-grid">
        <div style={{ display: 'flex', flexDirection: 'column', gap: '22px' }}>

          {/* Étape 1 — Coordonnées */}
          <div style={cardStyle}>
            <div style={{ display: 'flex', alignItems: 'center', gap: '10px', marginBottom: '18px' }}><span style={stepBadge(1, !!customer)}>1</span><span style={titleStyle}>{t('stepContact')}</span></div>
            {customer && !editIdentity ? (
              <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'flex-start', gap: '12px' }}>
                <div>
                  <div style={{ fontSize: '15px', color: '#34352F', fontWeight: 600 }}>{customer.firstname} {customer.lastname}</div>
                  <div style={{ fontSize: '14px', color: '#6E7585', marginTop: '4px' }}>{customer.email}</div>
                </div>
                {enteredAsGuest || customer.is_guest ? (
                  <button type="button" onClick={() => { setGuestFirst(customer.firstname); setGuestLast(customer.lastname); setGuestEmail(customer.email); setGuestErr(null); setGuestFieldErr({}); setEditIdentity(true); }} style={{ background: 'none', border: 'none', padding: 0, color: '#5E8E1F', fontSize: '12.5px', fontWeight: 600, cursor: 'pointer', textDecoration: 'underline', flex: 'none' }}>{t('rppsModify')}</button>
                ) : null}
              </div>
            ) : (
              <>
                <p style={{ fontSize: '13.5px', color: '#55606F', margin: '0 0 14px' }}>{t('guestSubtitle')}</p>
                <form onSubmit={submitGuest} noValidate style={{ display: 'flex', flexDirection: 'column', gap: '12px' }}>
                  <div style={{ display: 'grid', gridTemplateColumns: 'minmax(0,1fr) minmax(0,1fr)', gap: '12px' }}>
                    <div>
                      <label htmlFor="guest-first" style={fieldLabel}>{t('firstname')} *</label>
                      <input id="guest-first" value={guestFirst} onChange={(e) => { setGuestFirst(e.target.value); if (guestFieldErr.first) setGuestFieldErr((c) => ({ ...c, first: undefined })); }} autoComplete="given-name" aria-invalid={guestFieldErr.first ? true : undefined} aria-describedby={guestFieldErr.first ? 'guest-first-err' : undefined} style={{ ...gInput, ...(guestFieldErr.first ? { borderColor: MISSING_RED } : {}) }} />
                      {guestFieldErr.first ? <span id="guest-first-err" role="alert" style={errText}>{guestFieldErr.first}</span> : null}
                    </div>
                    <div>
                      <label htmlFor="guest-last" style={fieldLabel}>{t('lastname')} *</label>
                      <input id="guest-last" value={guestLast} onChange={(e) => { setGuestLast(e.target.value); if (guestFieldErr.last) setGuestFieldErr((c) => ({ ...c, last: undefined })); }} autoComplete="family-name" aria-invalid={guestFieldErr.last ? true : undefined} aria-describedby={guestFieldErr.last ? 'guest-last-err' : undefined} style={{ ...gInput, ...(guestFieldErr.last ? { borderColor: MISSING_RED } : {}) }} />
                      {guestFieldErr.last ? <span id="guest-last-err" role="alert" style={errText}>{guestFieldErr.last}</span> : null}
                    </div>
                  </div>
                  <div>
                    <label htmlFor="guest-email" style={fieldLabel}>{t('emailLabel')} *</label>
                    <input id="guest-email" type="email" value={guestEmail} onChange={(e) => { setGuestEmail(e.target.value); if (guestFieldErr.email) setGuestFieldErr((c) => ({ ...c, email: undefined })); }} autoComplete="email" inputMode="email" aria-invalid={guestFieldErr.email ? true : undefined} aria-describedby={guestFieldErr.email ? 'guest-email-err' : undefined} style={{ ...gInput, ...(guestFieldErr.email ? { borderColor: MISSING_RED } : {}) }} />
                    {guestFieldErr.email ? <span id="guest-email-err" role="alert" style={errText}>{guestFieldErr.email}</span> : null}
                  </div>
                  {guestErr ? <div role="alert" style={{ fontSize: '13px', color: MISSING_RED }}>{guestErr}</div> : null}
                  <button type="submit" disabled={guestBusy} style={{ height: '48px', borderRadius: '999px', color: '#fff', background: 'linear-gradient(135deg,rgba(150,206,75,.95),rgba(116,176,51,.92))', border: '1px solid rgba(255,255,255,.42)', boxShadow: '0 12px 26px -10px rgba(116,176,51,.55)', fontFamily: "'Hanken Grotesk',sans-serif", fontSize: '15px', fontWeight: 600, cursor: guestBusy ? 'default' : 'pointer', opacity: guestBusy ? 0.7 : 1 }}>
                    {guestBusy ? tc('loading') : t('guestContinue')}
                  </button>
                </form>
                <div style={{ marginTop: '12px', display: 'flex', gap: '18px', flexWrap: 'wrap', alignItems: 'center' }}>
                  <button type="button" onClick={() => router.push('/compte?next=/checkout')} style={{ background: 'none', border: 'none', padding: 0, color: '#5E8E1F', fontSize: '12.5px', fontWeight: 600, cursor: 'pointer', textDecoration: 'underline' }}>{t('haveAccount')}</button>
                  {customer && editIdentity ? (
                    <button type="button" onClick={() => setEditIdentity(false)} style={{ background: 'none', border: 'none', padding: 0, color: '#9A9A9A', fontSize: '12.5px', fontWeight: 600, cursor: 'pointer', textDecoration: 'underline' }}>{t('cancel')}</button>
                  ) : null}
                </div>
              </>
            )}
          </div>

          {/* Étapes 2-4 : visibles mais verrouillées tant que l'étape 1 (identité) n'est pas validée */}
          <div style={{ display: 'flex', flexDirection: 'column', gap: '22px', ...(customer ? {} : { opacity: 0.5, pointerEvents: 'none', userSelect: 'none' }) }} aria-disabled={!customer}>
          {/* Étape 2 — Livraison (adresse) */}
          <div style={cardStyle}>
            <div style={{ display: 'flex', alignItems: 'center', gap: '10px', marginBottom: '18px' }}><span style={stepBadge(2, !!customer)}>2</span><span style={titleStyle}>{t('stepAddress')}</span></div>
            {addresses.length ? (
              <div style={{ display: 'flex', flexDirection: 'column', gap: '12px' }}>
                {addresses.map((a) => {
                  const active = selAddress === a.id_address;
                  return (
                    <div key={a.id_address} style={{ background: active ? 'rgba(140,198,63,0.06)' : '#fff', border: active ? '1.5px solid #434343' : '1px solid #E2DECF', borderRadius: '7px', overflow: 'hidden' }}>
                      <button
                        onClick={() => chooseAddress(a.id_address)}
                        style={{ width: '100%', textAlign: 'left', cursor: 'pointer', background: 'transparent', border: 'none', padding: '14px 16px 10px', display: 'flex', gap: '12px', alignItems: 'flex-start' }}
                      >
                        <span style={{ marginTop: '2px', width: '15px', height: '15px', borderRadius: '50%', border: active ? '5px solid #434343' : '1.5px solid #C9C2AF', flex: 'none' }} />
                        <span>
                          <span style={{ display: 'block', fontSize: '13.5px', fontWeight: 600, color: '#1B2433' }}>{a.alias || `${a.firstname} ${a.lastname}`.trim() || 'Adresse'}</span>
                          {a.company ? <span style={{ display: 'block', fontSize: '12.5px', color: '#1B2433', marginTop: '2px' }}>{a.company}</span> : null}
                          <span style={{ display: 'block', fontSize: '12.5px', color: '#6E7585', marginTop: '3px', lineHeight: 1.45 }}>{a.address1}, {a.postcode} {a.city} · {prettyCountry(countryName[a.id_country] ?? a.country)}</span>
                          {a.vat_number ? (
                            a.vat_checkable === false ? (
                              // Pays non soumis à validation (ex. livraison France) : pas d'exonération possible.
                              <span style={{ display: 'inline-flex', alignItems: 'center', gap: '6px', marginTop: '6px', fontSize: '11px', fontWeight: 600, borderRadius: '999px', padding: '3px 9px', color: '#7A7568', background: '#F1EFE9', border: '1px solid #E2DECF' }}>
                                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><circle cx="12" cy="12" r="9" /><path d="M12 8v.5M12 11v5" /></svg>
                                {a.vat_number} · {t('vatNotApplicable')}
                              </span>
                            ) : (
                              <span style={{
                                display: 'inline-flex', alignItems: 'center', gap: '6px', marginTop: '6px', fontSize: '11px', fontWeight: 700, borderRadius: '999px', padding: '3px 9px',
                                ...(a.vat_valid
                                  ? { color: '#4B6B1B', background: 'rgba(140,198,63,.14)', border: '1px solid rgba(140,198,63,.32)' }
                                  : a.vat_invalid
                                    ? { color: '#A8503A', background: 'rgba(168,80,58,.08)', border: '1px solid rgba(168,80,58,.28)' }
                                    : { color: '#8A7A3A', background: 'rgba(196,160,46,.12)', border: '1px solid rgba(196,160,46,.32)' }),
                              }}>
                                {a.vat_valid ? (
                                  <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.4" strokeLinecap="round" strokeLinejoin="round"><path d="M20 6L9 17l-5-5" /></svg>
                                ) : a.vat_invalid ? (
                                  <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.4" strokeLinecap="round" strokeLinejoin="round"><path d="M18 6L6 18M6 6l12 12" /></svg>
                                ) : (
                                  <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round"><circle cx="12" cy="12" r="9" /><path d="M12 7v5l3 2" /></svg>
                                )}
                                {a.vat_number} · {a.vat_valid ? t('vatValidBadge') : a.vat_invalid ? t('vatInvalidBadge') : t('vatPendingBadge')}
                              </span>
                            )
                          ) : null}
                        </span>
                      </button>
                      <div style={{ display: 'flex', gap: '16px', padding: '0 16px 11px 43px' }}>
                        <button onClick={() => { setEditAddr(a); setShowAddrForm(false); }} style={{ background: 'none', border: 'none', cursor: 'pointer', fontSize: '12px', fontWeight: 600, color: '#5E8E1F', display: 'inline-flex', alignItems: 'center', gap: '5px', padding: 0 }}>
                          <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.9" strokeLinecap="round" strokeLinejoin="round"><path d="M12 20h9" /><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4z" /></svg>{t('edit')}
                        </button>
                        <button onClick={() => deleteAddress(a.id_address)} style={{ background: 'none', border: 'none', cursor: 'pointer', fontSize: '12px', fontWeight: 600, color: '#A8503A', display: 'inline-flex', alignItems: 'center', gap: '5px', padding: 0 }}>
                          <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.9" strokeLinecap="round" strokeLinejoin="round"><path d="M3 6h18M8 6V4h8v2M19 6l-1 14H6L5 6" /></svg>{t('delete')}
                        </button>
                      </div>
                    </div>
                  );
                })}
              </div>
            ) : null}
            <div style={{ marginTop: addresses.length ? '14px' : 0 }}>
              {!(showAddrForm || editAddr) ? (
                <button onClick={() => { setEditAddr(null); setShowAddrForm(true); }} style={{ background: 'rgba(140,198,63,0.1)', border: '1px solid rgba(155,209,89,.7)', borderRadius: '999px', padding: '9px 16px', fontFamily: "'Hanken Grotesk',sans-serif", fontSize: '13px', fontWeight: 600, color: '#5E8E1F', cursor: 'pointer' }}>{t('addAddress')}</button>
              ) : (
                <div style={{ borderTop: addresses.length ? '1px solid #ECEAE3' : 'none', paddingTop: addresses.length ? '18px' : 0 }}>
                  <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: '12px' }}>
                    <span style={{ fontSize: '13px', fontWeight: 700, color: '#34352F' }}>{editAddr ? t('editAddress') : t('addAddress')}</span>
                    <button onClick={() => { setShowAddrForm(false); setEditAddr(null); }} style={{ background: 'none', border: 'none', cursor: 'pointer', fontSize: '12.5px', color: '#8A8170', textDecoration: 'underline' }}>{tc('cancel')}</button>
                  </div>
                  <AddressForm key={editAddr?.id_address ?? 'new'} address={editAddr ?? undefined} onCreated={onAddressCreated} />
                </div>
              )}
            </div>
          </div>

          {/* Vérification professionnelle : règle du pays de livraison (RPPS en France,
              déclaration sur l'honneur ailleurs en Europe, vente interdite selon config BO). */}
          {customer && showProCard ? (
            <div style={cardStyle}>
              <div style={{ display: 'flex', alignItems: 'center', gap: '10px', marginBottom: '18px' }}>{ShieldBadge}<span style={titleStyle}>{t('stepPro')}</span></div>
              {proRule === 'rpps' ? (
              <>
                {rppsNeeded && rppsValidated && !editPro ? (
                  <div style={{ display: 'flex', gap: '10px', alignItems: 'flex-start', padding: '12px 14px', background: 'rgba(63,114,86,.08)', border: '1px solid rgba(63,114,86,.25)', borderRadius: '7px' }}>
                    <span style={{ color: '#3F7256', fontSize: '14px', lineHeight: 1.3, flex: 'none' }} aria-hidden="true">✓</span>
                    <span style={{ flex: 1, fontSize: '12.5px', lineHeight: 1.5, color: '#34352F' }}>
                      {t('rppsAlreadyValidated')}
                      <button type="button" onClick={() => setEditPro(true)} style={{ marginLeft: '8px', background: 'none', border: 'none', padding: 0, color: '#5E8E1F', fontSize: '12.5px', fontWeight: 600, cursor: 'pointer', textDecoration: 'underline' }}>{t('rppsModify')}</button>
                    </span>
                  </div>
                ) : (
                <>
                {rppsNeeded ? (
                  <div style={{ display: 'flex', gap: '10px', alignItems: 'flex-start', marginBottom: '12px', padding: '11px 13px', background: 'rgba(168,80,58,.08)', border: '1px solid rgba(168,80,58,.22)', borderRadius: '7px' }}>
                    <span style={{ color: '#A8503A', fontSize: '14px', lineHeight: 1.3, flex: 'none' }} aria-hidden="true">⚕</span>
                    <span style={{ fontSize: '12.5px', lineHeight: 1.5, color: '#A8503A', fontWeight: 500 }}>{t('rppsRequiredNotice')}</span>
                  </div>
                ) : null}
  
                {/* Choix de la voie (seulement si un produit l'exige) */}
                {rppsNeeded ? (
                  <div style={{ display: 'flex', gap: '8px', marginBottom: '14px', flexWrap: 'wrap' }}>
                    {(['number', 'pro'] as const).map((m) => {
                      const on = rppsMode === m;
                      return (
                        <button
                          key={m}
                          type="button"
                          onClick={() => { setRppsMode(m); setRppsErr(null); }}
                          style={{ cursor: 'pointer', flex: '1 1 0', minWidth: '170px', textAlign: 'left', background: on ? 'rgba(140,198,63,0.08)' : '#fff', border: on ? '1.5px solid #434343' : '1px solid #E2DECF', borderRadius: '7px', padding: '11px 13px', display: 'flex', gap: '10px', alignItems: 'center' }}
                        >
                          <span style={{ width: '14px', height: '14px', borderRadius: '50%', border: on ? '4.5px solid #434343' : '1.5px solid #C9C2AF', flex: 'none' }} />
                          <span style={{ fontSize: '12.5px', fontWeight: 600, color: '#34352F' }}>{m === 'number' ? t('rppsModeNumber') : t('rppsModePro')}</span>
                        </button>
                      );
                    })}
                  </div>
                ) : null}
  
                {/* Voie 1 — numéro RPPS / ADELI (toujours proposé hors-exigence, en optionnel) */}
                {!rppsNeeded || rppsMode === 'number' ? (
                  <>
                    <label htmlFor="rpps" style={{ display: 'block', fontSize: '12.5px', fontWeight: 600, color: '#34352F', marginBottom: '8px' }}>
                      {t('rppsLabel')}{rppsNeeded ? <span style={{ color: '#A8503A' }}> *</span> : null}
                    </label>
                    <input
                      id="rpps"
                      type="text"
                      inputMode="numeric"
                      value={rpps}
                      onChange={(e) => { setRpps(e.target.value.replace(/\D/g, '').slice(0, 11)); if (rppsErr) setRppsErr(null); if (rppsInfo) setRppsInfo(null); if (rppsSoftNote) setRppsSoftNote(false); }}
                      onBlur={verifyRppsField}
                      placeholder={t('rppsPlaceholder')}
                      aria-invalid={rppsErr && rppsMode === 'number' ? true : undefined}
                      aria-describedby={rppsErr && rppsMode === 'number' ? 'rpps-err' : undefined}
                      style={{ width: '100%', boxSizing: 'border-box', height: '46px', padding: '0 14px', fontFamily: "'Hanken Grotesk',sans-serif", fontSize: '14px', color: '#34352F', background: '#fff', border: `1px solid ${rppsErr && rppsMode === 'number' ? MISSING_RED : rppsInfo ? '#3F7256' : '#E2DECF'}`, borderRadius: '6px', outline: 'none' }}
                    />
                    {rppsChecking ? (
                      <div style={{ fontSize: '12px', color: '#9A9A9A', marginTop: '8px' }}>{t('rppsChecking')}</div>
                    ) : rppsInfo ? (
                      <div style={{ fontSize: '12.5px', color: '#3F7256', marginTop: '8px', fontWeight: 600 }}>✓ {[rppsInfo.prenom, rppsInfo.nom].filter(Boolean).join(' ')}{rppsInfo.profession ? ` — ${rppsInfo.profession}` : ''}</div>
                    ) : rppsErr && rppsMode === 'number' ? (
                      <div id="rpps-err" role="alert" style={{ fontSize: '12px', color: MISSING_RED, marginTop: '8px' }}>{rppsErr}</div>
                    ) : rppsSoftNote ? (
                      <div style={{ fontSize: '11.5px', color: '#9A9A9A', marginTop: '8px' }}>{t('rppsWillBeVerified')}</div>
                    ) : null}
                  </>
                ) : null}
  
                {/* Voie 2 — attestation professionnelle */}
                {rppsNeeded && rppsMode === 'pro' ? (
                  <div style={{ background: '#FAFAF7', border: '1px solid #E2DECF', borderRadius: '7px', padding: '14px 16px' }}>
                    <label style={{ display: 'flex', gap: '10px', alignItems: 'flex-start', cursor: 'pointer' }}>
                      <input type="checkbox" checked={attestation} onChange={(e) => { setAttestation(e.target.checked); if (rppsErr) setRppsErr(null); }} style={{ marginTop: '2px', width: '16px', height: '16px', flex: 'none', accentColor: '#5E8E1F' }} />
                      <span style={{ fontSize: '12.5px', lineHeight: 1.5, color: '#34352F' }}>{t('attestationText')}</span>
                    </label>
                    <div style={{ marginTop: '14px' }}>
                      <div style={{ fontSize: '12.5px', fontWeight: 700, color: '#34352F', marginBottom: '10px' }}>{t('attestationDoc')}</div>
  
                      {/* Option A — téléverser un fichier (bouton stylé, input natif masqué) */}
                      <div style={{ display: 'flex', alignItems: 'center', gap: '12px', flexWrap: 'wrap' }}>
                        <label style={{ display: 'inline-flex', alignItems: 'center', gap: '8px', cursor: 'pointer', background: 'rgba(140,198,63,0.08)', border: '1px solid rgba(155,209,89,.8)', color: '#5E8E1F', borderRadius: '8px', padding: '10px 16px', fontSize: '13px', fontWeight: 600 }}>
                          <span aria-hidden="true" style={{ display: 'inline-flex' }}><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={1.8} strokeLinecap="round" strokeLinejoin="round"><path d="M12 15V4M8 8l4-4 4 4" /><path d="M5 16v2a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1v-2" /></svg></span>{t('attestationDocChoose')}
                          <input type="file" accept=".pdf,.jpg,.jpeg,.png,.webp,.heic,image/*,application/pdf" onChange={(e) => onProDocChange(e.target.files?.[0] || null)} style={{ display: 'none' }} />
                        </label>
                        {proDoc ? (
                          <span style={{ display: 'inline-flex', alignItems: 'center', gap: '8px', fontSize: '12.5px', color: '#3F7256', fontWeight: 600, background: 'rgba(63,114,86,.08)', border: '1px solid rgba(63,114,86,.25)', borderRadius: '999px', padding: '6px 8px 6px 12px' }}>
                            <span style={{ overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap', maxWidth: '170px' }}>✓ {proDoc.name}</span>
                            <button type="button" onClick={() => setProDoc(null)} aria-label="Retirer" style={{ background: 'none', border: 'none', padding: 0, color: '#3F7256', cursor: 'pointer', fontSize: '13px', lineHeight: 1, flex: 'none' }}>✕</button>
                          </span>
                        ) : null}
                      </div>
  
                      {/* séparateur OU */}
                      <div style={{ display: 'flex', alignItems: 'center', gap: '10px', margin: '14px 0' }}>
                        <span style={{ flex: 1, height: '1px', background: '#E7E3DA' }} />
                        <span style={{ fontSize: '11px', color: '#9A9A9A', textTransform: 'uppercase', letterSpacing: '.1em' }}>{t('orSeparator')}</span>
                        <span style={{ flex: 1, height: '1px', background: '#E7E3DA' }} />
                      </div>
  
                      {/* Option B — par email (encart distinct, mis en évidence) */}
                      <a href={`mailto:${PRO_CONTACT_EMAIL}`} style={{ display: 'flex', alignItems: 'center', gap: '11px', textDecoration: 'none', background: '#fff', border: '1px solid #E2DECF', borderRadius: '8px', padding: '11px 14px' }}>
                        <span aria-hidden="true" style={{ flex: 'none', color: '#5E8E1F', display: 'inline-flex' }}><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={1.7} strokeLinecap="round" strokeLinejoin="round"><rect x="3" y="5" width="18" height="14" rx="2" /><path d="m3 7 9 6 9-6" /></svg></span>
                        <span style={{ lineHeight: 1.35 }}>
                          <span style={{ display: 'block', fontSize: '12.5px', fontWeight: 600, color: '#34352F' }}>{t('attestationEmailTitle')}</span>
                          <span style={{ fontSize: '13px', color: '#5E8E1F', fontWeight: 700 }}>{PRO_CONTACT_EMAIL}</span>
                        </span>
                      </a>
                      <div style={{ fontSize: '12px', color: '#6E7585', marginTop: '10px', lineHeight: 1.5 }}>{t('attestationAfterOrder')}</div>
                    </div>
                    {rppsErr && rppsMode === 'pro' ? <div style={{ fontSize: '12px', color: '#A8503A', marginTop: '8px' }}>{rppsErr}</div> : null}
                  </div>
                ) : null}
                </>
                )}
              </>
              ) : proForbidden ? ProForbiddenBlock : declNeeded ? DeclarationBlock : medNeeded ? MedicalBlock : null}
            </div>
          ) : null}

          {/* Étape 3 — Transporteur */}
          <div style={cardStyle}>
            <div style={{ display: 'flex', alignItems: 'center', gap: '10px', marginBottom: '18px' }}><span style={stepBadge(3, !!selAddress)}>3</span><span style={titleStyle}>{t('stepCarrier')}</span></div>
            {!selAddress ? (
              <div style={{ fontSize: '13.5px', color: '#8A8170' }}>{t('chooseAddressFirst')}</div>
            ) : loadingCarriers ? (
              <div style={{ fontSize: '13.5px', color: '#8A8170' }}>{t('loadingCarriers')}</div>
            ) : carriers.length ? (
              <div style={{ display: 'flex', flexDirection: 'column', gap: '12px' }}>
                {carriers.map((c) => {
                  const active = selCarrier === c.id_carrier;
                  const carrierBtn = (
                    <button
                      key={c.id_carrier}
                      onClick={() => chooseCarrier(c.id_carrier)}
                      style={{ textAlign: 'left', cursor: 'pointer', background: active ? 'rgba(140,198,63,0.06)' : '#fff', border: active ? '1.5px solid #434343' : '1px solid #E2DECF', borderRadius: '7px', padding: '14px 16px', display: 'flex', gap: '12px', alignItems: 'center' }}
                    >
                      <span style={{ width: '15px', height: '15px', borderRadius: '50%', border: active ? '5px solid #434343' : '1.5px solid #C9C2AF', flex: 'none' }} />
                      <span style={{ width: '58px', height: '34px', flex: 'none', display: 'inline-flex', alignItems: 'center', justifyContent: 'center' }}>{c.logo ? <img src={c.logo} alt="" style={{ maxWidth: '100%', maxHeight: '100%', objectFit: 'contain', display: 'block' }} /> : ParcelIcon}</span>
                      <span style={{ flex: 1, minWidth: 0 }}>
                        <span style={{ display: 'block', fontSize: '13.5px', fontWeight: 600, color: '#1B2433' }}>{c.name.trim()}</span>
                        {c.delay ? <span style={{ display: 'block', fontSize: '12px', color: '#8A8170', marginTop: '2px', lineHeight: 1.4 }}>{c.delay}</span> : null}
                      </span>
                      {c.price_incl_tax ? (
                        <span style={{ flex: 'none', textAlign: 'right' }}>
                          <span style={{ display: 'block', fontSize: '13.5px', fontWeight: 700, color: '#434343', whiteSpace: 'nowrap' }}>{fmt(c.price_excl_tax)} € {t('excl')}</span>
                          <span style={ttcLine}>{tc('inclTaxShort', { amount: fmt(c.price_incl_tax) })}</span>
                        </span>
                      ) : (
                        <span style={{ fontSize: '13.5px', fontWeight: 700, color: '#3F7256', flex: 'none' }}>{t('free')}</span>
                      )}
                    </button>
                  );
                  if (!(active && c.gls_relay)) return carrierBtn;
                  return (
                    <div key={c.id_carrier} style={{ display: 'flex', flexDirection: 'column', gap: '10px' }}>
                      {carrierBtn}
                      {GlsRelayPicker}
                    </div>
                  );
                })}
              </div>
            ) : (
              <div style={{ fontSize: '13.5px', color: '#8A8170' }}>{t('noCarriers')}</div>
            )}
          </div>

          {/* Étape 4 — Paiement */}
          <div style={cardStyle}>
            <div style={{ display: 'flex', alignItems: 'center', gap: '10px', marginBottom: '18px' }}><span style={stepBadge(4, !!selCarrier)}>4</span><span style={titleStyle}>{t('stepPayment')}</span></div>
            <div style={{ display: 'flex', flexDirection: 'column', gap: '12px' }}>
              {/* 1. Amazon Pay en première ligne (demande client 21/10), puis les autres moyens */}
              {amazonConfigured ? (
                <>
                  <button
                    onClick={() => setPayment(AMAZON_PAYMENT)}
                    style={{ textAlign: 'left', cursor: 'pointer', background: payment === AMAZON_PAYMENT ? 'rgba(140,198,63,0.06)' : '#fff', border: payment === AMAZON_PAYMENT ? '1.5px solid #434343' : '1px solid #E2DECF', borderRadius: '7px', padding: '14px 16px', display: 'flex', gap: '12px', alignItems: 'center' }}
                  >
                    <span style={{ width: '15px', height: '15px', borderRadius: '50%', border: payment === AMAZON_PAYMENT ? '5px solid #434343' : '1.5px solid #C9C2AF', flex: 'none' }} />
                    {AmazonLogo}
                    <span style={{ flex: 1 }} />
                  </button>
                  {payment === AMAZON_PAYMENT ? (
                    <div style={{ background: '#FAFAF7', border: '1px solid #E2DECF', borderRadius: '7px', padding: '14px 16px' }}>
                      <div style={{ fontSize: '12px', color: '#6E7585' }}>{t('amazonRedirect')}</div>
                    </div>
                  ) : null}
                </>
              ) : null}

              {/* 2. Carte bancaire (Viva Wallet) */}
              {cardConfigured ? (
                <>
                  <button
                    onClick={() => setPayment(VIVA_PAYMENT)}
                    style={{ textAlign: 'left', cursor: 'pointer', background: payment === VIVA_PAYMENT ? 'rgba(140,198,63,0.06)' : '#fff', border: payment === VIVA_PAYMENT ? '1.5px solid #434343' : '1px solid #E2DECF', borderRadius: '7px', padding: '14px 16px', display: 'flex', gap: '12px', alignItems: 'center' }}
                  >
                    <span style={{ width: '15px', height: '15px', borderRadius: '50%', border: payment === VIVA_PAYMENT ? '5px solid #434343' : '1.5px solid #C9C2AF', flex: 'none' }} />
                    {CardLogos}
                    <span style={{ flex: 1, fontSize: '13.5px', fontWeight: 600, color: '#1B2433' }}>{t('paymentCard')}</span>
                    {cardMode === 'demo' ? <span style={{ fontSize: '10.5px', fontWeight: 700, color: '#A8503A', background: 'rgba(168,80,58,.1)', padding: '2px 7px', borderRadius: '999px' }}>{t('demoBadge')}</span> : null}
                  </button>
                  {payment === VIVA_PAYMENT ? (
                    <div style={{ background: '#FAFAF7', border: '1px solid #E2DECF', borderRadius: '7px', padding: '14px 16px' }}>
                      {cardError ? <div style={{ fontSize: '12.5px', color: '#A8503A', marginBottom: '8px' }}>{cardError}</div> : null}
                      <div style={{ fontSize: '12px', color: '#6E7585' }}>{t.rich('cardRedirect', { b: (c) => <b>{c}</b> })}</div>
                    </div>
                  ) : null}
                </>
              ) : (
                <div style={{ fontSize: '12px', color: '#9A9A9A', background: '#FAFAF7', border: '1px dashed #E2DECF', borderRadius: '7px', padding: '12px 14px' }}>{t('cardSoon')}</div>
              )}

              {/* 3. PayPal (optionnel : affiché seulement s'il est configuré) */}
              {paypalConfigured ? (
                <>
                  <button
                    onClick={() => setPayment(PAYPAL_PAYMENT)}
                    style={{ textAlign: 'left', cursor: 'pointer', background: payment === PAYPAL_PAYMENT ? 'rgba(140,198,63,0.06)' : '#fff', border: payment === PAYPAL_PAYMENT ? '1.5px solid #434343' : '1px solid #E2DECF', borderRadius: '7px', padding: '14px 16px', display: 'flex', gap: '12px', alignItems: 'center' }}
                  >
                    <span style={{ width: '15px', height: '15px', borderRadius: '50%', border: payment === PAYPAL_PAYMENT ? '5px solid #434343' : '1.5px solid #C9C2AF', flex: 'none' }} />
                    {PaypalLogo}
                    <span style={{ flex: 1 }} />
                  </button>
                  {payment === PAYPAL_PAYMENT ? (
                    <div style={{ background: '#FAFAF7', border: '1px solid #E2DECF', borderRadius: '7px', padding: '14px 16px' }}>
                      <div style={{ fontSize: '12px', color: '#6E7585' }}>{t('paypalRedirect')}</div>
                    </div>
                  ) : null}
                </>
              ) : null}

              {/* 4. Hors-ligne : virement / chèque */}
              {PAYMENTS.map((p) => {
                const active = payment === p;
                return (
                  <button
                    key={p}
                    onClick={() => setPayment(p)}
                    style={{ textAlign: 'left', cursor: 'pointer', background: active ? 'rgba(140,198,63,0.06)' : '#fff', border: active ? '1.5px solid #434343' : '1px solid #E2DECF', borderRadius: '7px', padding: '14px 16px', display: 'flex', gap: '12px', alignItems: 'center' }}
                  >
                    <span style={{ width: '15px', height: '15px', borderRadius: '50%', border: active ? '5px solid #434343' : '1.5px solid #C9C2AF', flex: 'none' }} />
                    {p === 'Chèque' ? ChequeIcon : BankIcon}
                    <span style={{ flex: 1, fontSize: '13.5px', fontWeight: 600, color: '#1B2433' }}>{paymentLabel(p)}</span>
                  </button>
                );
              })}
            </div>
            {/* Acceptation CGV + politique de confidentialité (obligatoire pour commander) */}
            <label style={{ display: 'flex', gap: '10px', alignItems: 'flex-start', marginTop: '18px', paddingTop: '16px', borderTop: '1px solid #ECEAE3', cursor: 'pointer' }}>
              <input type="checkbox" checked={acceptedTerms} onChange={(e) => setAcceptedTerms(e.target.checked)} style={{ marginTop: '1px', width: '16px', height: '16px', flex: 'none', accentColor: '#5E8E1F' }} />
              <span style={{ fontSize: '12.5px', lineHeight: 1.5, color: '#55606F' }}>
                {t.rich('acceptTerms', {
                  cgv: (c) => <Link href="/content/conditions-generales-de-ventes" target="_blank" style={{ color: '#5E8E1F', textDecoration: 'underline' }}>{c}</Link>,
                  pp: (c) => <Link href="/content/politique-de-confidentialite" target="_blank" style={{ color: '#5E8E1F', textDecoration: 'underline' }}>{c}</Link>,
                })}
              </span>
            </label>
          </div>
          </div>
        </div>

        {/* Récapitulatif */}
        <div className="hfm-sticky" style={{ position: 'sticky', top: '130px', background: '#fff', border: '1px solid #ECEAE3', borderRadius: '8px', padding: '24px' }}>
          <div style={{ fontFamily: "'Spectral',serif", fontSize: '18px', color: '#2B2B2B', marginBottom: '16px' }}>{t('summary')}</div>
          <div style={{ display: 'flex', flexDirection: 'column', gap: '12px', maxHeight: '280px', overflowY: 'auto' }}>
            {cart.products.map((ci) => (
              <div key={ci.id_product} style={{ display: 'flex', gap: '12px', alignItems: 'flex-start' }}>
                <Link href={`/produit/${ci.id_product}`} style={{ width: '46px', height: '46px', flex: 'none', borderRadius: '6px', overflow: 'hidden', background: '#F7F6F2', border: '1px solid #ECEAE3', display: 'block', cursor: 'pointer' }}>
                  {ci.image ? <img src={ci.image} alt={ci.name} style={{ width: '100%', height: '100%', objectFit: 'cover', display: 'block' }} /> : null}
                </Link>
                <div style={{ flex: 1, minWidth: 0 }}>
                  <Link href={`/produit/${ci.id_product}`} style={{ display: 'block', fontSize: '13px', color: '#34352F', lineHeight: 1.3, textDecoration: 'none', cursor: 'pointer' }}>{ci.name}</Link>
                  <div style={{ display: 'flex', alignItems: 'center', gap: '9px', marginTop: '7px' }}>
                    <div style={{ display: 'flex', alignItems: 'center', border: '1px solid #E2DECF', borderRadius: '6px', overflow: 'hidden' }}>
                      <button type="button" onClick={() => changeQty(ci.id_product, ci.quantity - 1)} disabled={ci.quantity <= 1} aria-label="−" style={{ width: '24px', height: '24px', background: '#fff', border: 'none', color: ci.quantity <= 1 ? '#D2CDBE' : '#434343', cursor: ci.quantity <= 1 ? 'default' : 'pointer', fontSize: '15px', lineHeight: 1, padding: 0 }}>−</button>
                      <span style={{ minWidth: '24px', textAlign: 'center', fontSize: '12.5px', fontWeight: 600, color: '#34352F' }}>{ci.quantity}</span>
                      <button type="button" onClick={() => changeQty(ci.id_product, ci.quantity + 1)} aria-label="+" style={{ width: '24px', height: '24px', background: '#fff', border: 'none', color: '#434343', cursor: 'pointer', fontSize: '15px', lineHeight: 1, padding: 0 }}>+</button>
                    </div>
                    <button type="button" onClick={() => removeProduct(ci.id_product)} title={t('delete')} aria-label={t('delete')} style={{ background: 'none', border: 'none', color: '#B0A99A', cursor: 'pointer', padding: 0, display: 'inline-flex', alignItems: 'center' }}>
                      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round"><path d="M3 6h18M8 6V4h8v2M19 6l-1 14H6L5 6" /></svg>
                    </button>
                  </div>
                </div>
                <span style={{ fontSize: '13px' }}>{htTtc(ci.total_excl_tax, ci.total_incl_tax)}</span>
              </div>
            ))}
          </div>
          {/* Code promo */}
          <div style={{ borderTop: '1px solid #E7E3DA', marginTop: '16px', paddingTop: '16px' }}>
            <label htmlFor="voucher-code" style={{ display: 'block', fontSize: '12.5px', fontWeight: 600, color: '#34352F', marginBottom: '8px' }}>{t('voucherLabel')}</label>
            <div style={{ display: 'flex', gap: '8px' }}>
              <input
                id="voucher-code"
                type="text"
                value={voucherCode}
                onChange={(e) => setVoucherCode(e.target.value)}
                onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); applyVoucher(); } }}
                placeholder={t('voucherPlaceholder')}
                style={{ flex: 1, minWidth: 0, fontFamily: "'Hanken Grotesk',sans-serif", fontSize: '13px', color: '#2B2B2B', background: '#fff', border: '1px solid #E2DECF', borderRadius: '7px', padding: '10px 12px', outline: 'none' }}
              />
              <button
                onClick={applyVoucher}
                disabled={applyingVoucher || !voucherCode.trim()}
                style={{ flex: 'none', fontFamily: "'Hanken Grotesk',sans-serif", fontSize: '13px', fontWeight: 600, color: '#5E8E1F', background: 'rgba(140,198,63,0.1)', border: '1px solid rgba(155,209,89,.7)', borderRadius: '7px', padding: '10px 16px', cursor: applyingVoucher || !voucherCode.trim() ? 'not-allowed' : 'pointer', opacity: applyingVoucher || !voucherCode.trim() ? 0.5 : 1 }}
              >
                {applyingVoucher ? '…' : t('apply')}
              </button>
            </div>
            {voucherMsg ? <div style={{ fontSize: '12px', color: voucherMsg.kind === 'ok' ? '#3F7256' : '#A8503A', marginTop: '8px' }}>{voucherMsg.text}</div> : null}
          </div>

          <div style={{ borderTop: '1px solid #E7E3DA', marginTop: '16px', paddingTop: '16px' }}>
            {TotalsRows}
          </div>
          {offSaleItems.length ? (
            <div role="alert" style={{ fontSize: '13px', lineHeight: 1.45, color: '#B42318', background: 'rgba(180,35,24,.06)', border: '1px solid rgba(180,35,24,.25)', borderRadius: '8px', padding: '10px 12px', marginTop: '14px' }}>
              {tCart('offSaleItems', { names: offSaleItems.map((b) => b.name).join(', ') })}
            </div>
          ) : null}
          {countryBlockedItems.length ? (
            <div role="alert" style={{ fontSize: '13px', lineHeight: 1.45, color: '#B42318', background: 'rgba(180,35,24,.06)', border: '1px solid rgba(180,35,24,.25)', borderRadius: '8px', padding: '10px 12px', marginTop: '14px' }}>
              {t('blockedProducts', { names: countryBlockedItems.map((b) => b.name).join(', ') })}
            </div>
          ) : null}
          {orderErr ? <div style={{ fontSize: '13px', color: '#A8503A', marginTop: '14px', textAlign: 'center' }}>{orderErr === 'blocked_country' ? t('blockedProductsShort') : orderErr === 'pro_forbidden' ? t('proForbidden') : orderErr === 'pro_declaration_required' ? t('declRequired') : orderErr === 'pro_medical_required' ? t('medRequired') : orderErr === 'gls_relay_required' ? t('glsRelayRequired') : t('orderError', { error: orderErr })}</div> : null}
          {proNotice ? (
            <div style={{ display: 'flex', gap: '9px', alignItems: 'flex-start', marginTop: '14px', padding: '10px 12px', background: 'rgba(168,80,58,.08)', border: '1px solid rgba(168,80,58,.22)', borderRadius: '7px' }}>
              <span style={{ color: '#A8503A', fontSize: '13px', lineHeight: 1.3, flex: 'none' }} aria-hidden="true">⚕</span>
              <span style={{ fontSize: '11.5px', lineHeight: 1.45, color: '#A8503A', fontWeight: 500 }}>{proNotice}</span>
            </div>
          ) : null}
          {payment === AMAZON_PAYMENT && amazonConfigured ? (
            selAddress && selCarrier && idCart && proOk && glsOk && acceptedTerms && !blockedItems.length ? (
              <div style={{ marginTop: '18px' }}><AmazonPayButton idCart={idCart} /></div>
            ) : (
              <div style={{ width: '100%', marginTop: '18px', minHeight: '52px', boxSizing: 'border-box', display: 'flex', alignItems: 'center', justifyContent: 'center', padding: '12px 16px', textAlign: 'center', borderRadius: '999px', background: '#EFEDE5', color: '#9A9A9A', fontSize: '13px', lineHeight: 1.4 }}>{proNotice ? proNotice : !glsOk ? t('glsRelayRequired') : !acceptedTerms ? t('acceptTermsShort') : <span style={{ color: MISSING_RED, fontWeight: 600 }}>{t('selectAddressCarrier')}</span>}</div>
            )
          ) : (
            <button
              onClick={placeOrder}
              disabled={!canOrder}
              style={{ width: '100%', marginTop: '18px', height: '52px', fontFamily: "'Hanken Grotesk',sans-serif", fontSize: '15px', fontWeight: 600, color: '#fff', background: 'linear-gradient(135deg,rgba(150,206,75,.95),rgba(116,176,51,.92))', border: '1px solid rgba(255,255,255,.42)', boxShadow: '0 12px 26px -10px rgba(116,176,51,.55)', borderRadius: '999px', cursor: canOrder ? 'pointer' : 'not-allowed', opacity: canOrder ? 1 : 0.5, transition: 'background .2s ease' }}
            >
              {placing ? t('validating') : t('placeOrder', { amount: fmt(grandTTC) })}
            </button>
          )}
          <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'center', gap: '5px', fontSize: '11.5px', color: '#9A9A9A', marginTop: '12px' }}>{!selAddress || !selCarrier ? <span style={{ color: MISSING_RED, fontWeight: 600 }}>{t('selectAddressCarrier')}</span> : !acceptedTerms ? t('acceptTermsShort') : (<><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2} strokeLinecap="round" strokeLinejoin="round" style={{ flex: 'none' }} aria-hidden="true"><rect x="5" y="11" width="14" height="10" rx="2" /><path d="M8 11V7a4 4 0 0 1 8 0v4" /></svg>{t('secureOrder')}</>)}</div>
        </div>
      </div>
      {DeclarationModal}
    </main>
  );
}
