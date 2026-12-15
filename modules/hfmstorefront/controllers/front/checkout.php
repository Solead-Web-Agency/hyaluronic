<?php
/**
 * Endpoint checkout headless.
 *   GET  ?action=shipping&id_cart=..              -> transporteurs dispo + prix
 *   POST {action:set-address, id_cart, id_address_delivery, id_address_invoice?}
 *   POST {action:set-carrier, id_cart, id_carrier}
 *   POST {action:voucher,     id_cart, code}
 *   GET  ?action=gls-relays&id_cart=..[&postcode=..&city=..] -> points relais GLS proches
 *   POST {action:gls-relay, id_cart, relay_id}            -> enregistre le relais choisi
 *   POST {action:pro-declaration, id_cart, profession?, pro_number?, tax_number?, double_validation:1}
 *   POST {action:order,       id_cart, payment_method?}   -> crée la commande (validateOrder)
 * Les prix passent par le moteur PrestaShop (TVA / exonération incluses).
 */
require_once _PS_MODULE_DIR_ . 'hfmstorefront/lib/api_base.php';
require_once _PS_MODULE_DIR_ . 'hfmstorefront/lib/gls_relay.php';

class HfmstorefrontCheckoutModuleFrontController extends HfmStorefrontApiController
{
    public function handleGet()
    {
        if ((string) $this->in('action') === 'shipping') {
            return $this->shipping();
        }
        if ((string) $this->in('action') === 'gls-relays') {
            return $this->glsRelays();
        }
        return ['error' => 'unknown_action'];
    }

    public function handlePost()
    {
        // [15/12/2026] Panier déjà commandé : plus aucune modification par le tunnel (adresse, transporteur,
        // code de réduction, déclarations). Seules passent « order » (qui renvoie la commande existante
        // ou lui applique un paiement en ligne vérifié) et « refund-order ».
        $action = (string) $this->in('action');
        if (!in_array($action, ['order', 'refund-order'], true) && (int) $this->in('id_cart') > 0
            && (int) Order::getIdByCartId((int) $this->in('id_cart')) > 0) {
            return ['error' => 'cart_ordered'];
        }
        switch ((string) $this->in('action')) {
            case 'set-address':
                return $this->setAddress();
            case 'set-carrier':
                return $this->setCarrier();
            case 'voucher':
                return $this->voucher();
            case 'pro-declaration':
                return $this->proDeclaration();
            case 'pro-medical':
                return $this->proMedical();
            case 'pro-consent':
                return $this->proConsent();
            case 'gls-relay':
                return $this->glsSelectRelay();
            case 'order':
                return $this->createOrder();
            case 'refund-order':
                return $this->refundOrder();
            default:
                return ['error' => 'unknown_action'];
        }
    }

    protected function loadCart($enforceOwnership = true)
    {
        $cart = new Cart((int) $this->in('id_cart'));
        if (!Validate::isLoadedObject($cart)) {
            throw new Exception('cart_not_found');
        }
        // Anti-IDOR : l'appartenance est vérifiée AVANT toute opération (adresse, commande) ET
        // AVANT de lier l'identité au contexte — même invariant que l'endpoint cart. Sans ce
        // contrôle, un client authentifié pouvait piloter le panier/commande d'autrui, et la
        // ligne ci-dessous écrasait l'id_customer de session par celui du panier.
        // SEULE exception : la création de commande DÉJÀ ENCAISSÉE (retour/webhook PSP vérifié
        // côté serveur), qui n'a ni id_customer ni cart_token — cf. createOrder(). Ce chemin est
        // inatteignable par le tunnel client (paid/transaction_id y sont filtrés).
        if ($enforceOwnership && !$this->cartAccessAllowed($cart)) {
            $this->respond(['error' => 'forbidden'], 403);
        }
        // Panier rattaché à un client : c'est bien celui de la session (vérifié ci-dessus).
        if ($cart->id_customer) {
            $this->context->customer = new Customer((int) $cart->id_customer);
        }
        $this->context->cart = $cart;
        return $cart;
    }

    /**
     * Pays de livraison fermé en back-office (Pays -> désactivé) ? Le formulaire d'adresse ne le
     * propose plus, mais un client peut avoir une adresse ENREGISTRÉE dans ce pays (demande du 18/11) :
     * on ne livre alors plus (aucun transporteur) et la commande est refusée.
     */
    protected function deliveryCountryClosed(Cart $cart)
    {
        if (!$cart->id_address_delivery) {
            return false;
        }
        $idCountry = (int) (new Address((int) $cart->id_address_delivery))->id_country;
        return $idCountry > 0 && !(bool) Db::getInstance()->getValue(
            'SELECT active FROM `' . _DB_PREFIX_ . 'country` WHERE id_country = ' . $idCountry,
            false
        );
    }

    protected function shipping()
    {
        $cart = $this->loadCart();
        if ($this->deliveryCountryClosed($cart)) {
            return ['id_cart' => (int) $cart->id, 'id_zone' => 0, 'carriers' => [], 'gls_relay' => null, 'country_closed' => true];
        }
        $idZone = 0;
        if ($cart->id_address_delivery) {
            $idZone = (int) Address::getZoneById((int) $cart->id_address_delivery);
        }
        $groups = $cart->id_customer ? (new Customer((int) $cart->id_customer))->getGroups() : [(int) Configuration::get('PS_UNIDENTIFIED_GROUP')];
        $carriers = Carrier::getCarriersForOrder($idZone, $groups, $cart);
        $shopBase = rtrim(Tools::getShopDomainSsl(true) . __PS_BASE_URI__, '/');
        $out = [];
        foreach ($carriers as $c) {
            $idC = (int) $c['id_carrier'];
            // Logo transporteur PrestaShop (img/s/{id}.jpg), si présent.
            $logo = file_exists(_PS_IMG_DIR_ . 's/' . $idC . '.jpg') ? $shopBase . '/img/s/' . $idC . '.jpg' : null;
            $out[] = [
                'id_carrier' => $idC,
                'name' => $c['name'],
                'delay' => isset($c['delay']) ? $c['delay'] : '',
                'price_incl_tax' => (float) Tools::ps_round($c['price'], 2),
                'price_excl_tax' => isset($c['price_tax_exc']) ? (float) Tools::ps_round($c['price_tax_exc'], 2) : null,
                'logo' => $logo,
                // Transporteur « Relais GLS » : le client doit choisir un point relais (glsRelays).
                'gls_relay' => HfmGlsRelay::isRelayCarrier($idC),
            ];
        }
        return ['id_cart' => (int) $cart->id, 'id_zone' => $idZone, 'carriers' => $out, 'gls_relay' => HfmGlsRelay::selected($cart)];
    }

    protected function setAddress()
    {
        $cart = $this->loadCart();
        $idDelivery = (int) $this->in('id_address_delivery');
        $idInvoice = (int) $this->in('id_address_invoice', $idDelivery);
        $idInvoice = $idInvoice ?: $idDelivery;
        // Anti-IDOR / anti-oracle : l'adresse posée sur le panier DOIT appartenir au client du panier
        // (id_customer déjà vérifié par cartAccessAllowed via loadCart). Sans ce contrôle, un attaquant
        // posait l'adresse d'un tiers sur SON panier puis la relisait via cart.php (delivery_address)
        // -> fuite PII. On exige l'appartenance pour la livraison ET la facturation, sur le même
        // invariant que customer.php::updateAddress()/deleteAddress().
        $idCustomer = (int) $cart->id_customer;
        // Un panier INVITÉ (id_customer=0) n'a aucune adresse enregistrée légitime : il en crée une
        // fraîche, et il est rattaché à un client (>0) avant toute commande (createOrder l'exige).
        // Sans ce garde-fou, le test d'appartenance ci-dessous devient "=== 0" et matcherait TOUTES
        // les adresses id_customer=0 de la base -> oracle de fuite PII via un simple panier invité.
        if ($idCustomer <= 0) {
            return ['error' => 'invalid_address'];
        }
        $delivery = new Address($idDelivery);
        if (!Validate::isLoadedObject($delivery) || (int) $delivery->id_customer !== $idCustomer) {
            return ['error' => 'invalid_address'];
        }
        $invoice = new Address($idInvoice);
        if (!Validate::isLoadedObject($invoice) || (int) $invoice->id_customer !== $idCustomer) {
            return ['error' => 'invalid_address'];
        }
        $cart->id_address_delivery = $idDelivery;
        $cart->id_address_invoice = $idInvoice;
        // Pays fermé : on retire le transporteur éventuellement choisi pour une autre adresse,
        // sinon un paiement pourrait partir sur ce panier.
        if ($this->deliveryCountryClosed($cart)) {
            $cart->id_carrier = 0;
            $cart->delivery_option = '';
        }
        $cart->update();
        return ['ok' => true, 'id_cart' => (int) $cart->id];
    }

