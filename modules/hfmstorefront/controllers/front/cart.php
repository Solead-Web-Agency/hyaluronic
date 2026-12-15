<?php
/**
 * Endpoint panier headless.
 *   GET  ?id_cart=..&id_lang=..&id_currency=..[&id_customer=..]   -> contenu + totaux
 *   POST {action:add|update|remove|clear, id_cart?, id_product, id_product_attribute?, qty?, id_lang, id_currency, id_customer?}
 * Les prix/totaux passent par le calcul PrestaShop (l'exonération TVA taxexempt s'applique si le client est exonéré).
 */
require_once _PS_MODULE_DIR_ . 'hfmstorefront/lib/api_base.php';

class HfmstorefrontCartModuleFrontController extends HfmStorefrontApiController
{
    public function handleGet()
    {
        $cart = $this->loadCart((int) $this->in('id_cart'));
        if (!Validate::isLoadedObject($cart)) {
            return ['error' => 'cart_not_found'];
        }
        // Anti-IDOR : on ne renvoie JAMAIS le contenu (PII : nom/adresse) d'un panier qui
        // n'appartient pas à l'appelant (client de session OU jeton de panier invité signé).
        if (!$this->cartAccessAllowed($cart)) {
            return ['error' => 'forbidden'];
        }
        // [15/12/2026] Un panier DÉJÀ COMMANDÉ n'est plus un panier : le site doit repartir d'un panier
        // neuf. Avant, il était renvoyé tel quel ; après une commande par virement, le client pouvait
        // revenir au tunnel avec le même panier et le payer par carte (commande GUOVSKESJ du 09/12 :
        // 95,12 € encaissés chez Viva pour une commande restée « en attente de virement »).
        // Le front traite « cart_not_found » en vidant son panier ; « ordered » lui en donne la raison.
        if ((int) Order::getIdByCartId((int) $cart->id) > 0) {
            return ['error' => 'cart_not_found', 'ordered' => true];
        }
        $this->syncCartLanguage($cart);
        return $this->cartPayload($cart);
    }

    public function handlePost()
    {
        $idCart = (int) $this->in('id_cart');
        $cart = $this->loadOrCreateCart();
        // Anti-IDOR : si l'appelant a DÉSIGNÉ un panier existant, il doit y avoir droit AVANT
        // tout rattachement client ou mutation. Un panier fraîchement créé (id différent de
        // celui demandé, ou aucun demandé) est implicitement autorisé : son jeton part dans la réponse.
        if ($idCart && (int) $cart->id === $idCart && !$this->cartAccessAllowed($cart)) {
            return ['error' => 'forbidden'];
        }
        $this->attachCustomer($cart);
        $this->syncCartLanguage($cart);
        $action = (string) $this->in('action', 'add');

        if ($action === 'attach') {
            // Rattachement seul (après connexion) : on renvoie l'état du panier.
            $cart->update();
            return $this->cartPayload($cart);
        }
        $idProduct = (int) $this->in('id_product');
        $idAttribute = (int) $this->in('id_product_attribute', 0);
        $qty = (int) $this->in('qty', 1);

        switch ($action) {
            case 'add':
                // Produit interdit à la vente dans le pays de livraison (ou du visiteur si pas encore d'adresse).
                if (HfmCountryRules::isBlocked($idProduct, $this->effectiveCountry($cart))) {
                    return ['error' => 'blocked_country'] + $this->cartPayload($cart);
                }
                // Produit désactivé ou retiré de la vente en back-office : jamais ajouté, même si le
                // visiteur a encore sa fiche ou une liste sous les yeux.
                if (!$this->productOnSale($idProduct)) {
                    return ['error' => 'out_of_stock'] + $this->cartPayload($cart);
                }
                // Refus si le produit est en rupture et que la vente hors stock n'est pas autorisée.
                if (!$this->isProductOrderable($idProduct, $idAttribute)) {
                    return ['error' => 'out_of_stock'] + $this->cartPayload($cart);
                }
                // [15/12/2026] Pack de glace (option du tunnel) : un seul exemplaire par panier.
                if (HfmIcePack::isIcePack($idProduct)) {
                    if ($this->productQty($cart, $idProduct, $idAttribute) > 0) {
                        break;
                    }
                    $qty = 1;
                }
                $cart->updateQty(max(1, $qty), $idProduct, $idAttribute, false, 'up');
                break;
            case 'update': // qty = quantité absolue cible
                if (HfmIcePack::isIcePack($idProduct)) {
                    $qty = min(1, $qty);
                }
                $current = $this->productQty($cart, $idProduct, $idAttribute);
                $delta = $qty - $current;
                // On peut diminuer ou retirer un produit désactivé, pas en ajouter.
                if ($delta > 0 && !$this->productOnSale($idProduct)) {
                    return ['error' => 'out_of_stock'] + $this->cartPayload($cart);
                }
                if ($delta !== 0) {
                    $cart->updateQty(abs($delta), $idProduct, $idAttribute, false, $delta > 0 ? 'up' : 'down');
                }
                break;
            case 'remove':
                $cart->deleteProduct($idProduct, $idAttribute);
                break;
            case 'clear':
                foreach ($cart->getProducts() as $p) {
                    $cart->deleteProduct((int) $p['id_product'], (int) $p['id_product_attribute']);
                }
                break;
            default:
                return ['error' => 'unknown_action'];
        }
        $cart->update();

        return $this->cartPayload($cart);
    }

