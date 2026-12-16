'use client';

import { useEffect, useRef, useState } from 'react';
import { useTranslations, useLocale } from 'next-intl';
import { trackViewItem } from '@/lib/gtm';
import { Link, useRouter } from '@/i18n/navigation';
import { useStore } from '../../../store';
import { canBuyStatus, comboStockStatus, fmt, type StockStatus } from '@/lib/cardModel';
import { DeliveryPromise, StockStatusLine, TaxLine } from '../../../components/Availability';
import { useVisitorCountry } from '@/lib/useVisitorCountry';
import MobileBuyBar from './MobileBuyBar';
import RelatedSections, { type RelatedView } from './RelatedSections';
import ViewedProducts from '../../../components/ViewedProducts';
import { pushViewed } from '@/lib/viewed';
import type { ProductRegulatory } from '@/lib/regulatory';


export type ProductView = {
  id: number;
  name: string;
  reference: string;
  ean13: string;
  brand: string | null;
  ht: number;
  ttc: number;
  /** Robot Google (lib/bots.ts) : prix HT seul, sans la ligne « soit X € TTC » (comme l'ancien site). */
  hideTaxLine?: boolean;
  // Statut unique calculé par stockStatus() (lib/cardModel.ts).
  availabilityState: StockStatus;
  descriptionShort: string;
  description: string;
  images: string[];
  features: { name: string; value: string }[];
  keyPoints: string[];
  faq: { q: string; a: string }[];
  composition: { k: string; v: string }[];
  rpps_required: boolean;
  // Pays (hors France) où ce produit exige un numéro de médecin à la commande, et pays à règle RPPS.
  pro_medical_countries?: string[];
  pro_rpps_countries?: string[];
  // Mentions réglementaires JUSTIFIÉES pour cette référence, rédigées côté serveur (lib/regulatory.ts).
  // null = aucune mention CE, classe ou « dispositif médical » n'est affichée (décision du 04/12/2026).
  // Ces textes ne passent PAS par useTranslations : ils ne sont pas dans le dictionnaire du navigateur.
  regulatory?: ProductRegulatory | null;
  // Produit interdit à la vente dans le pays du visiteur (règles par pays).
  blocked_country?: boolean;
  reviews: ProductReviews | null;
  // Déclinaisons (taille, conditionnement, teinte…). Vide = produit simple.
  combinations?: Combination[];
  // Prix AVANT remise : si > au prix courant, on affiche le barré + le badge (parité ancien site).
  priceWithoutReductionTtc?: number;
  priceWithoutReductionHt?: number;
  // Bouton Amazon Pay sur la fiche : réglage global du BO (module Amazon Pay, « fiche produit »).
  amazonButton?: boolean;
  // Paliers dégressifs publics (« dès 10 : 51,40 € »).
  quantityDiscounts?: { from_quantity: number; price_incl_tax: number; price_excl_tax: number }[];
  // URL canonique absolue : sert aux liens de partage (corrects dès le rendu serveur).
  canonicalUrl?: string;
  // Catégorie par défaut du produit (fil d'Ariane), si le bridge la fournit.
  category?: { slug: string; name: string } | null;
};

// Une déclinaison vendable. Son prix vient du moteur PS (promos incluses), pas d'un simple impact.
export type Combination = {
  id_product_attribute: number;
  label: string;
  reference: string;
  default: boolean;
  quantity: number;
  available: boolean;
  price_incl_tax: number;
  price_excl_tax: number;
};

export type ProductReviews = {
  rate: number; // /5
  rate10: number; // /10
  count: number;
  distribution: number[]; // [nb1, nb2, nb3, nb4, nb5]
  certificateUrl: string | null;
  items: {
    name: string;
    rate: number;
    review: string;
    date: string;
    orderDate: string | null;
    translated: boolean;
    sourceLang: string;
    answer: string | null;
    answerDate: string | null;
  }[];
};

type TabKey = 'description' | 'tech' | 'composition' | 'faq' | 'reviews';

// Les descriptions arrivent DÉJÀ sanitisées et structurées par le serveur
// (lib/sanitize.ts, appliqué dans page.tsx) : le client ne fait que rendre.

// Icônes filaires (cohérentes avec le reste du site).
const icons = {
  truck: <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7" strokeLinecap="round" strokeLinejoin="round"><path d="M1 9h13v8H1zM14 12h4l3 3v2h-7z" /><circle cx="6" cy="19" r="1.6" /><circle cx="17.5" cy="19" r="1.6" /></svg>,
  box: <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7" strokeLinecap="round" strokeLinejoin="round"><path d="M21 8l-9-5-9 5v8l9 5 9-5z" /><path d="M3 8l9 5 9-5M12 13v9" /></svg>,
  shield: <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7" strokeLinecap="round" strokeLinejoin="round"><path d="M12 2l8 4v6c0 5-3.5 8.5-8 10-4.5-1.5-8-5-8-10V6z" /><path d="M9 12l2 2 4-4" /></svg>,
};