    protected function setCarrier()
    {
        $cart = $this->loadCart();
        if ($this->deliveryCountryClosed($cart)) {
            return ['error' => 'country_closed'];
        }
        $idCarrier = (int) $this->in('id_carrier');
        $cart->setDeliveryOption([(int) $cart->id_address_delivery => $idCarrier . ',']);
        $cart->id_carrier = $idCarrier;
        $cart->update();
        return [
            'ok' => true,
            'id_carrier' => $idCarrier,
            'shipping_incl_tax' => (float) Tools::ps_round($cart->getOrderTotal(true, Cart::ONLY_SHIPPING), 2),
            'total_incl_tax' => (float) Tools::ps_round($cart->getOrderTotal(true, Cart::BOTH), 2),
        ];
    }

    protected function voucher()
    {
        $cart = $this->loadCart();
        $code = (string) $this->in('code');
        $cartRule = new CartRule(CartRule::getIdByCode($code));
        if (!Validate::isLoadedObject($cartRule)) {
            return ['error' => 'invalid_voucher'];
        }
        $valid = $cartRule->checkValidity($this->context, false, true);
        if ($valid !== false && $valid !== '' && $valid !== null) {
            return ['error' => 'voucher_not_applicable', 'detail' => $valid];
        }
        $cart->addCartRule((int) $cartRule->id);
        return [
            'ok' => true,
            'total_incl_tax' => (float) Tools::ps_round($cart->getOrderTotal(true, Cart::BOTH), 2),
            'discount' => (float) Tools::ps_round($cart->getOrderTotal(true, Cart::ONLY_DISCOUNTS), 2),
        ];
    }

    /**
     * Preuve d'acceptation (IP + langue) posée AVANT le départ vers le prestataire de paiement (Viva,
     * Amazon Pay, PayPal) par les routes serveur du front, le client étant présent. Si la commande est
     * ensuite créée par la notification serveur (client parti avant de revenir sur le site), elle
     * garde ainsi l'IP et la langue du client (demande du 18/11). Seulement pour les règles à numéro
     * RPPS / attestation : la déclaration sur l'honneur enregistre déjà les siennes.
     */
    protected function proConsent()
    {
        $cart = $this->loadCart();
        $rule = HfmProRules::cartRule($cart)['rule'];
        if ($rule === HfmProRules::RULE_NONE || $rule === HfmProRules::RULE_DECLARATION || $rule === HfmProRules::RULE_FORBIDDEN
            || $rule === HfmProRules::RULE_MEDICAL) {
            return ['ok' => true, 'skipped' => $rule];
        }
        HfmProRules::saveConsent($cart, $rule, (string) $this->in('client_ip'), (string) $this->in('locale'));
        return ['ok' => true];
    }

    /**
     * Déclaration sur l'honneur (pays à règle « declaration ») : enregistrée sur le panier après la
     * double validation du tunnel (case cochée + « Je confirme »), puis rattachée à la commande.
     * L'IP est posée par la route serveur du front (jamais fournie par le navigateur).
     */
    protected function proDeclaration()
    {
        $cart = $this->loadCart();
        if (HfmProRules::cartRule($cart)['rule'] !== HfmProRules::RULE_DECLARATION) {
            return ['error' => 'declaration_not_applicable'];
        }
        if ((int) $this->in('double_validation') !== 1) {
            return ['error' => 'double_validation_required'];
        }
        HfmProRules::saveDeclaration($cart, [
            'profession' => $this->in('profession'),
            'pro_number' => $this->in('pro_number'),
            'tax_number' => $this->in('tax_number'),
            'ip' => $this->in('client_ip'),
            'lang' => $this->in('locale'),
            'text' => $this->in('declaration_text'),
        ]);
        return ['ok' => true];
    }

    /**
     * [30/11/2026] Numéro de médecin (pays cochés sur le produit dans la grille, hors France) : numéro
     * OBLIGATOIRE mais non vérifié + case « je suis médecin » OBLIGATOIRE. Enregistré sur le panier,
     * avec l'IP (posée par la route serveur du front) et la langue, puis rattaché à la commande.
     * attested = 0 : le client a décoché la case -> l'enregistrement du panier est retiré.
     */
    protected function proMedical()
    {
        $cart = $this->loadCart();
        if (HfmProRules::cartRule($cart)['rule'] !== HfmProRules::RULE_MEDICAL) {
            return ['error' => 'medical_not_applicable'];
        }
        if ((int) $this->in('attested') !== 1) {
            HfmProRules::clearMedical($cart);
            return ['ok' => true, 'cleared' => true];
        }
        $number = trim(strip_tags((string) $this->in('pro_number')));
        if (Tools::strlen($number) < 3 || Tools::strlen($number) > 64) {
            return ['error' => 'medical_number_required'];
        }
        HfmProRules::saveMedical($cart, [
            'pro_number' => $number,
            'ip' => $this->in('client_ip'),
            'lang' => $this->in('locale'),
            'text' => $this->in('declaration_text'),
        ]);
        return ['ok' => true, 'pro_number' => $number];
    }

    /** Points relais GLS proches de l'adresse de livraison (ou du code postal / de la ville saisis). */
    protected function glsRelays()
    {
        $cart = $this->loadCart();
        if (!HfmGlsRelay::module()) {
            return ['error' => 'gls_unavailable'];
        }
        $res = HfmGlsRelay::search($cart, (string) $this->in('postcode', ''), (string) $this->in('city', ''));
        $res['selected'] = HfmGlsRelay::selected($cart);
        return $res;
    }

    protected function glsSelectRelay()
    {
        $cart = $this->loadCart();
        if (!HfmGlsRelay::module()) {
            return ['error' => 'gls_unavailable'];
        }
        return HfmGlsRelay::select($cart, (string) $this->in('relay_id'));
    }

    /**
     * Sérialise la création de commande PAR PANIER. Le retour navigateur et le webhook du PSP arrivent
     * souvent dans la même seconde : sans verrou, les deux passent le contrôle d'idempotence
     * (Order::getIdByCartId) avant que l'un ait créé la commande -> DEUX commandes pour un seul
     * paiement (constaté le 19/11 : 51631 + 51632, panier 407823, même transaction Viva).
     * GET_LOCK MySQL : le second appel attend la fin du premier puis trouve la commande existante.
     */
    protected function createOrder()
    {
        $idCart = (int) $this->in('id_cart');
        $lockName = 'hfm_order_cart_' . $idCart;
        $db = Db::getInstance();
        $locked = false;
        if ($idCart > 0) {
            try {
                $locked = (int) $db->getValue('SELECT GET_LOCK(\'' . pSQL($lockName) . '\', 30)', false) === 1;
            } catch (\Throwable $e) {
                $locked = false;
            }
            if (!$locked) {
                PrestaShopLogger::addLog('HFM checkout: verrou commande non obtenu, cart=' . $idCart, 2);
            }
        }
        try {
            return $this->createOrderLocked();
        } finally {
            if ($locked) {
                try {
                    $db->getValue('SELECT RELEASE_LOCK(\'' . pSQL($lockName) . '\')', false);
                } catch (\Throwable $e) {
                    // verrou libéré de toute façon à la fin de la connexion
                }
            }
        }
    }