    protected function loadCart($idCart)
    {
        $cart = new Cart($idCart);
        if (Validate::isLoadedObject($cart)) {
            $this->context->cart = $cart;
        }
        return $cart;
    }

    /**
     * [04/12/2026] Le panier prend la langue de la page du visiteur. Avant, tous les paniers, donc
     * toutes les commandes, étaient créés en français et les confirmations partaient en français,
     * alors que 7 commandes sur 10 sont livrées hors de France.
     *
     * La langue du visiteur arrive dans `cart_lang`, envoyé par le front SEULEMENT quand il la connaît
     * (page d'où part l'appel). On ne se fie pas à `id_lang` : le front le met à 1 (français) par
     * défaut sur tous ses appels, y compris ses appels internes (départ de paiement…), ce qui
     * repasserait le panier en français. Appelé APRÈS le contrôle d'appartenance du panier.
     */
    protected function visitorLang()
    {
        $idLang = (int) $this->in('cart_lang');
        if ($idLang <= 0) {
            return 0;
        }
        return (bool) Db::getInstance()->getValue(
            'SELECT 1 FROM `' . _DB_PREFIX_ . 'lang` WHERE id_lang = ' . $idLang . ' AND active = 1',
            false
        ) ? $idLang : 0;
    }

    protected function syncCartLanguage(Cart $cart)
    {
        $idLang = $this->visitorLang();
        if ($idLang <= 0 || !Validate::isLoadedObject($cart) || (int) $cart->id_lang === $idLang) {
            return;
        }
        $cart->id_lang = $idLang;
        $cart->update();
    }

    protected function loadOrCreateCart()
    {
        $idCart = (int) $this->in('id_cart');
        if ($idCart) {
            $cart = $this->loadCart($idCart);
            // [15/12/2026] Panier déjà commandé : on ne le rouvre pas, un panier neuf est créé (son
            // identifiant et son jeton partent dans la réponse, le front les adopte).
            if (Validate::isLoadedObject($cart) && !(int) Order::getIdByCartId((int) $cart->id)) {
                return $cart;
            }
        }
        $cart = new Cart();
        $cart->id_lang = $this->visitorLang() ?: (int) ($this->context->language->id);
        $cart->id_currency = (int) ($this->context->currency->id);
        $cart->id_shop = (int) $this->context->shop->id;
        $cart->id_shop_group = (int) $this->context->shop->id_shop_group;
        if (Validate::isLoadedObject($this->context->customer)) {
            $cart->id_customer = (int) $this->context->customer->id;
            $cart->id_address_delivery = (int) Address::getFirstCustomerAddressId($cart->id_customer);
            $cart->id_address_invoice = $cart->id_address_delivery;
        }
        $cart->add();
        $this->context->cart = $cart;

        return $cart;
    }

