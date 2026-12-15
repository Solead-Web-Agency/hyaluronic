'use client';

import React, {
  createContext,
  useCallback,
  useContext,
  useEffect,
  useState,
} from 'react';
import type { Card } from '@/lib/cardModel';
import { trackAddToCart } from '@/lib/gtm';

type CartLine = {
  id_product: number;
  quantity: number;
  name: string;
  reference: string;
  image: string | null;
  link_rewrite: string;
  unit_price_excl_tax: number;
  unit_price_incl_tax: number;
  total_excl_tax: number;
  total_incl_tax: number;
  /** Ligne « pack de glace », ajoutée par la case à cocher du tunnel. */
  is_ice_pack?: boolean;
};

// Pack de glace : option payante du tunnel (un produit du catalogue, prix réglé sur sa fiche).
export type IcePack = { id_product: number; name: string; price_incl_tax: number; price_excl_tax: number; selected: boolean };

type CartData = {
  id_cart: number | null;
  products: CartLine[];
  total_excl_tax: number;
  total_incl_tax: number;
  shipping_incl_tax: number;
  grand_total_incl_tax: number;
  rpps_required: boolean;
  // Produits interdits dans le pays de livraison (règles par pays) : la commande sera refusée.
  blocked_products: { id_product: number; name: string; reason?: 'country' | 'off_sale' }[];
  // Produits réservés aux pros : règle du pays de livraison ('pending' tant qu'aucune adresse).
  pro_rule: ProRule;
  pro_products: { id_product: number; name: string; quantity: number }[];
  pro_declared: boolean;
  // Numéro de médecin (règle medical_id) enregistré sur ce panier, sinon le dernier saisi par le client.
  pro_medical_number: string;
  // Pack de glace proposé pour ce panier (null = option non proposée).
  ice_pack: IcePack | null;
};

export type ProRule = 'none' | 'rpps' | 'declaration' | 'forbidden' | 'pending' | 'medical_id';

export type Customer = {
  id_customer: number;
  email: string;
  firstname: string;
  lastname: string;
  is_guest?: number;
};

type AuthResult = { ok: boolean; error?: string };

// La passerelle PS renvoie { products[], totals:{ products_excl_tax, products_incl_tax } }.
function normalize(d: {
  id_cart?: number;
  products?: CartLine[];
  rpps_required?: boolean;
  blocked_products?: { id_product: number; name: string; reason?: 'country' | 'off_sale' }[];
  pro_rule?: ProRule;
  pro_products?: { id_product: number; name: string; quantity: number }[];
  pro_declared?: boolean;
  pro_medical_number?: string;
  ice_pack?: IcePack | null;
  cart_token?: string;
  error?: string;
  totals?: {
    products_excl_tax?: number;
    products_incl_tax?: number;
    shipping_incl_tax?: number;
    total_incl_tax?: number;
  };
}): Omit<CartData, 'id_cart'> & { id_cart?: number } {
  const productsIncl = d.totals?.products_incl_tax ?? 0;
  return {
    id_cart: d.id_cart,
    products: d.products ?? [],
    total_excl_tax: d.totals?.products_excl_tax ?? 0,
    total_incl_tax: productsIncl,
    shipping_incl_tax: d.totals?.shipping_incl_tax ?? 0,
    grand_total_incl_tax: d.totals?.total_incl_tax ?? productsIncl,
    rpps_required: d.rpps_required ?? false,
    blocked_products: d.blocked_products ?? [],
    pro_rule: d.pro_rule ?? 'none',
    pro_products: d.pro_products ?? [],
    pro_declared: d.pro_declared ?? false,
    pro_medical_number: d.pro_medical_number ?? '',
    ice_pack: d.ice_pack ?? null,
  };
}

type StoreCtx = {
  cartOpen: boolean;
  // Message affiché en tête du panier après un ajout refusé (rupture, produit interdit dans le pays).
  cartNotice: 'out_of_stock' | 'blocked_country' | null;
  clearCartNotice: () => void;
  searchOpen: boolean;
  menuOpen: boolean;
  quickProduct: Card | null;
  cart: CartData;
  cartCount: number;
  openCart: () => void;
  closeCart: () => void;
  openSearch: () => void;
  closeSearch: () => void;
  toggleMenu: () => void;
  closeMenu: () => void;
  openQuick: (p: Card) => void;
  closeQuick: () => void;
  addToCart: (p: { id: number; quantity?: number; id_product_attribute?: number }) => Promise<void>;
  updateLine: (id_product: number, quantity: number) => Promise<void>;
  removeLine: (id_product: number) => Promise<void>;
  refreshCart: () => Promise<void>;
  /** Vide le panier du navigateur (mémoire + stockage) : après une commande, on repart d'un panier neuf. */
  resetCart: () => void;
  // Auth client
  customer: Customer | null;
  authReady: boolean;
  login: (email: string, password: string) => Promise<AuthResult>;
  register: (data: { email: string; password: string; firstname: string; lastname: string }) => Promise<AuthResult>;
  guestCheckout: (data: { email: string; firstname: string; lastname: string }) => Promise<AuthResult>;
  logout: () => Promise<void>;
};