    /**
     * [30/11/2026] Paiement ENCAISSÉ chez le prestataire mais commande NON créée : c'est un incident, pas
     * une erreur ordinaire. Avant, le bridge répondait « order_failed » sans prévenir personne : les cas
     * du 20 au 29/11 ont été trouvés à la main dans le tableau de bord Viva, jusqu'à 36 h après.
     * Journal à chaque appel, et e-mail détaillé à la boutique UNE fois par panier et par
     * transaction (le retour navigateur et le webhook échouent tous les deux).
     */
    /**
     * [02/12/2026] Alerte « commande créée sans état » : PrestaShop a planté après avoir créé la commande
     * (commande 51753 du 01/12 : aucun état, aucun paiement enregistré, aucun e-mail, repérée par hasard
     * le lendemain). E-mail à la boutique, une fois par commande ; ne bloque jamais la réponse au client.
     */
    protected function alertOrderWithoutState($idOrder, Cart $cart, $detail, $paid)
    {
        try {
            $idOrder = (int) $idOrder;
            $marker = 'HFM ALERTE commande sans état order=' . $idOrder;
            $already = (bool) Db::getInstance()->getValue(
                'SELECT 1 FROM `' . _DB_PREFIX_ . 'log` WHERE message LIKE \'' . pSQL($marker) . '%\'',
                false
            );
            PrestaShopLogger::addLog($marker . ' cart=' . (int) $cart->id . ' : ' . $detail, 3, null, 'Order', $idOrder, true);
            $to = (string) Configuration::get('PS_SHOP_EMAIL');
            if ($already || $to === '') {
                return;
            }
            $row = Db::getInstance()->getRow('SELECT reference, total_paid_tax_incl FROM `' . _DB_PREFIX_ . 'orders` WHERE id_order = ' . $idOrder, false) ?: [];
            $customer = new Customer((int) $cart->id_customer);
            $who = Validate::isLoadedObject($customer)
                ? trim($customer->firstname . ' ' . $customer->lastname) . ' — ' . $customer->email . ' (client n° ' . (int) $customer->id . ')'
                : 'inconnu';
            $tx = trim((string) $this->in('transaction_id'));
            $message = "Une commande a été créée mais elle est restée SANS ÉTAT : PrestaShop s'est arrêté avant de la terminer.\n\n"
                . 'Commande : n° ' . $idOrder . (isset($row['reference']) ? ' (' . $row['reference'] . ')' : '') . "\n"
                . 'Client : ' . $who . "\n"
                . 'Montant : ' . (isset($row['total_paid_tax_incl']) ? number_format((float) $row['total_paid_tax_incl'], 2, ',', ' ') . ' €' : 'inconnu') . "\n"
                . 'Moyen de paiement : ' . (string) $this->in('payment_method', 'non précisé') . "\n"
                . ($paid ? 'Paiement DÉJÀ ENCAISSÉ' . ($tx !== '' ? ' (transaction ' . $tx . ')' : '') . ", mais non enregistré sur la commande.\n" : '')
                . 'Erreur : ' . ($detail !== '' ? $detail : 'non précisée') . "\n\n"
                . "Le client a vu la page de confirmation mais n'a reçu aucun e-mail.\n"
                . "À faire : prévenir le développeur avant de changer l'état à la main (le paiement doit d'abord être rattaché à la commande).";
            Mail::Send(
                (int) Configuration::get('PS_LANG_DEFAULT'),
                'contact',
                'ALERTE : commande n° ' . $idOrder . ' créée sans état [no_sync]',
                ['{email}' => $to, '{message}' => Tools::nl2br(htmlspecialchars($message, ENT_QUOTES, 'UTF-8')), '{order_name}' => '-', '{attached_file}' => ''],
                $to,
                null,
                null,
                null,
                null,
                null,
                _PS_MAIL_DIR_,
                false,
                (int) $this->context->shop->id
            );
        } catch (\Throwable $e) {
            try {
                PrestaShopLogger::addLog('HFM checkout: alerte « commande sans état » non envoyée (order=' . (int) $idOrder . ') : ' . $e->getMessage(), 3);
            } catch (\Throwable $e2) {
                // rien de plus à faire
            }
        }
    }

    /**
     * [15/12/2026] Un paiement en ligne VÉRIFIÉ (retour ou notification du prestataire) arrive pour un
     * panier qui a DÉJÀ une commande. Trois cas :
     *   - la transaction est déjà portée sur la commande (retour + notification du même paiement) : rien ;
     *   - la commande attend un paiement hors ligne (virement, chèque, réapprovisionnement non payé), n'a
     *     aucun paiement enregistré, et le montant encaissé la couvre : elle passe en « Paiement accepté »
     *     avec ce paiement, et la boutique en est informée ;
     *   - tout autre cas (commande déjà payée autrement, annulée, montant insuffisant…) : rien n'est
     *     modifié, la boutique est ALERTÉE (paiement à rapprocher ou à rembourser).
     * Appelé sous le verrou du panier (createOrder) : le retour et la notification ne se croisent pas.
     *
     * @return bool|null true = commande passée en payée ; false = alerte envoyée ; null = déjà traité
     */
    protected function applyPspPaymentToExistingOrder(Order $order, Cart $cart)
    {
        $db = Db::getInstance();
        $idOrder = (int) $order->id;
        $tx = trim((string) $this->in('transaction_id'));
        $paymentName = (string) $this->in('payment_method', 'Paiement en ligne');
        $amount = (float) $this->in('amount_paid');
        $ref = pSQL((string) $order->reference);
        try {
            if ($tx !== '' && (bool) $db->getValue('SELECT 1 FROM `' . _DB_PREFIX_ . "order_payment` WHERE order_reference = '$ref' AND transaction_id = '" . pSQL($tx) . "'", false)) {
                return null;
            }
            // Paiement déjà signalé comme « à rapprocher » pour cette commande : pas de seconde alerte.
            if ((bool) $db->getValue('SELECT 1 FROM `' . _DB_PREFIX_ . "log` WHERE message LIKE '" . pSQL('HFM ALERTE paiement sur commande existante order=' . $idOrder . ' tx=' . $tx) . "%'", false)) {
                return false;
            }
            $state = (int) $db->getValue('SELECT current_state FROM `' . _DB_PREFIX_ . 'orders` WHERE id_order = ' . $idOrder, false);
            $alreadyPaid = (float) $db->getValue('SELECT COALESCE(SUM(amount), 0) FROM `' . _DB_PREFIX_ . "order_payment` WHERE order_reference = '$ref'", false);
            $total = (float) $db->getValue('SELECT total_paid_tax_incl FROM `' . _DB_PREFIX_ . 'orders` WHERE id_order = ' . $idOrder, false);
            $unpaidOutOfStock = (int) Configuration::get('PS_OS_OUTOFSTOCK_UNPAID');
            $awaiting = array_filter([(int) Configuration::get('PS_OS_BANKWIRE'), (int) Configuration::get('PS_OS_CHEQUE'), $unpaidOutOfStock]);

            if (!in_array($state, $awaiting, true) || $alreadyPaid > 0.009) {
                $this->alertPaymentOnExistingOrder($order, $cart, 'la commande n\'attend pas de paiement (déjà payée, annulée ou en cours de traitement)');
                return false;
            }
            if ($amount + 0.01 < $total) {
                $this->alertPaymentOnExistingOrder($order, $cart, 'le montant encaissé ne couvre pas le total de la commande');
                return false;
            }

            // La commande devient une commande payée en ligne.
            $previousPayment = (string) $order->payment;
            $db->update('orders', ['payment' => pSQL($paymentName)], 'id_order = ' . $idOrder);
            $order->payment = $paymentName;
            $newState = $state === $unpaidOutOfStock ? (int) Configuration::get('PS_OS_OUTOFSTOCK_PAID') : (int) Configuration::get('PS_OS_PAYMENT');
            $history = new OrderHistory();
            $history->id_order = $idOrder;
            $history->changeIdOrderState($newState, $order);
            $history->addWithemail(true);
            // Le passage à un état payé enregistre lui-même le paiement de la facture : on y porte le moyen
            // de paiement et la transaction. S'il n'en a créé aucun, on l'ajoute.
            $nb = (int) $db->getValue('SELECT COUNT(*) FROM `' . _DB_PREFIX_ . "order_payment` WHERE order_reference = '$ref'", false);
            if ($nb === 0) {
                $order->addOrderPayment($amount > 0 ? $amount : $total, $paymentName, $tx);
            } else {
                $db->update('order_payment', ['payment_method' => pSQL($paymentName), 'transaction_id' => pSQL($tx)], "order_reference = '$ref' AND (transaction_id = '' OR transaction_id IS NULL)");
            }
            // Le paiement est enregistré : la suite (doublon de paiement, information de la boutique) ne
            // doit plus pouvoir faire passer cette commande pour « non enregistrée ».
            try {
                $this->keepSinglePspPayment($order, $paymentName);
            } catch (\Throwable $e) {
                PrestaShopLogger::addLog('HFM checkout: contrôle du paiement en double impossible (commande ' . $idOrder . ') : ' . $e->getMessage(), 2, null, 'Order', $idOrder, true);
            }
            PrestaShopLogger::addLog('HFM checkout: commande ' . $idOrder . ' (' . $order->reference . ') en attente de « ' . $previousPayment . ' » payée en ligne (' . $paymentName . ', ' . $amount . ' EUR, tx=' . $tx . ') : passée en payée', 1, null, 'Order', $idOrder, true);
            $this->notifyOrderPaidOnline($order, $cart, $previousPayment, $paymentName, $amount, $tx);
            return true;
        } catch (\Throwable $e) {
            // Rien ne doit empêcher la réponse au client ; la boutique est alertée du paiement à rapprocher.
            $this->alertPaymentOnExistingOrder($order, $cart, 'erreur pendant l\'enregistrement du paiement : ' . $e->getMessage());
            return false;
        }
    }