    /** Lie le panier au client connecté (contexte alimenté par id_customer) s'il ne l'est pas déjà. */
    protected function attachCustomer(Cart $cart)
    {
        if (!Validate::isLoadedObject($this->context->customer)) {
            return;
        }
        $idCustomer = (int) $this->context->customer->id;
        if ((int) $cart->id_customer === $idCustomer) {
            return;
        }
        $cart->id_customer = $idCustomer;
        // Panier repris par une AUTRE identité (e-mail modifié au checkout -> nouvelle fiche invitée,
        // ou connexion après un début en invité) : les adresses de l'ancienne fiche ne lui
        // appartiennent plus -> on repart sur la 1re adresse du nouveau client (0 si aucune), lignes
        // du panier comprises (cart_product.id_address_delivery), comme pour un panier neuf.
        $cart->id_address_delivery = (int) Address::getFirstCustomerAddressId($idCustomer);
        $cart->id_address_invoice = $cart->id_address_delivery;
        Db::getInstance()->update('cart_product', ['id_address_delivery' => (int) $cart->id_address_delivery], 'id_cart = ' . (int) $cart->id);
        // [30/11/2026] Le panier prend aussi la CLÉ du nouveau client (comme Cart::duplicate() du cœur).
        // Sans ça il gardait celle de la fiche invitée : PaymentModule::validateOrder refusait ensuite
        // la commande (« Secure key does not match ») APRÈS l'encaissement -> client débité, aucune
        // commande (paniers 407956, 408593, 408445, 408702 entre le 20 et le 29/11).
        $cart->secure_key = (string) $this->context->customer->secure_key;
        $cart->update();
    }