export default function ProductDetail({ product, related }: { product: ProductView; related: RelatedView }) {
  const t = useTranslations('product');
  const locale = useLocale();
  const tc = useTranslations('common');
  const to = useTranslations('offer');
  const { addToCart } = useStore();
  const [qty, setQty] = useState(1);
  const [tab, setTab] = useState<TabKey>('description');
  // Déclinaison sélectionnée : par défaut celle marquée `default` (c'est son prix que la fiche
  // affiche, et c'est le comportement de l'ancien site). Le prix suit ensuite la sélection.
  const combos = product.combinations ?? [];
  const [comboId, setComboId] = useState<number | null>(
    combos.length ? (combos.find((c) => c.default) ?? combos[0]).id_product_attribute : null,
  );
  const combo = combos.find((c) => c.id_product_attribute === comboId) ?? null;
  const priceTtc = combo ? combo.price_incl_tax : product.ttc;
  const priceHt = combo ? combo.price_excl_tax : product.ht;
  // Promo = prix avant remise strictement supérieur au prix courant (tolérance centime).
  const hasPromo = (product.priceWithoutReductionTtc ?? 0) > product.ttc + 0.009;
  // Prix barré en HT (même unité que le prix) : fourni par le bridge ; à défaut (ancien cache),
  // le TTC avant remise ramené en HT avec le taux du produit.
  const priceWithoutReductionHt = hasPromo && product.ttc > 0
    ? product.priceWithoutReductionHt ?? Math.round(product.priceWithoutReductionTtc! * (product.ht / product.ttc) * 100) / 100
    : 0;
  const tiers = product.quantityDiscounts ?? [];
  const tabsRef = useRef<HTMLElement>(null);
  // GA4 view_item (dataLayer) à l'affichage de la fiche.
  useEffect(() => {
    trackViewItem({ id: product.id, name: product.name, price: product.ttc, brand: product.brand });
    // Historique « Déjà vus » (client uniquement).
    pushViewed(product.id);
  }, [product.id, product.name, product.ttc, product.brand]);
  // Ouvre l'onglet Avis et scrolle jusqu'aux onglets (depuis le résumé étoilé sous le titre).
  const goToReviews = () => {
    setTab('reviews');
    tabsRef.current?.scrollIntoView({ behavior: 'smooth', block: 'start' });
  };
  const [openFaq, setOpenFaq] = useState<number | null>(null);
  const [imgIdx, setImgIdx] = useState(0);
  const img = product.images[imgIdx] ?? product.images[0] ?? null;

  // Cartes « Caractéristiques principales » : 4 caractéristiques max, priorité aux
  // familles attendues (composition, indication, zones, conditionnement).
  const KEY_PATTERNS: [RegExp, string][] = [
    [/composition|concentration/i, '⚗'],
    [/indication|effet/i, '✎'],
    [/zone/i, '◎'],
    [/conditionnement|volume|packaging/i, '▤'],
  ];
  const keyCards: { label: string; value: string; icon: string }[] = [];
  const used = new Set<number>();
  for (const [re, icon] of KEY_PATTERNS) {
    const i = product.features.findIndex((f, idx) => !used.has(idx) && re.test(f.name));
    if (i >= 0) { used.add(i); keyCards.push({ label: product.features[i].name, value: product.features[i].value, icon }); }
  }
  for (let i = 0; i < product.features.length && keyCards.length < 4; i++) {
    if (!used.has(i)) { used.add(i); keyCards.push({ label: product.features[i].name, value: product.features[i].value, icon: '◈' }); }
  }

  const techRows: { k: string; v: string }[] = [
    { k: t('specReference'), v: product.reference || '—' },
    ...(product.ean13 ? [{ k: t('specEan'), v: product.ean13 }] : []),
    { k: t('specBrand'), v: product.brand || '—' },
    ...product.features.map((f) => ({ k: f.name, v: f.value })),
    // Marquage : seulement si le marquage CE est justifié pour cette référence (n° de l'organisme
    // notifié s'il y en a un). Avant : « CE · ANSM » sur toutes les fiches, cosmétiques compris.
    ...(product.regulatory?.marking ? [{ k: product.regulatory.marking.label, v: product.regulatory.marking.value }] : []),
  ];

  // Contenus générés par l'IA uniquement : pas de FAQ/composition/points génériques
  // recyclés sur tous les produits — l'onglet ou la section disparaît si vide.
  const FAQ = product.faq;
  const points = product.keyPoints;
  const compositionRows = product.composition;

  const TABS: { key: TabKey; label: string }[] = [
    { key: 'description', label: t('tabDescription') },
    { key: 'tech', label: t('tabTechSheet') },
    ...(compositionRows.length ? [{ key: 'composition' as TabKey, label: t('tabComposition') }] : []),
    ...(FAQ.length ? [{ key: 'faq' as TabKey, label: t('tabFaq') }] : []),
    { key: 'reviews', label: `${t('tabReviews')} (${product.reviews?.count ?? 0})` },
  ];

  // Avec déclinaisons, la dispo est celle de la variante choisie (le produit peut être « en
  // stock » globalement alors que la variante sélectionnée est épuisée).
  const status: StockStatus = combo ? comboStockStatus(combo) : product.availabilityState;
  const canBuy = !product.blocked_country && canBuyStatus(status);
  // Mentions réglementaires : chacune seulement si elle est justifiée pour CETTE référence.
  //  - « CE · classe X · MDR » : marquage CE justifié ET classe connue (la vraie classe, jamais « III » par défaut) ;
  //  - lot / péremption et garantie cabinet : inchangés ;  - plus aucune mention EUDAMED.
  const regulatory = product.regulatory ?? null;
  const complianceLines = [
    ...(regulatory?.ceLine ? [regulatory.ceLine] : []),
    t('comp4'),
    t('comp5'),
  ];
  // Mention « produit réservé » selon le pays du visiteur (demande du 30/11/2026) : « numéro RPPS »
  // seulement en France et dans les DOM ; « numéro de médecin » dans les pays cochés sur le produit
  // (grille, colonne « Soumis à RPPS hors FR ») ; mention neutre ailleurs ou tant que le pays est inconnu.
  const visitorCountry = useVisitorCountry();
  const rppsCountries = product.pro_rpps_countries ?? ['FR', 'GP', 'MQ', 'GF', 'RE', 'YT'];
  const rppsHere = product.rpps_required && !!visitorCountry && rppsCountries.includes(visitorCountry);
  const medicalHere = !!visitorCountry && (product.pro_medical_countries ?? []).includes(visitorCountry);
  const proNoticeText = rppsHere ? t('rppsNotice') : medicalHere ? t('medicalNotice') : product.rpps_required ? t('proOnlyNotice') : null;
  const addCurrent = () => addToCart({ id: product.id, quantity: qty, id_product_attribute: comboId ?? undefined });
  // Amazon Pay depuis la fiche (demande client 21/10, interrupteur global comme l'ancien module) :
  // ajout au panier puis tunnel avec Amazon Pay présélectionné — les étapes adresse, transporteur
  // et vérification professionnelle restent obligatoires.
  const router = useRouter();
  const [amazonReady, setAmazonReady] = useState(false);
  useEffect(() => {
    if (!product.amazonButton) return;
    let alive = true;
    fetch('/api/payment').then((r) => (r.ok ? r.json() : null)).then((d) => { if (alive) setAmazonReady(!!d?.amazon?.configured); }).catch(() => {});
    return () => { alive = false; };
  }, [product.amazonButton]);
  const payWithAmazon = async () => {
    await addCurrent();
    router.push('/checkout?pay=amazon');
  };

  const card: React.CSSProperties = { background: '#fff', border: '1px solid #ECEAE3', borderRadius: '10px' };

  return (
    <main data-screen-label="Fiche produit" className="hfm-wrap" style={{ maxWidth: '1340px', margin: '0 auto', padding: '34px 28px 70px' }}>
      {/* Fil d'Ariane : catégorie par défaut du produit (comme le JSON-LD), catalogue à défaut. */}
      <nav aria-label="breadcrumb" style={{ fontSize: '12.5px', color: '#9A9A9A', marginBottom: '24px' }}><Link href="/" style={{ cursor: 'pointer' }}>{tc('home')}</Link>  /  {product.category ? <Link href={`/${product.category.slug}`} style={{ cursor: 'pointer' }}>{product.category.name}</Link> : <Link href="/catalogue" style={{ cursor: 'pointer' }}>{tc('catalogue')}</Link>}  /  <span aria-current="page">{product.name}</span></nav>

      <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit,minmax(320px,1fr))', gap: '54px', alignItems: 'start' }}>
        {/* Galerie */}
        <div className="hfm-sticky" style={{ position: 'sticky', top: '130px' }}>
          <div style={{ display: 'block', width: '100%', aspectRatio: '1/1', borderRadius: '10px', overflow: 'hidden', background: 'repeating-linear-gradient(135deg,#F7F6F2,#F7F6F2 9px,#F1EFE8 9px,#F1EFE8 18px)', border: '1px solid #ECEAE3' }}>
            {img ? (
              // eslint-disable-next-line @next/next/no-img-element
              <img src={img} alt={product.name} fetchPriority="high" decoding="async" style={{ display: 'block', width: '100%', aspectRatio: '1/1', objectFit: 'cover', background: '#fff' }} />
            ) : null}
          </div>
          {product.images.length ? (
            <div style={{ display: 'flex', gap: '12px', marginTop: '12px', flexWrap: 'wrap' }}>
              {product.images.map((src, i) => (
                <button key={i} type="button" onClick={() => setImgIdx(i)} aria-label={`${product.name} — ${i + 1}`} style={{ padding: 0, width: '74px', height: '74px', borderRadius: '7px', overflow: 'hidden', cursor: 'pointer', background: '#F7F6F2', border: i === imgIdx ? '1.5px solid #8CC63F' : '1px solid #ECEAE3' }}>
                  {/* eslint-disable-next-line @next/next/no-img-element */}
                  <img src={src} alt="" loading="lazy" decoding="async" style={{ display: 'block', width: '100%', height: '100%', objectFit: 'cover', background: '#fff' }} />
                </button>
              ))}
            </div>
          ) : null}
        </div>

        {/* Colonne infos */}
        <div>
          {product.brand ? <div style={{ fontSize: '11.5px', fontWeight: 600, letterSpacing: '.1em', textTransform: 'uppercase', color: '#8A8170' }}>{product.brand}</div> : null}
          <h1 style={{ fontFamily: "'Spectral',serif", fontWeight: 400, fontSize: '34px', lineHeight: 1.2, color: '#2B2B2B', margin: '8px 0 0' }}>{product.name}</h1>
          {product.reviews && product.reviews.count > 0 ? (
            <button type="button" onClick={goToReviews} style={{ display: 'inline-flex', alignItems: 'center', gap: '8px', marginTop: '12px', background: 'none', border: 'none', padding: 0, cursor: 'pointer' }}>
              {/* eslint-disable-next-line @next/next/no-img-element */}
              <img src="/reviews/sag-cocarde.svg" alt="Société des Avis Garantis" width={11} height={21} style={{ display: 'block', flex: 'none' }} />
              <span style={{ display: 'inline-flex', gap: '1px' }} aria-label={`${product.reviews.rate}/5`}>
                {[1, 2, 3, 4, 5].map((i) => (
                  <svg key={i} width="16" height="16" viewBox="0 0 24 24" fill={i <= Math.round(product.reviews!.rate) ? '#f5c518' : '#E2DECF'} stroke="none"><path d="M12 3.5l2.6 5.3 5.9.9-4.3 4.1 1 5.8L12 17l-5.2 2.6 1-5.8L3.5 9.7l5.9-.9z" /></svg>
                ))}
              </span>
              <span style={{ fontSize: '14px', fontWeight: 700, color: '#1B2433' }}>{rate5(product.reviews.rate10, locale)}/5</span>
              <span style={{ fontSize: '13px', fontWeight: 600, color: '#5E8E1F', textDecoration: 'underline' }}>{t('reviewsCount', { count: product.reviews.count })}</span>
            </button>
          ) : null}
          {product.descriptionShort ? (
            <div style={{ fontSize: '15px', lineHeight: 1.6, color: '#55606F', margin: '14px 0 0' }} dangerouslySetInnerHTML={{ __html: product.descriptionShort }} />
          ) : null}

          {/* Panneau prix */}
          <div style={{ ...card, padding: '20px 22px', marginTop: '22px' }}>
            {/* Règle prix commune : HT en gros, toujours étiqueté, puis « soit X € TTC » (ou « hors
                TVA » si aucune TVA n'est facturée). */}
            <div style={{ display: 'flex', alignItems: 'baseline', gap: '10px', flexWrap: 'wrap' }}>
              <span style={{ fontFamily: "'Hanken Grotesk',sans-serif", fontWeight: 700, fontSize: '34px', color: '#2B2B2B' }}>{fmt(priceHt)} €</span>
              <span style={{ fontSize: '13px', color: '#8A8170', fontWeight: 700, letterSpacing: '.04em' }}>{tc('exclTax')}</span>
            </div>
            {product.hideTaxLine ? null : <TaxLine ht={priceHt} ttc={priceTtc} style={{ display: 'block', fontSize: '13.5px', color: '#6E7585', marginTop: '4px' }} />}
            {/* Promo : prix barré + montant économisé. La remise était bien APPLIQUÉE mais
                invisible ; l'ancien site l'affichait. Masqué dès qu'une déclinaison est choisie
                (le prix barré porte sur le produit, pas sur la variante). */}
            {!combo && hasPromo ? (
              <div style={{ display: 'flex', alignItems: 'center', gap: '10px', marginTop: '8px' }}>
                <span style={{ fontSize: '15px', color: '#8A8170', textDecoration: 'line-through' }}>{fmt(priceWithoutReductionHt)} € {tc('exclTax')}</span>
                <span style={{ fontSize: '12px', fontWeight: 700, color: '#fff', background: '#C0664E', borderRadius: '999px', padding: '3px 10px' }}>
                  −{fmt(priceWithoutReductionHt - priceHt)} € {tc('exclTax')}
                </span>
              </div>
            ) : null}
            <div style={{ marginTop: '12px' }}><StockStatusLine status={status} /></div>
            {/* Paliers dégressifs : le moteur les applique au panier, encore faut-il que le
                client B2B sache qu'ils existent. */}
            {tiers.length ? (
              <div style={{ marginTop: '14px', paddingTop: '14px', borderTop: '1px solid #ECEAE3' }}>
                <div style={{ fontSize: '12.5px', fontWeight: 600, color: '#6E7585', marginBottom: '8px' }}>{t('volumeDiscounts')}</div>
                <div style={{ display: 'flex', flexWrap: 'wrap', gap: '8px' }}>
                  {tiers.map((d) => (
                    <div key={d.from_quantity} style={{ border: '1px solid #E2DECF', borderRadius: '7px', padding: '7px 11px', background: '#FAFAF7' }}>
                      <div style={{ fontSize: '11.5px', color: '#8A8170' }}>{t('fromQty', { qty: d.from_quantity })}</div>
                      <div style={{ fontSize: '14px', fontWeight: 700, color: '#3F7256' }}>{fmt(d.price_excl_tax)} € <span style={{ fontSize: '10.5px', color: '#8A8170' }}>{tc('exclTax')}</span></div>
                    </div>
                  ))}
                </div>
              </div>
            ) : null}
          </div>

          {/* Promesse de livraison : composant unique, dépend du statut (rien si indisponible). */}
          {!product.blocked_country && status !== 'out' ? (
            <div style={{ marginTop: '14px' }}><DeliveryPromise status={status} variant="pill" afterStatus /></div>
          ) : null}

          {product.blocked_country ? (
            <div role="alert" style={{ display: 'flex', gap: '10px', alignItems: 'flex-start', marginTop: '16px', padding: '12px 14px', background: 'rgba(180,35,24,.06)', border: '1px solid rgba(180,35,24,.25)', borderRadius: '8px' }}>
              <span style={{ fontSize: '13px', lineHeight: 1.5, color: '#B42318', fontWeight: 600 }}>{t('blockedCountry')}</span>
            </div>
          ) : null}

          {proNoticeText ? (
            <div style={{ display: 'flex', gap: '10px', alignItems: 'flex-start', marginTop: '16px', padding: '12px 14px', background: 'rgba(168,80,58,.08)', border: '1px solid rgba(168,80,58,.22)', borderRadius: '8px' }}>
              <span style={{ color: '#A8503A', fontSize: '15px', lineHeight: 1.3, flex: 'none' }} aria-hidden="true">⚕</span>
              <span style={{ fontSize: '13px', lineHeight: 1.5, color: '#A8503A', fontWeight: 500 }}>{proNoticeText}</span>
            </div>
          ) : null}

          {/* Déclinaisons : le prix, la disponibilité et l'ajout au panier suivent la sélection.
              Une variante épuisée reste visible mais non sélectionnable (comme l'ancien site). */}
          {combos.length > 1 ? (
            <div style={{ marginTop: '22px' }}>
              <div style={{ fontSize: '12.5px', fontWeight: 600, color: '#6E7585', marginBottom: '9px' }}>{t('chooseVariant')}</div>
              <div style={{ display: 'flex', flexWrap: 'wrap', gap: '9px' }}>
                {combos.map((c) => {
                  const active = c.id_product_attribute === comboId;
                  return (
                    <button
                      key={c.id_product_attribute}
                      type="button"
                      onClick={() => c.available && setComboId(c.id_product_attribute)}
                      disabled={!c.available}
                      aria-pressed={active}
                      style={{
                        fontFamily: "'Hanken Grotesk',sans-serif", fontSize: '13.5px', fontWeight: 600,
                        padding: '10px 15px', borderRadius: '8px', textAlign: 'left',
                        border: active ? '1.5px solid #8CC63F' : '1.5px solid #E2DECF',
                        background: active ? 'rgba(140,198,63,.08)' : '#fff',
                        color: c.available ? '#434343' : '#A9A9A9',
                        cursor: c.available ? 'pointer' : 'not-allowed',
                        opacity: c.available ? 1 : 0.55,
                      }}
                    >
                      <span style={{ display: 'block' }}>{c.label}</span>
                      <span style={{ display: 'block', fontWeight: 400, fontSize: '12.5px', color: '#6E7585', marginTop: '2px' }}>
                        {fmt(c.price_excl_tax)} € {tc('exclTax')}{c.available ? '' : ` · ${t('unavailableLine')}`}
                      </span>
                    </button>
                  );
                })}
              </div>
            </div>
          ) : null}

          {/* Quantité + panier */}
          <div style={{ display: 'flex', alignItems: 'center', gap: '14px', marginTop: '22px' }}>
            <div style={{ display: 'flex', alignItems: 'center', border: '1.5px solid #E2DECF', borderRadius: '7px', overflow: 'hidden' }}><button onClick={() => setQty((q) => Math.max(1, q - 1))} style={{ width: '46px', height: '52px', background: '#fff', border: 'none', fontSize: '18px', color: '#434343', cursor: 'pointer' }}>−</button><span style={{ width: '46px', textAlign: 'center', fontSize: '15px', fontWeight: 600 }}>{qty}</span><button onClick={() => setQty((q) => q + 1)} style={{ width: '46px', height: '52px', background: '#fff', border: 'none', fontSize: '18px', color: '#434343', cursor: 'pointer' }}>+</button></div>
            {/* En stock ou précommande : achat (bouton vert identique, la ligne de
                disponibilité porte le délai). Indisponible : bouton inactif, sans promesse d'alerte
                (demande du client du 16/12/2026 : ne pas notifier le client en cas de rupture). */}
            {canBuy ? (
              <button onClick={addCurrent} style={{ flex: 1, height: '52px', fontFamily: "'Hanken Grotesk',sans-serif", fontSize: '15px', fontWeight: 600, color: '#fff', background: 'linear-gradient(135deg,rgba(150,206,75,.95),rgba(116,176,51,.92))', border: '1px solid rgba(255,255,255,.42)', boxShadow: '0 12px 26px -10px rgba(116,176,51,.55)', backdropFilter: 'blur(8px) saturate(140%)', WebkitBackdropFilter: 'blur(8px) saturate(140%)', borderRadius: '999px', cursor: 'pointer', transition: 'background .2s ease' }}>{tc('addToCart')}</button>
            ) : (
              <button disabled style={{ flex: 1, height: '52px', fontFamily: "'Hanken Grotesk',sans-serif", fontSize: '15px', fontWeight: 600, color: '#6E7585', background: 'rgba(242,240,234,.7)', border: '1px solid rgba(226,222,207,.9)', borderRadius: '999px', cursor: 'default' }}>{t('unavailableBadge')}</button>
            )}
          </div>
          {canBuy && amazonReady ? (
            <button onClick={payWithAmazon} aria-label={`${t('payWithAmazon')} Amazon Pay`} style={{ marginTop: '12px', width: '100%', height: '48px', display: 'flex', alignItems: 'center', justifyContent: 'center', gap: '10px', background: '#FFD814', border: '1px solid #F2C200', borderRadius: '999px', cursor: 'pointer', fontFamily: "'Hanken Grotesk',sans-serif", fontSize: '14px', fontWeight: 600, color: '#0F1111' }}>
              <span>{t('payWithAmazon')}</span>
              <img src="/pay/amazonpay.png" alt="" style={{ height: '18px', width: 'auto' }} />
            </button>
          ) : null}

          {/* Tuiles réassurance */}
          <div style={{ ...card, display: 'grid', gridTemplateColumns: 'repeat(3,1fr)', marginTop: '22px', overflow: 'hidden' }}>
            {[
              { icon: icons.truck, title: to('tileShipTitle'), sub: to('tileShipSub') },
              { icon: icons.box, title: to('tilePayTitle'), sub: to('tilePaySub') },
              { icon: icons.shield, title: t('tile3Title'), sub: t('tile3Sub') },
            ].map((tile, i) => (
              <div key={i} style={{ padding: '16px 14px', textAlign: 'center', borderLeft: i ? '1px solid #F1EFE8' : 'none' }}>
                <span style={{ display: 'inline-flex', color: '#434343' }}>{tile.icon}</span>
                <div style={{ fontSize: '12.5px', fontWeight: 700, color: '#2B2B2B', marginTop: '7px' }}>{tile.title}</div>
                <div style={{ fontSize: '11.5px', color: '#8A8170', marginTop: '3px', lineHeight: 1.4 }}>{tile.sub}</div>
              </div>
            ))}
          </div>

          {/* Encadré réglementaire dispositif médical : placé entre la réassurance (livraison) et la
              liste de conformité, à hauteur du bouton d'achat (demande client). */}
          {/* [04/12/2026] Affiché seulement si la référence est un dispositif médical de classe connue.
              Les phrases sur l'injection : seulement pour un produit injectable. Le paragraphe sur le
              marquage CE : seulement si ce marquage est justifié. */}
          {regulatory?.device ? (
          <div style={{ ...card, padding: '16px 20px', marginTop: '14px', display: 'flex', gap: '12px', alignItems: 'flex-start' }}>
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#6E7585" strokeWidth="1.7" strokeLinecap="round" strokeLinejoin="round" style={{ flex: 'none', marginTop: '2px' }} aria-hidden="true"><path d="M12 2l8 4v6c0 5-3.5 8.5-8 10-4.5-1.5-8-5-8-10V6z" /><path d="M12 8v5M12 16.5v.5" /></svg>
            <div>
              {/* « usage professionnel » et « réservé aux professionnels de santé » : seulement si le
                  produit est soumis à RPPS (rpps_required) ; sinon le titre se limite à « Dispositif médical ». */}
              <div style={{ fontSize: '13.5px', fontWeight: 700, color: '#2B2B2B' }}>{regulatory.device.title}</div>
              <p style={{ fontSize: '12.5px', lineHeight: 1.6, color: '#55606F', margin: '8px 0 0' }}>{regulatory.device.text}</p>
              {regulatory.device.ce ? <p style={{ fontSize: '12.5px', lineHeight: 1.6, color: '#55606F', margin: '8px 0 0' }}>{regulatory.device.ce}</p> : null}
            </div>
          </div>
          ) : null}

          {/* Conformité */}
          <div style={{ ...card, padding: '16px 20px', marginTop: '14px', display: 'flex', flexDirection: 'column', gap: '10px' }}>
            {/* comp2 (« livraison express UE 24h ») retiré : la promesse de livraison passe
                uniquement par <DeliveryPromise>. */}
            {complianceLines.map((line, i) => (
              <div key={i} style={{ display: 'flex', gap: '10px', alignItems: 'flex-start', fontSize: '13px', color: '#3A3A36' }}>
                <span style={{ color: '#5E8E1F', flex: 'none', fontSize: '13px', lineHeight: 1.5 }}>✓</span>{line}
              </div>
            ))}
          </div>
        </div>
      </div>

      {/* Caractéristiques principales */}
      {keyCards.length ? (
        <section style={{ ...card, padding: '26px 30px', marginTop: '56px' }}>
          <div style={{ display: 'flex', alignItems: 'baseline', justifyContent: 'space-between', gap: '16px', flexWrap: 'wrap' }}>
            <h2 style={{ fontFamily: "'Spectral',serif", fontWeight: 400, fontSize: '24px', color: '#2B2B2B', margin: 0 }}>{t('keyFeaturesTitle')}</h2>
            <span style={{ fontSize: '11px', fontWeight: 700, letterSpacing: '.1em', textTransform: 'uppercase', color: '#9A9A9A' }}>{t('manufacturerData')}</span>
          </div>
          <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit,minmax(220px,1fr))', gap: '14px', marginTop: '20px' }}>
            {keyCards.map((c, i) => (
              <div key={i} style={{ background: '#fff', border: '1px solid #ECEAE3', borderRadius: '10px', padding: '16px 18px' }}>
                <div style={{ fontSize: '11px', fontWeight: 700, letterSpacing: '.1em', textTransform: 'uppercase', color: '#8A8170', display: 'flex', alignItems: 'center', gap: '7px' }}><span aria-hidden="true">{c.icon}</span>{c.label}</div>
                <div style={{ fontSize: '13.5px', lineHeight: 1.55, color: '#2B2B2B', marginTop: '9px' }}>{c.value}</div>
              </div>
            ))}
          </div>
        </section>
      ) : null}

      {/* Points clés (uniquement si générés pour ce produit) */}
      {points.length ? (
        <section style={{ ...card, padding: '26px 30px', marginTop: '18px' }}>
          <h2 style={{ fontFamily: "'Spectral',serif", fontWeight: 400, fontSize: '24px', color: '#2B2B2B', margin: 0 }}>{t('keyPointsTitle')}</h2>
          <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit,minmax(300px,1fr))', gap: '12px 40px', marginTop: '18px' }}>
            {points.map((p, i) => (
              <div key={i} style={{ display: 'flex', gap: '12px', alignItems: 'flex-start', fontSize: '14px', color: '#3A3A36', borderLeft: '3px solid rgba(140,198,63,.5)', paddingLeft: '14px', lineHeight: 1.5 }}>
                <span style={{ color: '#5E8E1F', flex: 'none' }}>✓</span>{p}
              </div>
            ))}
          </div>
        </section>
      ) : null}

      {/* Onglets */}
      <section ref={tabsRef} style={{ marginTop: '40px', scrollMarginTop: '90px' }}>
        <div style={{ display: 'flex', flexWrap: 'wrap', gap: '8px' }}>
          {TABS.map(({ key, label }) => (
            <button key={key} onClick={() => setTab(key)} style={{ flex: 'none', padding: '12px 20px', fontFamily: "'Hanken Grotesk',sans-serif", fontSize: '14px', fontWeight: 600, cursor: 'pointer', background: tab === key ? '#fff' : 'transparent', color: tab === key ? '#2B2B2B' : '#6E7585', borderTop: tab === key ? '1px solid #E7E3DA' : '1px solid transparent', borderLeft: tab === key ? '1px solid #E7E3DA' : '1px solid transparent', borderRight: tab === key ? '1px solid #E7E3DA' : '1px solid transparent', borderBottom: 'none', borderRadius: '8px 8px 0 0' }}>{label}</button>
          ))}
        </div>
        <div style={{ ...card, borderTopLeftRadius: 0, padding: '30px 34px' }}>
          {tab === 'description' ? (
            product.description
              ? <div className="hfm-richtext" style={{ fontSize: '15px', lineHeight: 1.7, color: '#3A3A36' }} dangerouslySetInnerHTML={{ __html: product.description }} />
              : <div style={{ color: '#8A8170', fontSize: '14px' }}>—</div>
          ) : null}

          {tab === 'tech' ? (
            <div style={{ border: '1px solid #F1EFE8', borderRadius: '8px', overflow: 'hidden' }}>
              {techRows.map((row, i) => (
                <div key={i} style={{ display: 'flex', gap: '20px', padding: '13px 18px', background: i % 2 ? '#FBFAF7' : '#fff', fontSize: '13.5px' }}>
                  <span style={{ flex: '0 0 220px', fontSize: '11.5px', fontWeight: 700, letterSpacing: '.08em', textTransform: 'uppercase', color: '#8A8170', paddingTop: '1px' }}>{row.k}</span>
                  <span style={{ color: '#1B2433', fontWeight: 500 }}>{row.v}</span>
                </div>
              ))}
            </div>
          ) : null}

          {tab === 'composition' ? (
            <div>
              <h3 style={{ fontFamily: "'Spectral',serif", fontWeight: 400, fontSize: '20px', color: '#2B2B2B', margin: '0 0 16px' }}>{t('compoTitle')}</h3>
              {compositionRows.map((row, i) => (
                <div key={i} style={{ display: 'flex', gap: '20px', padding: '12px 0', borderBottom: '1px solid #F1EFE8', fontSize: '14px' }}>
                  <span style={{ flex: '0 0 200px', fontWeight: 600, color: '#2B2B2B' }}>{row.k}</span>
                  <span style={{ color: '#55606F' }}>{row.v}</span>
                </div>
              ))}
              <p style={{ fontSize: '12.5px', color: '#8A8170', marginTop: '16px' }}>{t('compoDisclaimer')}</p>
            </div>
          ) : null}

          {tab === 'faq' ? (
            <div>
              <h3 style={{ fontFamily: "'Spectral',serif", fontWeight: 400, fontSize: '20px', color: '#2B2B2B', margin: 0 }}>{t('faqTitle')}</h3>
              <p style={{ fontSize: '13px', color: '#6E7585', margin: '8px 0 20px', lineHeight: 1.6 }}>{t('faqIntro')}</p>
              <div style={{ display: 'flex', flexDirection: 'column', gap: '10px' }}>
                {FAQ.map((f, i) => (
                  <div key={i} style={{ border: '1px solid #ECEAE3', borderRadius: '10px', background: '#fff', overflow: 'hidden' }}>
                    <button onClick={() => setOpenFaq(openFaq === i ? null : i)} aria-expanded={openFaq === i} style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: '14px', width: '100%', textAlign: 'left', padding: '15px 20px', background: 'transparent', border: 'none', cursor: 'pointer', fontFamily: "'Hanken Grotesk',sans-serif", fontSize: '14.5px', fontWeight: 600, color: '#2B2B2B' }}>
                      {f.q}
                      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2" strokeLinecap="round" style={{ flex: 'none', transition: 'transform .2s ease', transform: openFaq === i ? 'rotate(180deg)' : 'none', color: '#8A8170' }}><path d="M6 9l6 6 6-6" /></svg>
                    </button>
                    {openFaq === i ? (
                      <div style={{ padding: '0 20px 16px', fontSize: '14px', lineHeight: 1.65, color: '#55606F' }}>{f.a}</div>
                    ) : null}
                  </div>
                ))}
              </div>
            </div>
          ) : null}

          {tab === 'reviews' ? (
            product.reviews && product.reviews.count > 0 ? (
              <ReviewsBlock reviews={product.reviews} />
            ) : (
              <div style={{ textAlign: 'center', padding: '30px 20px', color: '#8A8170' }}>
                <div style={{ fontSize: '15px', fontWeight: 600, color: '#55606F' }}>{t('reviewsEmpty')}</div>
                <div style={{ fontSize: '13px', marginTop: '8px' }}>{t('reviewsEmptyHint')}</div>
              </div>
            )
          ) : null}
        </div>
      </section>

      {/* Cross-selling + encadré réglementaire */}
      <RelatedSections related={related} />
      <ViewedProducts excludeId={product.id} />

      {/* Mobile : barre d'achat fixe en bas (parité ancien site). */}
      <MobileBuyBar
        ht={priceHt}
        ttc={product.hideTaxLine ? priceHt : priceTtc}
        canBuy={canBuy}
        onAdd={addCurrent}
      />
    </main>
  );
}