    /** E-mail d'information : une commande en attente de virement / chèque vient d'être payée en ligne. */
    protected function notifyOrderPaidOnline(Order $order, Cart $cart, $previousPayment, $paymentName, $amount, $tx)
    {
        try {
            $to = (string) Configuration::get('PS_SHOP_EMAIL');
            if ($to === '') {
                return;
            }
            $customer = new Customer((int) $cart->id_customer);
            $who = Validate::isLoadedObject($customer)
                ? trim($customer->firstname . ' ' . $customer->lastname) . ' — ' . $customer->email . ' (client n° ' . (int) $customer->id . ')'
                : 'inconnu';
            $message = 'La commande ' . $order->reference . ' (n° ' . (int) $order->id . ') attendait un paiement par « ' . $previousPayment . " ».\n"
                . "Le client est revenu la payer en ligne : le paiement est enregistré sur la commande, qui est passée en payée.\n\n"
                . 'Client : ' . $who . "\n"
                . 'Moyen de paiement : ' . $paymentName . "\n"
                . 'Transaction : ' . $tx . "\n"
                . 'Montant encaissé : ' . number_format((float) $amount, 2, ',', ' ') . " €\n\n"
                . "Rien à faire, sauf si un virement arrive aussi pour cette commande : il serait alors à rembourser.";
            Mail::Send(
                (int) Configuration::get('PS_LANG_DEFAULT'),
                'contact',
                'Commande ' . $order->reference . ' : payée en ligne au lieu du virement [no_sync]',
                ['{email}' => $to, '{message}' => Tools::nl2br(htmlspecialchars($message, ENT_QUOTES, 'UTF-8')), '{order_name}' => (string) $order->reference, '{attached_file}' => ''],
                $to,
                null,
                null,
                null,
                null,
                null,
                _PS_MAIL_DIR_,
                false,
                (int) $this->context->shop->id
            );
        } catch (\Throwable $e) {
            // information seulement
        }
    }

    /**
     * Alerte : paiement en ligne encaissé pour un panier DÉJÀ commandé, qui n'a pas pu être porté sur la
     * commande. Journal à chaque appel, e-mail à la boutique une fois par commande et par transaction.
     */
    protected function alertPaymentOnExistingOrder(Order $order, Cart $cart, $reason)
    {
        try {
            $idOrder = (int) $order->id;
            $tx = trim((string) $this->in('transaction_id'));
            $marker = 'HFM ALERTE paiement sur commande existante order=' . $idOrder . ' tx=' . $tx;
            $already = (bool) Db::getInstance()->getValue(
                'SELECT 1 FROM `' . _DB_PREFIX_ . 'log` WHERE message LIKE \'' . pSQL($marker) . '%\'',
                false
            );
            $paid = (string) $this->in('amount_paid');
            $method = (string) $this->in('payment_method', 'paiement en ligne');
            PrestaShopLogger::addLog($marker . ' montant=' . $paid . ' : ' . $reason, 3, null, 'Order', $idOrder, true);
            $to = (string) Configuration::get('PS_SHOP_EMAIL');
            if ($already || $to === '') {
                return;
            }
            $row = Db::getInstance()->getRow(
                'SELECT o.total_paid_tax_incl, o.payment, osl.name AS etat FROM `' . _DB_PREFIX_ . 'orders` o
                 LEFT JOIN `' . _DB_PREFIX_ . 'order_state_lang` osl ON osl.id_order_state = o.current_state AND osl.id_lang = ' . (int) Configuration::get('PS_LANG_DEFAULT') . '
                 WHERE o.id_order = ' . $idOrder,
                false
            ) ?: [];
            $customer = new Customer((int) $cart->id_customer);
            $who = Validate::isLoadedObject($customer)
                ? trim($customer->firstname . ' ' . $customer->lastname) . ' — ' . $customer->email . ' (client n° ' . (int) $customer->id . ')'
                : 'inconnu';
            $message = "Un paiement en ligne a été ENCAISSÉ pour un panier qui a déjà une commande, et il n'a pas été porté sur cette commande.\n\n"
                . 'Commande : ' . $order->reference . ' (n° ' . $idOrder . ')' . "\n"
                . 'État de la commande : ' . (isset($row['etat']) ? $row['etat'] : 'inconnu') . ' — moyen de paiement : ' . (isset($row['payment']) ? $row['payment'] : 'inconnu') . "\n"
                . 'Total de la commande : ' . (isset($row['total_paid_tax_incl']) ? number_format((float) $row['total_paid_tax_incl'], 2, ',', ' ') . ' €' : 'inconnu') . "\n"
                . 'Client : ' . $who . "\n"
                . 'Paiement reçu : ' . $method . ', ' . ($paid !== '' ? number_format((float) $paid, 2, ',', ' ') . ' €' : 'montant non communiqué') . ', transaction ' . $tx . "\n"
                . 'Raison : ' . $reason . ".\n\n"
                . "À faire : rapprocher ce paiement de la commande, ou le rembourser s'il fait double emploi.";
            Mail::Send(
                (int) Configuration::get('PS_LANG_DEFAULT'),
                'contact',
                'ALERTE : paiement en ligne reçu pour la commande ' . $order->reference . ', non enregistré [no_sync]',
                ['{email}' => $to, '{message}' => Tools::nl2br(htmlspecialchars($message, ENT_QUOTES, 'UTF-8')), '{order_name}' => (string) $order->reference, '{attached_file}' => ''],
                $to,
                null,
                null,
                null,
                null,
                null,
                _PS_MAIL_DIR_,
                false,
                (int) $this->context->shop->id
            );
        } catch (\Throwable $e) {
            try {
                PrestaShopLogger::addLog('HFM checkout: alerte « paiement sur commande existante » non envoyée (order=' . (int) $order->id . ') : ' . $e->getMessage(), 3);
            } catch (\Throwable $e2) {
                // rien de plus à faire
            }
        }
    }

    protected function alertPaidWithoutOrder(Cart $cart, $error, $detail = '')
    {
        try {
            $tx = trim((string) $this->in('transaction_id'));
            $marker = 'HFM ALERTE paiement encaissé sans commande cart=' . (int) $cart->id . ' tx=' . $tx;
            $already = (bool) Db::getInstance()->getValue(
                'SELECT 1 FROM `' . _DB_PREFIX_ . 'log` WHERE message LIKE \'' . pSQL($marker) . '%\' AND date_add >= DATE_SUB(NOW(), INTERVAL 1 DAY)',
                false
            );
            $paid = (string) $this->in('amount_paid');
            $method = (string) $this->in('payment_method', 'paiement en ligne');
            // Sévérité 3 : PrestaShop envoie déjà un e-mail générique par ligne de sévérité 4 (PS_LOGS_BY_EMAIL) ;
            // le retour, le webhook et ses nouveaux essais en produiraient une rafale. L'alerte détaillée suffit.
            PrestaShopLogger::addLog($marker . ' montant=' . $paid . ' erreur=' . $error . ' : ' . $detail, 3, null, 'Cart', (int) $cart->id, true);
            if ($already) {
                return;
            }
            $to = (string) Configuration::get('PS_SHOP_EMAIL');
            if ($to === '') {
                return;
            }
            $customer = new Customer((int) $cart->id_customer);
            $who = Validate::isLoadedObject($customer)
                ? trim($customer->firstname . ' ' . $customer->lastname) . ' — ' . $customer->email . ' (client n° ' . (int) $customer->id . ')'
                : 'inconnu';
            $total = '';
            try {
                $total = number_format((float) $cart->getOrderTotal(true, Cart::BOTH), 2, ',', ' ') . ' €';
            } catch (\Throwable $e) {
                $total = 'non calculable';
            }
            $message = "Un paiement a été ENCAISSÉ mais la commande n'a pas pu être créée.\n\n"
                . 'Panier : n° ' . (int) $cart->id . "\n"
                . 'Client : ' . $who . "\n"
                . 'Moyen de paiement : ' . $method . "\n"
                . 'Transaction : ' . $tx . "\n"
                . 'Montant encaissé : ' . ($paid !== '' ? number_format((float) $paid, 2, ',', ' ') . ' €' : 'non communiqué') . "\n"
                . 'Total du panier : ' . $total . "\n"
                . 'Erreur : ' . $error . ($detail !== '' ? ' — ' . $detail : '') . "\n\n"
                . "Le site a indiqué au client que son paiement est bien reçu et qu'il ne doit pas payer une seconde fois.\n"
                . "À faire : créer la commande depuis le back-office à partir de ce panier, ou rembourser le client.";
            Mail::Send(
                (int) Configuration::get('PS_LANG_DEFAULT'),
                'contact',
                'ALERTE : paiement encaissé sans commande (panier n° ' . (int) $cart->id . ') [no_sync]',
                ['{email}' => $to, '{message}' => Tools::nl2br(htmlspecialchars($message, ENT_QUOTES, 'UTF-8')), '{order_name}' => '-', '{attached_file}' => ''],
                $to,
                null,
                null,
                null,
                null,
                null,
                _PS_MAIL_DIR_,
                false,
                (int) $this->context->shop->id
            );
        } catch (\Throwable $e) {
            try {
                PrestaShopLogger::addLog('HFM checkout: alerte « paiement sans commande » non envoyée (cart=' . (int) $cart->id . ') : ' . $e->getMessage(), 3);
            } catch (\Throwable $e2) {
                // rien de plus à faire
            }
        }
    }