    /**
     * Totaux du panier + DÉTAIL DE LA TVA (affiché au récapitulatif) :
     *  - shipping_excl_tax / discounts : pour présenter un récap tout en HT puis la TVA ;
     *  - tax_total = total TTC − total HT (exact, remises et exonérations comprises) ;
     *  - tax_lines = TVA ventilée par taux sur produits + livraison, AVANT remise. Si une remise
     *    s'applique, la somme des lignes peut différer de tax_total : le front affiche alors la
     *    TVA globale (cf. CheckoutClient). Exonération (VIES / export) -> tax_total = 0.
     */
    protected function cartTotals(Cart $cart)
    {
        $r = function ($v) { return (float) Tools::ps_round((float) $v, 2); };
        $productsExcl = $cart->getOrderTotal(false, Cart::ONLY_PRODUCTS);
        $productsIncl = $cart->getOrderTotal(true, Cart::ONLY_PRODUCTS);
        $shipExcl = $cart->getOrderTotal(false, Cart::ONLY_SHIPPING);
        $shipIncl = $cart->getOrderTotal(true, Cart::ONLY_SHIPPING);
        $discExcl = $cart->getOrderTotal(false, Cart::ONLY_DISCOUNTS);
        $discIncl = $cart->getOrderTotal(true, Cart::ONLY_DISCOUNTS);
        $totalExcl = $cart->getOrderTotal(false, Cart::BOTH);
        $totalIncl = $cart->getOrderTotal(true, Cart::BOTH);

        $byRate = [];
        $add = function ($rate, $base, $amount) use (&$byRate) {
            $key = number_format((float) $rate, 3, '.', '');
            if (!isset($byRate[$key])) {
                $byRate[$key] = ['rate' => (float) $rate, 'base' => 0.0, 'amount' => 0.0];
            }
            $byRate[$key]['base'] += (float) $base;
            $byRate[$key]['amount'] += (float) $amount;
        };
        // Taux AFFICHÉ = taux configuré (règle de taxe du produit / du transporteur pour l'adresse de
        // livraison), et non TTC ÷ HT : déduit de montants arrondis, ce rapport donnait « 19,7 % » sur un
        // produit à 1,925 € HT (1,93 HT -> 2,31 TTC). Pas de TVA facturée (exonération VIES, export) -> 0.
        $idAddress = (int) $cart->id_address_delivery;
        $guess = function ($incl, $excl) {
            return $excl > 0 ? round(($incl / $excl - 1) * 100, 1) : 0.0;
        };
        foreach ($cart->getProducts() as $p) {
            $excl = (float) $p['total'];
            $incl = (float) $p['total_wt'];
            $rate = 0.0;
            if ($incl > $excl) {
                $rate = (float) Tax::getProductTaxRate((int) $p['id_product'], $idAddress ?: null);
                if ($rate <= 0) {
                    $rate = $guess($incl, $excl);
                }
            }
            $add($rate, $excl, $incl - $excl);
        }
        if ($shipExcl > 0) {
            $rate = 0.0;
            if ($shipIncl > $shipExcl) {
                $carrier = new Carrier((int) $cart->id_carrier);
                $rate = Validate::isLoadedObject($carrier)
                    ? (float) $carrier->getTaxesRate($idAddress ? new Address($idAddress) : null) : 0.0;
                if ($rate <= 0) {
                    $rate = $guess($shipIncl, $shipExcl);
                }
            }
            $add($rate, $shipExcl, $shipIncl - $shipExcl);
        }
        $lines = [];
        foreach ($byRate as $l) {
            $lines[] = ['rate' => $l['rate'], 'base' => $r($l['base']), 'amount' => $r($l['amount'])];
        }
        usort($lines, function ($a, $b) { return $b['rate'] <=> $a['rate']; });

        return [
            'products_excl_tax' => $r($productsExcl),
            'products_incl_tax' => $r($productsIncl),
            'shipping_excl_tax' => $r($shipExcl),
            'shipping_incl_tax' => $r($shipIncl),
            'discounts_excl_tax' => $r($discExcl),
            'total_discounts' => $r($discIncl),
            'total_excl_tax' => $r($totalExcl),
            'total_incl_tax' => $r($totalIncl),
            'tax_total' => $r($totalIncl - $totalExcl),
            'tax_lines' => $lines,
        ];
    }

    /** Pays qui fait foi : celui de l'adresse de livraison, sinon celui du visiteur. */
    protected function effectiveCountry(Cart $cart)
    {
        if ((int) $cart->id_address_delivery) {
            $a = new Address((int) $cart->id_address_delivery);
            if (Validate::isLoadedObject($a)) {
                return (int) $a->id_country;
            }
        }
        return (int) HfmCountryRules::pricingCountryId();
    }

    protected function blockedInCart(Cart $cart)
    {
        $idCountry = $this->effectiveCountry($cart);
        $out = [];
        if (!$idCountry || !Validate::isLoadedObject($cart)) {
            return $out;
        }
        foreach ($cart->getProducts() as $p) {
            if (HfmCountryRules::isBlocked((int) $p['id_product'], $idCountry)) {
                $out[] = ['id_product' => (int) $p['id_product'], 'name' => (string) $p['name'], 'reason' => 'country'];
            }
        }
        return $out;
    }

    /**
     * [30/11/2026] Produits du panier qui ne sont plus en vente (désactivés en back-office après avoir
     * été ajoutés). Ils rejoignent la liste « blocked_products » : le site demande de les retirer, et
     * ni la commande ni le paiement ne sont possibles tant qu'ils sont là.
     */
    protected function offSaleInCart(Cart $cart)
    {
        $out = [];
        if (!Validate::isLoadedObject($cart)) {
            return $out;
        }
        foreach ($cart->getProducts() as $p) {
            if (!$this->productOnSale((int) $p['id_product'])) {
                $out[] = ['id_product' => (int) $p['id_product'], 'name' => (string) $p['name'], 'reason' => 'off_sale'];
            }
        }
        return $out;
    }