/** Étoiles pleines/vides sur 5. */
/** Note sur 5 à une décimale, à partir de la note SAG sur 10 (une seule échelle sur le site, audit 27/10 M8). */
function rate5(rate10: number, locale: string): string {
  return new Intl.NumberFormat(locale, { minimumFractionDigits: 1, maximumFractionDigits: 1 }).format(Math.round(rate10 * 5) / 10);
}

function Stars({ rate, size = 15 }: { rate: number; size?: number }) {
  return (
    <span style={{ display: 'inline-flex', gap: '1px' }} aria-label={`${rate}/5`}>
      {[1, 2, 3, 4, 5].map((i) => (
        <svg key={i} width={size} height={size} viewBox="0 0 24 24" fill={i <= rate ? '#f5c518' : '#E2DECF'} stroke="none">
          <path d="M12 3.5l2.6 5.3 5.9.9-4.3 4.1 1 5.8L12 17l-5.2 2.6 1-5.8L3.5 9.7l5.9-.9z" />
        </svg>
      ))}
    </span>
  );
}

/** Bloc d'avis « Société des Avis Garantis » : résumé (note /5 + distribution) + liste. */
function ReviewsBlock({ reviews }: { reviews: ProductReviews }) {
  const t = useTranslations('product');
  const locale = useLocale();
  const fmtDate = (raw: string | null) => {
    if (!raw) return '';
    const d = new Date(raw.replace(' ', 'T'));
    if (isNaN(d.getTime())) return '';
    try {
      return new Intl.DateTimeFormat(locale, { day: '2-digit', month: '2-digit', year: 'numeric' }).format(d);
    } catch {
      return new Intl.DateTimeFormat('fr', { day: '2-digit', month: '2-digit', year: 'numeric' }).format(d);
    }
  };
  const max = Math.max(1, ...reviews.distribution);

  return (
    <div>
      <div style={{ display: 'flex', flexWrap: 'wrap', gap: '24px', alignItems: 'center', justifyContent: 'space-between', padding: '22px', background: '#F7F6F2', border: '1px solid #ECEAE3', borderRadius: '12px', marginBottom: '26px' }}>
        <div style={{ minWidth: '160px' }}>
          {/* eslint-disable-next-line @next/next/no-img-element */}
          <img src="/reviews/sag-logo.png" alt="Société des Avis Garantis" width={72} height={65} style={{ display: 'block', marginBottom: '10px' }} />
          {reviews.certificateUrl ? (
            <a href={reviews.certificateUrl} target="_blank" rel="noopener noreferrer" style={{ fontSize: '12.5px', color: '#5E8E1F', fontWeight: 600, textDecoration: 'none' }}>{t('reviewsCertificate')} →</a>
          ) : null}
        </div>
        <div style={{ flex: '1 1 220px', maxWidth: '320px' }}>
          {[5, 4, 3, 2, 1].map((star) => {
            const n = reviews.distribution[star - 1] ?? 0;
            return (
              <div key={star} style={{ display: 'flex', alignItems: 'center', gap: '9px', margin: '3px 0' }}>
                <span style={{ fontSize: '12px', color: '#8A8170', width: '26px' }}>{star}★</span>
                <span style={{ flex: 1, height: '7px', borderRadius: '999px', background: '#E7E3DA', overflow: 'hidden' }}>
                  <span style={{ display: 'block', height: '100%', width: `${(n / max) * 100}%`, background: '#f5c518' }} />
                </span>
                <span style={{ fontSize: '12px', color: '#8A8170', width: '20px', textAlign: 'right' }}>{n}</span>
              </div>
            );
          })}
        </div>
        <div style={{ textAlign: 'center', minWidth: '110px' }}>
          <div style={{ fontSize: '36px', fontWeight: 800, color: '#1B2433', lineHeight: 1 }}>{rate5(reviews.rate10, locale)}<span style={{ fontSize: '16px', color: '#8A8170', fontWeight: 600 }}>/5</span></div>
          <div style={{ marginTop: '6px' }}><Stars rate={Math.round(reviews.rate)} /></div>
          <div style={{ fontSize: '12.5px', color: '#6E7062', marginTop: '5px' }}>{t('reviewsBasedOn', { count: reviews.count })}</div>
        </div>
      </div>

      <div style={{ display: 'flex', flexDirection: 'column' }}>
        {reviews.items.map((r, i) => (
          <div key={i} style={{ padding: '18px 4px', borderTop: i ? '1px solid #F0EEE7' : 'none' }}>
            <div style={{ display: 'flex', flexWrap: 'wrap', alignItems: 'center', justifyContent: 'space-between', gap: '10px' }}>
              <div style={{ fontSize: '14px', fontWeight: 700, color: '#1B2433' }}>{r.name}</div>
              <Stars rate={r.rate} />
            </div>
            <div style={{ fontSize: '11.5px', color: '#8A8170', margin: '3px 0 8px' }}>
              {r.date ? `${t('reviewsPublishedOn')} ${fmtDate(r.date)}` : ''}
              {r.orderDate ? ` · ${t('reviewsOrderedOn')} ${fmtDate(r.orderDate)}` : ''}
            </div>
            <div style={{ fontSize: '14px', color: '#3A3A36', lineHeight: 1.55 }}>
              {r.review}
              {r.translated ? <span style={{ fontStyle: 'italic', color: '#9A9A9A', marginLeft: '6px' }}>({t('reviewsTranslated')})</span> : null}
            </div>
            {r.answer ? (
              <div style={{ marginTop: '10px', padding: '11px 14px', background: '#F7F6F2', borderRadius: '9px', fontSize: '13px', color: '#55606F' }}>
                <b style={{ color: '#1B2433' }}>{t('reviewsReply')} :</b> {r.answer}
              </div>
            ) : null}
          </div>
        ))}
      </div>
    </div>
  );
}