    /**
     * [30/11/2026] Contrôle du RPPS au moment de la commande : numéro toujours présent dans l'Annuaire
     * Santé ? profession admise ? Sinon : journal + e-mail à la boutique (une fois par commande).
     * [10/12/2026] Le tunnel bloque désormais AVANT le paiement (rppsStatus). Ce contrôle après création
     * ne sert plus que de filet : commande déjà encaissée créée malgré un numéro absent ou refusé.
     */
    /** Problème détecté sur le RPPS d'une commande (texte), ou chaîne vide s'il est en règle. */
    protected function rppsProblem($rpps)
    {
        $rpps = preg_replace('/\s+/', '', (string) $rpps);
        if ($rpps === '') {
            return "Aucun numéro RPPS n'est enregistré pour cette commande.";
        }
        if (!$this->isValidRpps($rpps)) {
            return "Le numéro enregistré ($rpps) n'est pas un numéro RPPS valide (11 chiffres).";
        }
        if (!$this->rppsRegistryUsable()) {
            return '';
        }
        $info = $this->rppsRegistryInfo($rpps);
        if (!$info) {
            return "Le numéro RPPS $rpps n'a PAS été trouvé dans l'Annuaire Santé (praticien radié, ou numéro erroné).";
        }
        if (!in_array(trim((string) $info['profession']), $this->allowedRppsProfessions(), true)) {
            return "Le numéro RPPS $rpps est celui d'un(e) « " . trim((string) $info['profession']) . ' » (' . trim($info['prenom'] . ' ' . $info['nom'])
                . '), profession non admise pour les produits soumis à RPPS.';
        }
        return '';
    }

    protected function recheckRppsForOrder(Order $order, Customer $customer, $rpps)
    {
        try {
            $problem = $this->rppsProblem($rpps);
            if ($problem === '') {
                return;
            }
            PrestaShopLogger::addLog('HFM RPPS: à vérifier, commande ' . (int) $order->id . ' — ' . $problem, 2, null, 'Order', (int) $order->id, true);
            $to = (string) Configuration::get('PS_SHOP_EMAIL');
            if ($to === '') {
                return;
            }
            $message = 'Commande ' . $order->reference . ' (n° ' . (int) $order->id . ") : RPPS à vérifier avant expédition.\n\n"
                . $problem . "\n\n"
                . 'Client : ' . trim($customer->firstname . ' ' . $customer->lastname) . ' — ' . $customer->email . ' (client n° ' . (int) $customer->id . ")\n\n"
                . "La commande n'a pas été bloquée. Le détail est dans le bloc « Déclaration professionnelle » de la fiche commande, où le numéro peut être corrigé.";
            Mail::Send(
                (int) Configuration::get('PS_LANG_DEFAULT'),
                'contact',
                'RPPS à vérifier : commande ' . $order->reference . ' [no_sync]',
                ['{email}' => $to, '{message}' => Tools::nl2br(htmlspecialchars($message, ENT_QUOTES, 'UTF-8')), '{order_name}' => (string) $order->reference, '{attached_file}' => ''],
                $to,
                null,
                null,
                null,
                null,
                null,
                _PS_MAIL_DIR_,
                false,
                (int) $this->context->shop->id
            );
        } catch (\Throwable $e) {
            // jamais bloquant pour la commande
        }
    }