    /** Produits à retirer du panier avant de commander : retirés de la vente, puis interdits dans le pays. */
    protected function unorderableInCart(Cart $cart)
    {
        $out = [];
        foreach (array_merge($this->offSaleInCart($cart), $this->blockedInCart($cart)) as $row) {
            if (!isset($out[$row['id_product']])) {
                $out[$row['id_product']] = $row;
            }
        }
        return array_values($out);
    }

    protected function productQty($cart, $idProduct, $idAttribute)
    {
        foreach ($cart->getProducts() as $p) {
            if ((int) $p['id_product'] === $idProduct && (int) $p['id_product_attribute'] === $idAttribute) {
                return (int) $p['cart_quantity'];
            }
        }
        return 0;
    }

    /**
     * Produit commandable ? MÊME règle que la disponibilité affichée par le catalogue
     * (products.php::availability) : stock > 0, OU vente hors stock autorisée pour le produit,
     * réglage par défaut de la boutique compris (out_of_stock = 2 -> PS_ORDER_OUT_OF_STOCK).
     * Avant, le réglage par défaut était ignoré : 49 produits affichés « Sur commande » étaient
     * refusés au panier (audit parcours 27/10, B3), alors que le site actuel les vend.
     */
    protected function isProductOrderable($idProduct, $idAttribute)
    {
        $qty = (int) StockAvailable::getQuantityAvailableByProduct((int) $idProduct, (int) $idAttribute);
        if ($qty > 0) {
            return true;
        }
        return Product::isAvailableWhenOutOfStock((int) StockAvailable::outOfStock((int) $idProduct));
    }

    /** Lien image (cover) d'un produit du panier. */
    protected function cartLineImage($p)
    {
        $idImage = 0;
        if (!empty($p['id_image'])) {
            $idImage = (int) $p['id_image'];
        } else {
            $cover = Product::getCover((int) $p['id_product']);
            $idImage = $cover ? (int) $cover['id_image'] : 0;
        }
        if (!$idImage) {
            return null;
        }
        $linkRewrite = !empty($p['link_rewrite']) ? $p['link_rewrite'] : 'produit';
        return $this->context->link->getImageLink($linkRewrite, $idImage, 'home_default');
    }