const EMPTY_CART: CartData = {
  id_cart: null,
  products: [],
  total_excl_tax: 0,
  total_incl_tax: 0,
  shipping_incl_tax: 0,
  grand_total_incl_tax: 0,
  rpps_required: false,
  blocked_products: [],
  pro_rule: 'none',
  pro_products: [],
  pro_declared: false,
  pro_medical_number: '',
  ice_pack: null,
};

const Ctx = createContext<StoreCtx | null>(null);

export function useStore(): StoreCtx {
  const c = useContext(Ctx);
  if (!c) throw new Error('useStore must be used within StoreProvider');
  return c;
}

export function StoreProvider({ children }: { children: React.ReactNode }) {
  const [cartOpen, setCartOpen] = useState(false);
  const [cartNotice, setCartNotice] = useState<'out_of_stock' | 'blocked_country' | null>(null);
  const [searchOpen, setSearchOpen] = useState(false);
  const [menuOpen, setMenuOpen] = useState(false);
  const [quickProduct, setQuickProduct] = useState<Card | null>(null);
  const [cart, setCart] = useState<CartData>(EMPTY_CART);
  const [customer, setCustomer] = useState<Customer | null>(null);
  const [authReady, setAuthReady] = useState(false);

  // Panier refusé/introuvable par le bridge : on repart sur un panier neuf (id_cart + jeton
  // purgés) au lieu de boucler en erreur sur un panier qui ne nous appartient plus.
  const resetCart = useCallback(() => {
    localStorage.removeItem('id_cart');
    localStorage.removeItem('cart_token');
    setCart(EMPTY_CART);
  }, []);

  const loadCart = useCallback(
    async (id_cart: number) => {
      try {
        // cart_token = preuve d'appartenance d'un panier INVITÉ : relayé au bridge en query.
        const token = localStorage.getItem('cart_token');
        const url = `/api/cart?id_cart=${id_cart}${token ? `&cart_token=${encodeURIComponent(token)}` : ''}`;
        const r = await fetch(url);
        const d = await r.json();
        if (d?.error === 'forbidden' || d?.error === 'cart_not_found') {
          resetCart();
          return;
        }
        if (d?.cart_token) localStorage.setItem('cart_token', d.cart_token);
        const n = normalize(d);
        setCart({ ...n, id_cart: n.id_cart ?? id_cart });
      } catch {
        /* ignore */
      }
    },
    [resetCart]
  );

  useEffect(() => {
    const stored = localStorage.getItem('id_cart');
    if (stored) loadCart(Number(stored));
  }, [loadCart]);

  const refreshCart = useCallback(async () => {
    const stored = localStorage.getItem('id_cart');
    if (stored) await loadCart(Number(stored));
  }, [loadCart]);

  // Persiste id_cart + cart_token depuis une réponse /api/cart. Renvoie false (et réinitialise
  // le panier) si le bridge a refusé le panier, pour que l'appelant s'arrête là.
  const applyCart = (raw: Parameters<typeof normalize>[0]): boolean => {
    if (raw?.error === 'forbidden' || raw?.error === 'cart_not_found') {
      resetCart();
      return false;
    }
    const n = normalize(raw);
    if (n.id_cart) localStorage.setItem('id_cart', String(n.id_cart));
    if (raw?.cart_token) localStorage.setItem('cart_token', raw.cart_token);
    setCart((prev) => ({ ...n, id_cart: n.id_cart ?? prev.id_cart }));
    return true;
  };

  const addToCart = useCallback(
    async (p: { id: number; quantity?: number; id_product_attribute?: number }) => {
      const id_cart = localStorage.getItem('id_cart');
      const cart_token = localStorage.getItem('cart_token');
      const body: Record<string, unknown> = {
        action: 'add',
        id_product: p.id,
        qty: p.quantity ?? 1,
      };
      // Déclinaison choisie (cart.php la gère nativement) : sans elle, PS ajoute la variante
      // par défaut et le client reçoit autre chose que ce qu'il a sélectionné.
      if (p.id_product_attribute) body.id_product_attribute = p.id_product_attribute;
      if (id_cart) body.id_cart = Number(id_cart);
      if (cart_token) body.cart_token = cart_token; // preuve d'appartenance panier invité
      try {
        const r = await fetch('/api/cart', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify(body),
        });
        const d = await r.json();
        // Ajout refusé (rupture / produit interdit dans le pays) : on l'explique au lieu d'échouer en silence.
        if (d.error === 'out_of_stock' || d.error === 'blocked_country') {
          setCartNotice(d.error);
          setCartOpen(true);
          return;
        }
        setCartNotice(null);
        if (!applyCart(d)) return; // panier refusé/introuvable : réinitialisé, on s'arrête
        // Event GA4 enrichi (nom + prix TTC, cohérent avec view_item) depuis la ligne panier renvoyée.
        const line = (d.products as CartLine[] | undefined)?.find((l) => l.id_product === p.id);
        trackAddToCart({
          id: p.id,
          quantity: p.quantity ?? 1,
          name: line?.name,
          price: line?.unit_price_incl_tax,
        });
        setCartOpen(true);
      } catch {
        /* ignore */
      }
    },
    // eslint-disable-next-line react-hooks/exhaustive-deps
    []
  );

  const updateLine = useCallback(
    async (id_product: number, quantity: number) => {
      const id_cart = localStorage.getItem('id_cart');
      if (!id_cart) return;
      const cart_token = localStorage.getItem('cart_token');
      const r = await fetch('/api/cart', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          action: 'update',
          id_cart: Number(id_cart),
          id_product,
          qty: quantity,
          ...(cart_token ? { cart_token } : {}),
        }),
      });
      applyCart(await r.json());
    },
    []
  );

  const removeLine = useCallback(async (id_product: number) => {
    const id_cart = localStorage.getItem('id_cart');
    if (!id_cart) return;
    const cart_token = localStorage.getItem('cart_token');
    const r = await fetch('/api/cart', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        action: 'remove',
        id_cart: Number(id_cart),
        id_product,
        ...(cart_token ? { cart_token } : {}),
      }),
    });
    applyCart(await r.json());
  }, []);

  // ----- Auth client -----
  useEffect(() => {
    fetch('/api/auth')
      .then((r) => r.json())
      .then((d) => setCustomer(d.customer ?? null))
      .catch(() => {})
      .finally(() => setAuthReady(true));
  }, []);

  // Rattache le panier invité au client après connexion (id_customer injecté côté serveur).
  const attachCart = useCallback(async () => {
    const id_cart = localStorage.getItem('id_cart');
    if (!id_cart) return;
    // Le panier est encore INVITÉ (id_customer=0) au moment du rattachement : sans le jeton,
    // le bridge refuserait l'accès et le rattachement échouerait.
    const cart_token = localStorage.getItem('cart_token');
    try {
      const r = await fetch('/api/cart', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          action: 'attach',
          id_cart: Number(id_cart),
          ...(cart_token ? { cart_token } : {}),
        }),
      });
      applyCart(await r.json());
    } catch {
      /* ignore */
    }
  }, []);

  const login = useCallback(
    async (email: string, password: string): Promise<AuthResult> => {
      const r = await fetch('/api/auth', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'login', email, password }),
      });
      const d = await r.json();
      if (!r.ok || !d.customer) return { ok: false, error: d.error || 'bad_credentials' };
      setCustomer(d.customer);
      await attachCart();
      return { ok: true };
    },
    [attachCart]
  );

  const register = useCallback(
    async (data: { email: string; password: string; firstname: string; lastname: string }): Promise<AuthResult> => {
      const r = await fetch('/api/auth', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'register', ...data }),
      });
      const d = await r.json();
      if (!r.ok || !d.customer) return { ok: false, error: d.error || 'register_failed' };
      setCustomer(d.customer);
      await attachCart();
      return { ok: true };
    },
    [attachCart]
  );

  const guestCheckout = useCallback(
    async (data: { email: string; firstname: string; lastname: string }): Promise<AuthResult> => {
      const r = await fetch('/api/auth', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'guest', ...data }),
      });
      const d = await r.json();
      if (!r.ok || !d.customer) return { ok: false, error: d.error || 'guest_failed' };
      setCustomer(d.customer);
      await attachCart();
      return { ok: true };
    },
    [attachCart]
  );

  const logout = useCallback(async () => {
    await fetch('/api/auth', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ action: 'logout' }),
    });
    setCustomer(null);
  }, []);

  const cartCount = cart.products.reduce((t, l) => t + l.quantity, 0);

  const value: StoreCtx = {
    cartOpen,
    cartNotice,
    clearCartNotice: () => setCartNotice(null),
    searchOpen,
    menuOpen,
    quickProduct,
    cart,
    cartCount,
    openCart: () => {
      setCartOpen(true);
      setMenuOpen(false);
    },
    closeCart: () => {
      setCartOpen(false);
      setCartNotice(null);
    },
    openSearch: () => {
      setSearchOpen(true);
      setMenuOpen(false);
    },
    closeSearch: () => setSearchOpen(false),
    toggleMenu: () => setMenuOpen((m) => !m),
    closeMenu: () => setMenuOpen(false),
    openQuick: (p) => setQuickProduct(p),
    closeQuick: () => setQuickProduct(null),
    addToCart,
    updateLine,
    removeLine,
    refreshCart,
    resetCart,
    customer,
    authReady,
    login,
    register,
    guestCheckout,
    logout,
  };

  return <Ctx.Provider value={value}>{children}</Ctx.Provider>;
}