    protected function createOrderLocked()
    {
        // Chemin PSP ENCAISSÉ (retours/webhook Viva/PayPal/Amazon) : identifié par `paid==1` ET un
        // `transaction_id` non vide. Ce couple ne peut PROVENIR que d'une route serveur qui a déjà
        // revérifié l'encaissement chez le PSP (bridgePost direct), JAMAIS du tunnel client :
        // app/api/checkout/route.ts retire `paid` et `transaction_id` du corps. On n'exige donc pas
        // l'appartenance du panier pour ce chemin — sinon le webhook (sans id_customer ni cart_token)
        // ne pourrait plus créer la commande -> risque « client débité, aucune commande ».
        // Le tunnel client (paid absent) conserve, lui, le gate anti-IDOR complet.
        $isPaidPsp = ((int) $this->in('paid') === 1 && trim((string) $this->in('transaction_id')) !== '');
        $cart = $this->loadCart(!$isPaidPsp);
        // [04/12/2026] Langue de la commande = langue du client au moment de commander (`locale`, posée
        // par les routes du front : page du tunnel, ou langue scellée dans le paiement pour les retours
        // et notifications Viva / PayPal / Amazon). Couvre les paniers créés avant ce correctif, tous
        // en français : la confirmation et la facture partent dans la langue du client.
        $orderIso = Tools::strtolower(trim((string) $this->in('locale')));
        if (preg_match('/^[a-z]{2}$/', $orderIso)) {
            $orderLang = (int) Db::getInstance()->getValue(
                'SELECT id_lang FROM `' . _DB_PREFIX_ . 'lang` WHERE iso_code = \'' . pSQL($orderIso) . '\' AND active = 1',
                false
            );
            if ($orderLang > 0 && (int) $cart->id_lang !== $orderLang && !(int) Order::getIdByCartId((int) $cart->id)) {
                $cart->id_lang = $orderLang;
                $cart->update();
            }
        }
        if (!$cart->id_customer || !$cart->id_address_delivery || !$cart->id_carrier) {
            if ($isPaidPsp) {
                $this->alertPaidWithoutOrder($cart, 'cart_incomplete', 'client, adresse ou transporteur manquant sur le panier');
                return ['error' => 'cart_incomplete', 'detail' => 'client, adresse et transporteur requis', '__http' => 500];
            }
            return ['error' => 'cart_incomplete', 'detail' => 'client, adresse et transporteur requis'];
        }
        // Produits interdits à la vente dans le pays de livraison (blockproductsbycountry).
        // Pas sur le chemin PSP déjà encaissé : on ne refuse jamais une commande payée (traitée en BO).
        if (!$isPaidPsp) {
            $deliveryCountry = (int) (new Address((int) $cart->id_address_delivery))->id_country;
            foreach ($cart->getProducts() as $p) {
                if (HfmCountryRules::isBlocked((int) $p['id_product'], $deliveryCountry)) {
                    return ['error' => 'blocked_country', 'detail' => (string) $p['name']];
                }
                // [30/11/2026] Produit désactivé / retiré de la vente depuis son ajout au panier.
                if (!$this->productOnSale((int) $p['id_product'])) {
                    return ['error' => 'blocked_country', 'detail' => (string) $p['name']];
                }
            }
        } else {
            // Commande déjà encaissée : jamais refusée, mais signalée si un produit n'est plus en vente.
            foreach ($cart->getProducts() as $p) {
                if (!$this->productOnSale((int) $p['id_product'])) {
                    PrestaShopLogger::addLog('HFM checkout: commande encaissée contenant un produit désactivé (' . (int) $p['id_product'] . ' ' . $p['name'] . '), cart=' . (int) $cart->id, 3, null, 'Cart', (int) $cart->id, true);
                }
            }
        }

        // Pays de livraison fermé en back-office : plus de commande (une commande DÉJÀ PAYÉE n'est
        // jamais refusée : elle est créée et tracée pour traitement en BO).
        if ($this->deliveryCountryClosed($cart)) {
            if (!$isPaidPsp) {
                return ['error' => 'country_closed'];
            }
            PrestaShopLogger::addLog('HFM checkout: commande payée vers un pays fermé, cart=' . (int) $cart->id, 2);
        }

        // Relais GLS : un point relais doit être choisi (le module GLS en fait l'adresse de livraison).
        if (!$isPaidPsp && HfmGlsRelay::isRelayCarrier((int) $cart->id_carrier) && !HfmGlsRelay::selected($cart)) {
            return ['error' => 'gls_relay_required'];
        }

        // Produits réservés aux pros : règle du pays de livraison (lib/pro_rules.php).
        $proRule = HfmProRules::cartRule($cart)['rule'];
        if ($proRule === HfmProRules::RULE_FORBIDDEN || $proRule === HfmProRules::RULE_DECLARATION || $proRule === HfmProRules::RULE_MEDICAL) {
            if ($proRule === HfmProRules::RULE_FORBIDDEN) {
                $missing = 'pro_forbidden';
            } elseif ($proRule === HfmProRules::RULE_MEDICAL) {
                // Numéro de médecin + case cochée, enregistrés par l'action pro-medical.
                $missing = HfmProRules::medicalForCart((int) $cart->id) === null ? 'pro_medical_required' : '';
            } else {
                $missing = HfmProRules::declarationForCart((int) $cart->id) === null ? 'pro_declaration_required' : '';
            }
            if ($missing !== '') {
                // Jamais de refus sur une commande déjà encaissée : tracée pour contrôle en BO.
                if (!$isPaidPsp) {
                    return ['error' => $missing];
                }
                PrestaShopLogger::addLog('HFM checkout: commande encaissée sans ' . $missing . ', cart=' . (int) $cart->id, 2);
            }
        }

        // Contrôle RPPS (pays à règle « rpps », la France) : si le panier contient un produit réservé aux
        // praticiens, un numéro RPPS est OBLIGATOIRE et il est VÉRIFIÉ dans l'Annuaire Santé (présent,
        // profession admise). [10/12/2026] Règle rappelée par le client après la commande 51778 : avant,
        // une attestation sur l'honneur sans numéro suffisait, et un numéro absent de l'annuaire passait.
        $orderRpps = '';
        if ($proRule === HfmProRules::RULE_RPPS) {
            $idCust = (int) $cart->id_customer;
            $sentRpps = preg_replace('/\s+/', '', (string) $this->in('rpps'));
            if ($sentRpps !== '' && $this->rppsStatus($sentRpps) === 'ok') {
                $this->setCustomerRpps($idCust, $sentRpps);
            }
            // Numéro retenu : celui du compte, sinon celui mémorisé pour cet e-mail (commande en invité).
            $proData = $this->resolveProData($idCust);
            $orderRpps = (string) $proData['rpps'];
            $rppsState = $orderRpps === '' ? 'rpps_required' : $this->rppsStatus($orderRpps);
            // Le client vient de saisir un numéro refusé : c'est ce refus-là qu'on lui explique.
            if ($rppsState !== 'ok' && $sentRpps !== '') {
                $rppsState = $this->rppsStatus($sentRpps);
            }
            if ($rppsState !== 'ok') {
                // [30/11/2026] Comme pour les autres contrôles : jamais de refus sur une commande DÉJÀ
                // encaissée (sinon : client débité, aucune commande). Elle est créée, tracée, et la boutique
                // est alertée par e-mail (recheckRppsForOrder) avant d'expédier.
                if (!$isPaidPsp) {
                    return ['error' => $rppsState, 'detail' => 'numéro RPPS (11 chiffres) présent dans l\'Annuaire Santé requis'];
                }
                PrestaShopLogger::addLog('HFM checkout: commande encaissée sans RPPS vérifié (' . $rppsState . '), cart=' . (int) $cart->id, 3);
            }
        }
        // Idempotence : si une commande existe déjà pour ce panier (ex. retour + webhook), on la renvoie.
        $existingId = (int) Order::getIdByCartId((int) $cart->id);
        if ($existingId) {
            $existing = new Order($existingId);
            // [15/12/2026] Paiement en ligne VÉRIFIÉ reçu pour un panier déjà commandé : on ne se contente
            // plus de renvoyer la commande. Cas de la GUOVSKESJ (09/12) : commande passée par virement,
            // puis le client est revenu payer le même panier par carte ; les 95,12 € encaissés chez Viva
            // n'ont jamais été portés sur la commande, restée « en attente de virement », sans alerte.
            $paidNow = null;
            if ($isPaidPsp && Validate::isLoadedObject($existing)) {
                $paidNow = $this->applyPspPaymentToExistingOrder($existing, $cart);
            }
            // État relu en base : l'objet peut venir du cache et ignorer le changement qui vient d'être fait.
            $stateNow = (int) Db::getInstance()->getValue('SELECT current_state FROM `' . _DB_PREFIX_ . 'orders` WHERE id_order = ' . $existingId, false);
            $isPaid = $paidNow === true
                || in_array($stateNow, [(int) Configuration::get('PS_OS_PAYMENT'), (int) Configuration::get('PS_OS_OUTOFSTOCK_PAID')], true);
            return [
                'ok' => true,
                'id_order' => $existingId,
                'reference' => $existing->reference,
                'total_paid' => (float) $existing->total_paid,
                'paid' => $isPaid,
                'already' => true,
                'payment_instructions' => $isPaid ? null : $this->paymentInstructions(),
            ];
        }
        // Un paiement PSP ne valide qu'UNE commande : un identifiant de transaction déjà rattaché à la
        // commande d'un AUTRE panier (retour PSP rejoué sur un autre panier) est refusé. Le même panier
        // est déjà couvert par l'idempotence ci-dessus (retour + webhook simultanés).
        if ($isPaidPsp) {
            $usedBy = (int) Db::getInstance()->getValue(
                'SELECT o.id_order FROM `' . _DB_PREFIX_ . 'order_payment` op
                 INNER JOIN `' . _DB_PREFIX_ . 'orders` o ON o.reference = op.order_reference
                 WHERE op.transaction_id = \'' . pSQL(trim((string) $this->in('transaction_id'))) . '\'
                   AND o.id_cart <> ' . (int) $cart->id
            );
            if ($usedBy) {
                PrestaShopLogger::addLog('HFM checkout: transaction PSP déjà utilisée par la commande ' . $usedBy . ', refusée pour cart=' . (int) $cart->id, 3);
                return ['error' => 'transaction_already_used'];
            }
        }

        $customer = new Customer((int) $cart->id_customer);
        // Passerelle de paiement headless = ce module lui-même (commande rattachée à "hfmstorefront").
        $paymentModule = Module::getInstanceByName('hfmstorefront');
        if (!$paymentModule || !($paymentModule instanceof PaymentModule)) {
            // Repli si le module n'est pas (encore) une passerelle de paiement valide.
            $paymentModule = Module::getInstanceByName('ps_wirepayment');
            if (!$paymentModule || !($paymentModule instanceof PaymentModule)) {
                $paymentModule = Module::getInstanceByName('ps_checkpayment');
            }
        }
        if (!$paymentModule || !($paymentModule instanceof PaymentModule)) {
            if ($isPaidPsp) {
                $this->alertPaidWithoutOrder($cart, 'no_payment_module', 'passerelle de paiement indisponible');
                return ['error' => 'no_payment_module', 'detail' => 'passerelle de paiement indisponible', '__http' => 500];
            }
            return ['error' => 'no_payment_module', 'detail' => 'passerelle de paiement indisponible'];
        }
        $total = (float) $cart->getOrderTotal(true, Cart::BOTH);
        $paymentName = (string) $this->in('payment_method', 'Headless (' . $paymentModule->name . ')');
        // "Paiement accepté" UNIQUEMENT si l'encaissement a été confirmé côté serveur (flag `paid`
        // + `transaction_id` PSP, posés par les retours vérifiés qui appellent le bridge en direct ;
        // le tunnel client filtre ces deux champs -> commande "en préparation"). ET garde-fou anti
        // « payer 50 recevoir 500 » : le montant réellement encaissé (`amount_paid`, EN EUROS,
        // transmis par le retour PSP) DOIT couvrir le total du panier. Sinon la commande est créée
        // en « Erreur de paiement » (traçable/remboursable) au lieu de « Paiement accepté ».
        // `amount_paid` absent (retour pas encore mis à jour) -> comportement antérieur conservé +
        // journalisation : on ne casse rien au déploiement, et seules des routes serveur de
        // confiance peuvent atteindre ce chemin (le tunnel client ne peut pas envoyer `paid`).
        if ($isPaidPsp) {
            $amountPaidRaw = $this->in('amount_paid');
            if ($amountPaidRaw === null || $amountPaidRaw === '') {
                $orderState = (int) Configuration::get('PS_OS_PAYMENT');
                PrestaShopLogger::addLog('HFM checkout: paiement PSP sans amount_paid (garde-fou montant inactif), cart=' . (int) $cart->id, 2);
            } elseif ((float) $amountPaidRaw + 0.01 >= $total) {
                $orderState = (int) Configuration::get('PS_OS_PAYMENT');
            } else {
                $orderState = (int) Configuration::get('PS_OS_ERROR');
                PrestaShopLogger::addLog('HFM checkout: montant encaisse ' . (float) $amountPaidRaw . ' EUR < total panier ' . $total . ' EUR -> Erreur de paiement, cart=' . (int) $cart->id, 3);
            }
        } else {
            // Paiement HORS LIGNE (virement / chèque) : rien n'est encaissé. On utilise les états
            // natifs « En attente de virement » / « En attente du paiement par chèque » (paid=0,
            // invoice=0) comme l'ancien site, au lieu de « En cours de préparation » (paid=1,
            // invoice=1) qui émettait une facture et un OrderPayment du total sans aucun encaissement.
            // Ces états envoient aussi le mail natif bankwire/cheque avec les coordonnées de paiement.
            $offline = $this->offlineOrderState($paymentName);
            $orderState = $offline['state'];
            $mailVars = $offline['mail_vars'];
        }
        // [30/11/2026] Garde-fou : la clé du panier doit être celle de SON client. validateOrder la compare
        // à la clé passée en paramètre et refuse la commande sinon. Elle pouvait diverger quand le panier
        // avait changé de client (début en invité puis connexion). On réaligne : $customer vient déjà de
        // $cart->id_customer, et l'appartenance du panier est contrôlée en amont (loadCart, vérification
        // du paiement chez le prestataire). Couvre aussi les paniers déjà ouverts dans cet état.
        if (Validate::isLoadedObject($customer) && (string) $cart->secure_key !== (string) $customer->secure_key) {
            PrestaShopLogger::addLog('HFM checkout: clé du panier réalignée sur son client avant commande (cart=' . (int) $cart->id . ', client=' . (int) $customer->id . ')', 2, null, 'Cart', (int) $cart->id, true);
            Db::getInstance()->update('cart', ['secure_key' => pSQL((string) $customer->secure_key)], 'id_cart = ' . (int) $cart->id);
            $cart->secure_key = (string) $customer->secure_key;
        }
        // [02/12/2026] Pays du contexte = pays de LIVRAISON pendant la création de la commande. Le pont
        // y met d'ordinaire le pays où se trouve le visiteur (son adresse IP), pour les prix affichés.
        // Or PrestaShop refuse de terminer une commande quand ce pays est désactivé en back-office — et
        // il ne le vérifie qu'APRÈS avoir créé la commande : elle reste alors sans état, sans paiement
        // enregistré et sans e-mail (commande 51753 du 01/12 : cliente aux États-Unis, pays désactivé,
        // livrée en République dominicaine, payée par Amazon Pay). Le pays de livraison, lui, a déjà
        // été contrôlé plus haut ; s'il est fermé (commande déjà encaissée), on prend le pays par défaut.
        $orderCountry = new Country((int) (new Address((int) $cart->id_address_delivery))->id_country, (int) $cart->id_lang);
        if (!Validate::isLoadedObject($orderCountry) || !$orderCountry->active) {
            $orderCountry = new Country((int) Configuration::get('PS_COUNTRY_DEFAULT'), (int) $cart->id_lang);
        }
        if (Validate::isLoadedObject($orderCountry) && $orderCountry->active) {
            $this->context->country = $orderCountry;
        }
        try {
            $paymentModule->validateOrder(
                (int) $cart->id,
                $orderState,
                $total,
                $paymentName,
                null,
                isset($mailVars) ? $mailVars : [],
                (int) $cart->id_currency,
                false,
                $customer->secure_key
            );
        } catch (\Throwable $e) {
            // Un module greffé sur la validation (hook actionValidateOrder…) peut planter APRÈS la
            // création de la commande : elle existe alors bel et bien. On ne renvoie pas d'erreur au
            // client dans ce cas (il repaierait / recommanderait), on journalise.
            if (!(int) Order::getIdByCartId((int) $cart->id)) {
                // Paiement DÉJÀ ENCAISSÉ et aucune commande : incident, l'équipe est alertée.
                if ($isPaidPsp) {
                    $this->alertPaidWithoutOrder($cart, 'order_failed', $e->getMessage());
                    return ['error' => 'order_failed', 'detail' => $e->getMessage(), '__http' => 500];
                }
                return ['error' => 'order_failed', 'detail' => $e->getMessage()];
            }
            PrestaShopLogger::addLog('HFM checkout: erreur après création de la commande (cart=' . (int) $cart->id . ') : ' . $e->getMessage(), 3);
            $afterCreateError = $e->getMessage();
        }
        $idOrder = (int) $paymentModule->currentOrder ?: (int) Order::getIdByCartId((int) $cart->id);
        $order = new Order($idOrder);
        // [02/12/2026] Commande créée mais restée SANS ÉTAT (PrestaShop a planté après l'avoir créée, cas
        // de la 51753) : ni paiement enregistré, ni e-mail, et rien ne le signale en back-office.
        // L'équipe est alertée tout de suite. État relu en base (l'objet peut venir du cache).
        if ($idOrder && (int) Db::getInstance()->getValue('SELECT current_state FROM `' . _DB_PREFIX_ . 'orders` WHERE id_order = ' . $idOrder, false) === 0) {
            $this->alertOrderWithoutState($idOrder, $cart, isset($afterCreateError) ? $afterCreateError : '', $isPaidPsp);
        }

        // Trace l'identifiant de transaction PSP (Viva) sur le paiement de la commande
        // -> visible en BO et nécessaire pour les remboursements.
        $transactionId = (string) $this->in('transaction_id');
        if ($transactionId !== '') {
            foreach (OrderPayment::getByOrderReference($order->reference) as $payment) {
                $payment->transaction_id = $transactionId;
                $payment->update();
            }
        }

        // Paiement PSP : PrestaShop enregistre parfois DEUX fois l'encaissement (validateOrder ajoute un
        // paiement, puis le passage à l'état payé en ajoute un second pour le « reste à payer » de la
        // facture). Constaté le 17/11 sur la 1re commande Viva réelle : 2 x 11,67 €, « payé » 23,34 €.
        if ($isPaidPsp && Validate::isLoadedObject($order)) {
            $this->keepSinglePspPayment($order, $paymentName);
        }

        // Journal « déclaration professionnelle » de la commande (affiché en BO).
        if ($proRule !== HfmProRules::RULE_NONE) {
            HfmProRules::recordForOrder($cart, $idOrder, $proRule, $orderRpps, ['ip' => $this->in('client_ip'), 'lang' => $this->in('locale')]);
        }
        // [30/11/2026] Le RPPS est REVÉRIFIÉ dans l'Annuaire Santé à chaque commande, même s'il vient du
        // compte ou d'une commande précédente (demande client : praticien radié entre-temps). La commande
        // n'est pas bloquée : la boutique est alertée et contrôle avant d'expédier.
        if ($proRule === HfmProRules::RULE_RPPS && Validate::isLoadedObject($order)) {
            $this->recheckRppsForOrder($order, $customer, $orderRpps);
        }

        // Rattachement "pro" (RPPS / attestation / justificatif) :
        //  - CLIENT CONNECTÉ : reste sur son compte (réutilisable d'une commande à l'autre) ;
        //  - INVITÉ (compte éphémère) : on DÉPLACE les données sur la COMMANDE.
        if ($customer->is_guest) {
            // Résolution compte + mémorisation par email (l'invité a pu valider lors d'une commande précédente).
            $d = $this->resolveProData((int) $customer->id, $customer->email);
            if ($d['attestation'] || $d['pro_doc'] !== '' || $d['rpps'] !== '') {
                $this->setOrderProDoc($idOrder, $d['rpps'], (int) $d['attestation'], $d['pro_doc']);
                $this->deleteCustomerProRow((int) $customer->id);
                // (La mémorisation PAR EMAIL est conservée : prochaine commande même email = sans friction.)
            }
        }

        // [30/11/2026] Fiches clients en double (lib/customer_merge.php). La commande vient d'être créée :
        //  - une fiche masquée lors d'une fusion précédente qui repasse commande redevient visible ;
        //  - commande passée en invité alors qu'un COMPTE existe avec le même e-mail ET le même nom :
        //    commande, panier et adresses sont rattachés au compte, la fiche invitée est masquée.
        // Jamais bloquant : la commande existe déjà.
        try {
            if ((int) $customer->deleted === 1) {
                Db::getInstance()->update('customer', ['deleted' => 0], 'id_customer = ' . (int) $customer->id);
            }
            if ($customer->is_guest) {
                require_once _PS_MODULE_DIR_ . 'hfmstorefront/lib/customer_merge.php';
                $idAccount = HfmCustomerMerge::accountIdForEmail($customer->email);
                if ($idAccount && HfmCustomerMerge::planOne((int) $customer->id, $idAccount, 'commande')) {
                    $merge = HfmCustomerMerge::execute(false, (int) $customer->id);
                    if (empty($merge['applique'])) {
                        PrestaShopLogger::addLog('HFM fusion client: échec pour la fiche ' . (int) $customer->id . ' (commande ' . $idOrder . ') : ' . (isset($merge['erreur']) ? $merge['erreur'] : 'restes'), 2);
                    }
                }
            }
        } catch (\Throwable $e) {
            try {
                PrestaShopLogger::addLog('HFM fusion client: erreur (commande ' . $idOrder . ') : ' . $e->getMessage(), 2);
            } catch (\Throwable $e2) {
                // rien de plus
            }
        }

        return [
            'ok' => true,
            'id_order' => $idOrder,
            'reference' => $order->reference,
            'total_paid' => (float) $order->total_paid,
            'paid' => $this->orderIsPaid($order),
            'transaction_id' => $transactionId,
            'rpps' => $orderRpps,
            // Coordonnées de paiement hors-ligne (virement / chèque) : renvoyées UNIQUEMENT pour une
            // commande NON encaissée (le client doit encore régler). Le front les affiche sur l'écran
            // de confirmation puisque, la commande étant rattachée à hfmstorefront, l'email natif
            // « coordonnées bancaires » de ps_wirepayment ne se déclenche pas.
            'payment_instructions' => $this->orderIsPaid($order) ? null : $this->paymentInstructions(),
        ];
    }