    protected function cartPayload(Cart $cart)
    {
        // Règles panier AUTOMATIQUES (sans code) : PrestaShop ne les applique QUE via ce point
        // d'entrée, normalement appelé par le FrontController natif — que le headless n'emprunte
        // jamais (le bridge a son propre panier). Sans cet appel, une remise automatique
        // configurée en back-office ne s'appliquerait tout simplement JAMAIS côté headless.
        //
        // On l'appelle ici, au seul endroit qui calcule les totaux : toute lecture ET toute
        // mutation du panier (ajout, quantité, suppression) repasse par là, donc la remise est
        // toujours recalculée — pas de remise périmée possible.
        // Sans effet aujourd'hui (aucune règle automatique en base), mais indispensable pour que
        // les offres de type « produit X à -54 % si Y est au panier » fonctionnent.
        $this->context->cart = $cart;
        try {
            CartRule::autoAddToCart($this->context);
        } catch (\Throwable $e) {
            // Une règle mal configurée ne doit jamais casser l'affichage du panier.
            try {
                PrestaShopLogger::addLog('HFM cart: autoAddToCart KO - ' . $e->getMessage(), 2);
            } catch (\Throwable $e2) {
                // ignore
            }
        }

        $products = [];
        foreach ($cart->getProducts() as $p) {
            $products[] = [
                'id_product' => (int) $p['id_product'],
                'id_product_attribute' => (int) $p['id_product_attribute'],
                'name' => $p['name'],
                'reference' => isset($p['reference']) ? $p['reference'] : '',
                'image' => $this->cartLineImage($p),
                'link_rewrite' => isset($p['link_rewrite']) ? $p['link_rewrite'] : '',
                'quantity' => (int) $p['cart_quantity'],
                'unit_price_excl_tax' => (float) Tools::ps_round($p['price'], 2),
                'unit_price_incl_tax' => (float) Tools::ps_round($p['price_wt'], 2),
                'total_excl_tax' => (float) Tools::ps_round($p['total'], 2),
                'total_incl_tax' => (float) Tools::ps_round($p['total_wt'], 2),
                // Ligne « pack de glace » : ajoutée par la case à cocher du tunnel (lib/ice_pack.php).
                'is_ice_pack' => HfmIcePack::isIcePack((int) $p['id_product']),
            ];
        }

        $deliveryAddress = null;
        if ($cart->id_address_delivery) {
            $a = new Address((int) $cart->id_address_delivery);
            if (Validate::isLoadedObject($a)) {
                $deliveryAddress = [
                    'firstname' => $a->firstname,
                    'lastname' => $a->lastname,
                    'address1' => $a->address1,
                    'postcode' => $a->postcode,
                    'city' => $a->city,
                    'country_iso' => Country::getIsoById((int) $a->id_country),
                ];
            }
        }

        // Règle « pro » du panier : pays de livraison + pays cochés produit par produit (numéro de médecin).
        $proCart = HfmProRules::cartRule($cart);
        $proProducts = $proCart['products'];
        $proRule = $proCart['rule'];
        $proMedical = $proRule === HfmProRules::RULE_MEDICAL ? HfmProRules::medicalForCart((int) $cart->id) : null;

        return [
            'id_cart' => (int) $cart->id,
            // Jeton signé à conserver côté front (localStorage) et à renvoyer avec l'id_cart :
            // seule preuve d'appartenance d'un panier INVITÉ (id_customer = 0).
            'cart_token' => $this->signCartToken((int) $cart->id),
            'id_currency' => (int) $cart->id_currency,
            'id_customer' => (int) $cart->id_customer,
            'id_address_delivery' => (int) $cart->id_address_delivery,
            'delivery_address' => $deliveryAddress,
            // Produits réservés aux pros : la règle dépend du pays de livraison (lib/pro_rules.php).
            // RPPS seulement là où la règle l'exige (France) ; ailleurs en Europe, déclaration sur l'honneur.
            // [15/12/2026] Pack de glace : option payante du tunnel (null = non proposée).
            'ice_pack' => HfmIcePack::option($cart, (int) $this->context->language->id),
            'rpps_required' => $proRule === HfmProRules::RULE_RPPS,
            // [10/12/2026] RPPS du client vérifié dans l'annuaire (règle « rpps » seulement). Lu par les
            // routes de paiement du front : aucun paiement n'est ouvert sans numéro vérifié.
            'pro_rpps_ok' => $proRule === HfmProRules::RULE_RPPS && (int) $cart->id_customer > 0
                && $this->proRequirementMet((int) $cart->id_customer),
            'pro_rule' => $proRule,
            'pro_products' => $proProducts,
            'pro_declared' => ($proRule === HfmProRules::RULE_DECLARATION && HfmProRules::declarationForCart((int) $cart->id) !== null)
                || ($proRule === HfmProRules::RULE_MEDICAL && $proMedical !== null),
            // Numéro de médecin (règle medical_id) : celui enregistré sur ce panier, sinon le dernier saisi
            // par ce client (pré-remplissage — la case « je suis médecin » reste à cocher à chaque commande).
            'pro_medical_number' => $proRule !== HfmProRules::RULE_MEDICAL ? ''
                : ($proMedical !== null ? (string) $proMedical['pro_number'] : HfmProRules::lastMedicalNumber((int) $cart->id_customer)),
            // Produits du panier à retirer (la commande sera refusée) : interdits dans le pays de
            // livraison (reason = country) ou retirés de la vente depuis leur ajout (reason = off_sale).
            'blocked_products' => $this->unorderableInCart($cart),
            'nb_items' => (int) $cart->nbProducts(),
            'products' => $products,
            'totals' => $this->cartTotals($cart),
        ];
    }
}