    /**
     * Coordonnées de paiement HORS-LIGNE, LUES AU RUNTIME depuis la configuration PrestaShop
     * (modules natifs ps_wirepayment / ps_checkpayment) — JAMAIS codées en dur, pour survivre à
     * un ré-import de la boutique. Le front choisit le bloc à afficher selon le moyen retenu.
     */
    protected function paymentInstructions()
    {
        return [
            'wire' => [
                'owner' => (string) Configuration::get('BANK_WIRE_OWNER'),
                'details' => (string) Configuration::get('BANK_WIRE_DETAILS'),
                'address' => (string) Configuration::get('BANK_WIRE_ADDRESS'),
                'reservation_days' => (int) Configuration::get('BANK_WIRE_RESERVATION_DAYS'),
            ],
            'cheque' => [
                'payee' => (string) Configuration::get('CHEQUE_NAME'),
                'address' => (string) Configuration::get('CHEQUE_ADDRESS'),
            ],
        ];
    }

    /**
     * La commande est-elle réellement ENCAISSÉE (argent capté par le PSP) ?
     *
     * Sert au front à ne déclencher la conversion Google Ads que sur du CA réel — parité avec
     * l'ancien module `gadwordstracking` qui ne taguait que si `$oOrder->valid` (virement/chèque
     * = état d'attente non logable = jamais de conversion). ATTENTION : ici on ne peut PAS se fier
     * à `$order->valid` ni au flag `paid` de l'état : ce contrôleur place les commandes non
     * encaissées en PS_OS_PREPARATION, qui est logable ET paid=1 dans PrestaShop. On compare donc
     * explicitement à l'état « Paiement accepté ».
     */
    /**
     * Ne garde qu'UN paiement quand les paiements enregistrés dépassent le total de la commande
     * (doublon créé par PrestaShop pendant la validation). Garde celui au libellé du moyen de paiement
     * (« Carte bancaire (Viva Wallet) »), le rattache aux factures et remet le montant encaissé au bon
     * chiffre. Ne touche à rien si les montants sont cohérents.
     */
    protected function keepSinglePspPayment(Order $order, $paymentName)
    {
        // Tableau ou collection selon la version : iterator_to_array() n'accepte un tableau qu'à partir de PHP 8.2.
        $payments = OrderPayment::getByOrderReference($order->reference);
        $payments = is_array($payments) ? array_values($payments) : iterator_to_array($payments, false);
        if (count($payments) < 2) {
            return;
        }
        $sum = 0.0;
        foreach ($payments as $p) {
            $sum += (float) $p->amount;
        }
        if ($sum <= (float) $order->total_paid_tax_incl + 0.01) {
            return;
        }
        $keep = null;
        foreach ($payments as $p) {
            if ((string) $p->payment_method === (string) $paymentName) {
                $keep = $p;
                break;
            }
        }
        $keep = $keep ?: reset($payments);
        $db = Db::getInstance();
        foreach ($payments as $p) {
            if ((int) $p->id === (int) $keep->id) {
                continue;
            }
            $db->delete('order_invoice_payment', 'id_order_payment = ' . (int) $p->id);
            $p->delete();
        }
        foreach ($order->getInvoicesCollection() as $invoice) {
            $linked = (int) $db->getValue('SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'order_invoice_payment`
                WHERE id_order_invoice = ' . (int) $invoice->id . ' AND id_order_payment = ' . (int) $keep->id);
            if (!$linked) {
                $db->insert('order_invoice_payment', [
                    'id_order_invoice' => (int) $invoice->id,
                    'id_order_payment' => (int) $keep->id,
                    'id_order' => (int) $order->id,
                ]);
            }
        }
        Cache::clean('order_invoice_paid_*');
        $order->total_paid_real = (float) $keep->amount;
        $order->update();
        PrestaShopLogger::addLog('HFM checkout: paiement en double retiré (commande ' . (int) $order->id . ', ' . (count($payments) - 1) . ' ligne(s))', 1, null, 'Order', (int) $order->id, true);
    }

    /**
     * État initial + variables d'email d'une commande payée HORS LIGNE.
     * `payment_method` vient du front (valeurs internes FR « Virement bancaire » / « Chèque »,
     * cf. CheckoutClient PAYMENTS). Tout autre libellé hors ligne est traité comme un virement
     * (jamais comme « payé »). Repli sur PS_OS_PREPARATION seulement si l'état natif n'existe pas.
     */
    protected function offlineOrderState($paymentName)
    {
        $isCheque = in_array(Tools::strtolower(trim((string) $paymentName)), ['chèque', 'cheque'], true);
        if ($isCheque) {
            $state = (int) Configuration::get('PS_OS_CHEQUE');
            $address = (string) Configuration::get('CHEQUE_ADDRESS');
            $vars = [
                '{check_name}' => (string) Configuration::get('CHEQUE_NAME'),
                '{check_address}' => $address,
                '{check_address_html}' => str_replace("\n", '<br />', $address),
            ];
        } else {
            $state = (int) Configuration::get('PS_OS_BANKWIRE');
            $vars = [
                '{bankwire_owner}' => (string) Configuration::get('BANK_WIRE_OWNER'),
                '{bankwire_details}' => nl2br((string) Configuration::get('BANK_WIRE_DETAILS')),
                '{bankwire_address}' => nl2br((string) Configuration::get('BANK_WIRE_ADDRESS')),
            ];
        }
        if ($state <= 0) {
            $state = (int) Configuration::get('PS_OS_PREPARATION');
        }
        return ['state' => $state, 'mail_vars' => $vars];
    }

    protected function orderIsPaid(Order $order)
    {
        $paidState = (int) Configuration::get('PS_OS_PAYMENT');
        return $paidState > 0 && (int) $order->getCurrentState() === $paidState;
    }

    /**
     * Remboursement côté PrestaShop : passe la commande en état remboursé.
     * (Le remboursement réel chez Viva est fait par Next via l'API acquiring ; ici on
     *  reflète l'état dans PS.) id_order imposé/contrôlé par l'appelant serveur.
     */
    protected function refundOrder()
    {
        $idOrder = (int) $this->in('id_order');
        $order = new Order($idOrder);
        if (!Validate::isLoadedObject($order)) {
            return ['error' => 'order_not_found'];
        }
        $state = (int) (Configuration::get('PS_OS_REFUND') ?: 0);
        if ($state) {
            $history = new OrderHistory();
            $history->id_order = $idOrder;
            $history->changeIdOrderState($state, $idOrder);
            $history->addWithemail();
        }
        return ['ok' => true, 'id_order' => $idOrder, 'state' => $state];
    }
}
