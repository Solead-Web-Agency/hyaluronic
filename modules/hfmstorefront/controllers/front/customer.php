<?php
/**
 * Endpoint client headless : authentification, inscription, profil, adresses.
 * Appelé serveur-à-serveur par le backend Next.js (en-tête X-Storefront-Token).
 *   POST {action:login,    email, password}
 *   POST {action:register, email, password, firstname, lastname, id_lang?}
 *   POST {action:forgot-password, email, reset_url_base?}   -> { sent:true } (réponse non-oracle)
 *   POST {action:reset-password, id_customer|email, reset_token, password} -> { reset:true, customer }
 *   GET  ?action=me&id_customer=..
 *   GET  ?action=addresses&id_customer=..
 *   POST {action:add-address, id_customer, alias, firstname, lastname, address1, postcode, city, id_country, phone?}
 */
require_once _PS_MODULE_DIR_ . 'hfmstorefront/lib/api_base.php';

class HfmstorefrontCustomerModuleFrontController extends HfmStorefrontApiController
{
    public function handlePost()
    {
        $action = (string) $this->in('action');
        switch ($action) {
            case 'login':
                return $this->login();
            case 'register':
                return $this->register();
            case 'guest':
                return $this->registerGuest();
            case 'forgot-password':
                return $this->forgotPassword();
            case 'reset-password':
                return $this->resetPassword();
            case 'add-address':
                return $this->addAddress();
            case 'update-address':
                return $this->updateAddress();
            case 'delete-address':
                return $this->deleteAddress();
            case 'update':
                return $this->updateProfile();
            case 'set-rpps':
                return $this->setRpps();
            case 'set-pro-attestation':
                return $this->setProAttestation();
            default:
                return ['error' => 'unknown_action'];
        }
    }

    public function handleGet()
    {
        $action = (string) $this->in('action');
        $idCustomer = (int) $this->in('id_customer');
        if ($action === 'addresses') {
            return ['addresses' => $this->listAddresses($idCustomer)];
        }
        if ($action === 'track-order') {
            return $this->trackOrder();
        }
        // me
        $customer = new Customer($idCustomer);
        if (!Validate::isLoadedObject($customer)) {
            return ['error' => 'customer_not_found'];
        }
        return ['customer' => $this->customerPayload($customer)];
    }

    /**
     * Suivi de commande sans compte (audit parcours 27/10, M9) : référence + e-mail de la commande.
     * Réponse identique si la référence ou l'e-mail est faux (ne rien révéler) ; le front limite
     * le nombre d'essais. Pas d'adresse ni de données personnelles dans la réponse.
     */
    protected function trackOrder()
    {
        $reference = Tools::strtoupper(trim((string) $this->in('reference')));
        $email = Tools::strtolower(trim((string) $this->in('email')));
        $notFound = ['error' => 'not_found'];
        if (!preg_match('/^[A-Z]{9}$/', $reference) || !Validate::isEmail($email)) {
            return $notFound;
        }
        $idOrder = (int) Db::getInstance()->getValue(
            'SELECT o.id_order FROM `' . _DB_PREFIX_ . 'orders` o
             INNER JOIN `' . _DB_PREFIX_ . 'customer` c ON c.id_customer = o.id_customer
             WHERE o.reference = \'' . pSQL($reference) . '\' AND LOWER(c.email) = \'' . pSQL($email) . '\'
             ORDER BY o.id_order DESC'
        );
        $order = $idOrder ? new Order($idOrder) : null;
        if (!$order || !Validate::isLoadedObject($order)) {
            return $notFound;
        }
        $idLang = (int) $this->context->language->id;
        // État vu par le client : jamais « En attente de réapprovisionnement » (customerVisibleState).
        $state = $this->customerVisibleState($order, $idLang);
        $carrier = $order->id_carrier ? new Carrier((int) $order->id_carrier, $idLang) : null;
        $tracking = trim((string) $order->getShippingNumber());
        if ($tracking === '') {
            $tracking = trim((string) Db::getInstance()->getValue(
                'SELECT tracking_number FROM `' . _DB_PREFIX_ . 'order_carrier` WHERE id_order = ' . (int) $order->id
                . ' AND tracking_number <> \'\' ORDER BY id_order_carrier DESC'
            ));
        }
        $trackingUrl = '';
        if ($tracking !== '' && $carrier && Validate::isLoadedObject($carrier) && $carrier->url) {
            $trackingUrl = str_replace('@', rawurlencode($tracking), $carrier->url);
        }
        $products = [];
        foreach ($order->getProducts() as $p) {
            $products[] = ['name' => (string) $p['product_name'], 'quantity' => (int) $p['product_quantity']];
        }
        return ['ok' => true, 'order' => [
            'reference' => $order->reference,
            'date_add' => substr((string) $order->date_add, 0, 16),
            'status' => Validate::isLoadedObject($state) ? $state->name : '',
            // Le drapeau « shipped » de PS est déjà vrai en « En cours de préparation » dans cette
            // boutique : expédiée = n° de suivi connu ou statut Expédié / Livré.
            'shipped' => $tracking !== '' || in_array((int) $order->current_state, [
                (int) Configuration::get('PS_OS_SHIPPING'), (int) Configuration::get('PS_OS_DELIVERED'),
            ], true),
            'delivered' => Validate::isLoadedObject($state) && (bool) $state->delivery
                && (int) $order->current_state === (int) Configuration::get('PS_OS_DELIVERED'),
            'total_paid_incl_tax' => (float) Tools::ps_round($order->total_paid_tax_incl, 2),
            'carrier' => $carrier && Validate::isLoadedObject($carrier) ? $carrier->name : '',
            'tracking_number' => $tracking,
            'tracking_url' => $trackingUrl,
            'products' => $products,
        ]];
    }

    /**
     * SIRET transmis (demande client 29/10 : identifier le client pro par son SIREN pour la
     * facturation électronique ; le SIRET le contient). null = absent, '' = effacement,
     * false = invalide (14 chiffres avec clé de contrôle, comme Validate::isSiret).
     */
    protected function siretInput()
    {
        $raw = $this->in('siret');
        if ($raw === null) {
            return null;
        }
        $siret = preg_replace('/\D+/', '', (string) $raw);
        if ($siret === '') {
            return '';
        }
        return Validate::isSiret($siret) ? $siret : false;
    }

    protected function login()
    {
        $email = (string) $this->in('email');
        $password = (string) $this->in('password');
        if (!Validate::isEmail($email) || $password === '') {
            return ['error' => 'invalid_credentials_format'];
        }
        $customer = (new Customer())->getByEmail($email, $password);
        if (!$customer || !Validate::isLoadedObject($customer)) {
            return ['authenticated' => false, 'error' => 'bad_credentials'];
        }
        return ['authenticated' => true, 'customer' => $this->customerPayload($customer)];
    }

    protected function register()
    {
        $email = (string) $this->in('email');
        $password = (string) $this->in('password');
        if (!Validate::isEmail($email) || Tools::strlen($password) < 5) {
            return ['error' => 'invalid_email_or_password'];
        }
        if (Customer::customerExists($email)) {
            return ['error' => 'email_already_exists'];
        }
        // Informations professionnelles (audit parcours 27/10, M9) : toutes facultatives sauf la
        // profession, demandée par le front. Le RPPS/ADELI, s'il est donné, doit être valide.
        $rpps = preg_replace('/\s+/', '', (string) $this->in('rpps', ''));
        if ($rpps !== '' && !$this->isValidRpps($rpps)) {
            return ['error' => 'invalid_rpps'];
        }
        $professions = [
            'medecin' => 'Médecin',
            'chirurgien-dentiste' => 'Chirurgien-dentiste',
            'pharmacien' => 'Pharmacien',
            'infirmier' => 'Infirmier',
            'autre' => 'Autre',
        ];
        $profession = (string) $this->in('profession', '');
        $company = trim((string) $this->in('company', ''));
        $siret = $this->siretInput();
        if ($siret === false) {
            return ['error' => 'invalid_siret'];
        }

        $customer = new Customer();
        $customer->email = $email;
        $customer->passwd = $this->hashPassword($password);
        $customer->firstname = (string) $this->in('firstname', 'Client');
        $customer->lastname = (string) $this->in('lastname', 'Client');
        // [30/11/2026] Prénom ou nom refusé par PrestaShop (chiffres, caractères spéciaux) : réponse
        // explicite au lieu d'une exception -> « server_error » (2 cas le 28/11).
        if (!Validate::isName($customer->firstname) || !Validate::isName($customer->lastname)) {
            return ['error' => 'invalid_name'];
        }
        $customer->id_lang = (int) ($this->in('id_lang') ?: $this->context->language->id);
        $customer->id_shop = (int) $this->context->shop->id;
        $customer->id_shop_group = (int) $this->context->shop->id_shop_group;
        if ($company !== '' && Validate::isGenericName($company)) {
            $customer->company = Tools::substr($company, 0, 255);
        }
        if ($siret !== null && $siret !== '') {
            $customer->siret = $siret;
        }
        if (isset($professions[$profession])) {
            // Pas de champ « profession » dans PS : note privée visible sur la fiche client du BO.
            $customer->note = 'Profession déclarée à l\'inscription : ' . $professions[$profession];
        }
        if ((int) $this->in('newsletter') === 1) {
            $customer->newsletter = 1;
            $customer->newsletter_date_add = date('Y-m-d H:i:s');
            $ip = (string) $this->in('client_ip', '');
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                $customer->ip_registration_newsletter = $ip; // colonne PS limitée à 15 car. (IPv4)
            }
        }
        if (!$customer->add()) {
            return ['error' => 'create_failed'];
        }
        if ($rpps !== '') {
            $this->setCustomerRpps((int) $customer->id, $rpps);
        }
        return ['created' => true, 'customer' => $this->customerPayload($customer)];
    }

    /** Création d'un client INVITÉ (commande sans compte) : pas de mot de passe à choisir. */
    /** Nom d'adresse acceptable par PrestaShop : 32 caractères au plus, jamais vide. */
    protected function cleanAlias($alias)
    {
        $alias = trim(preg_replace('/\s+/u', ' ', (string) $alias));
        if (Tools::strlen($alias) > 32) {
            $alias = trim(Tools::substr($alias, 0, 32));
        }
        return $alias !== '' ? $alias : 'Mon adresse';
    }

    protected function registerGuest()
    {
        $email = (string) $this->in('email');
        if (!Validate::isEmail($email)) {
            return ['error' => 'invalid_email'];
        }
        $firstname = (string) $this->in('firstname', 'Client');
        $lastname = (string) $this->in('lastname', 'Client');
        if (!Validate::isName($firstname) || !Validate::isName($lastname)) {
            return ['error' => 'invalid_name'];
        }
        // ANTI-FRICTION : un VRAI compte peut exister avec cet e-mail, on ne bloque PAS. Le client
        // commande en invité sur une fiche is_guest=1 DISTINCTE (le compte enregistré n'est ni
        // touché ni connecté) ; ses RPPS/attestation déjà validés sont retrouvés par e-mail
        // (resolveProData). Le lien « J'ai déjà un compte » reste proposé dans le formulaire.
        // Réutilise un INVITÉ existant pour ce même e-mail (cas édition) au lieu de créer un doublon.
        // NB : getByEmail() renverrait la 1re fiche trouvée (potentiellement le compte enregistré) :
        // on cible explicitement la fiche invitée. (Db::getValue ajoute déjà LIMIT 1.)
        $idGuest = (int) Db::getInstance()->getValue(
            'SELECT id_customer FROM `' . _DB_PREFIX_ . 'customer`
             WHERE email = \'' . pSQL($email) . '\' AND is_guest = 1 AND deleted = 0
             ORDER BY id_customer DESC',
            false
        );
        $existingGuest = $idGuest ? new Customer($idGuest) : null;
        if ($existingGuest && Validate::isLoadedObject($existingGuest) && (int) $existingGuest->is_guest === 1) {
            $existingGuest->firstname = $firstname;
            $existingGuest->lastname = $lastname;
            $existingGuest->id_lang = (int) ($this->in('id_lang') ?: $existingGuest->id_lang);
            $existingGuest->update();
            return ['created' => false, 'guest' => true, 'customer' => $this->customerPayload($existingGuest)];
        }
        $customer = new Customer();
        $customer->email = $email;
        $customer->passwd = $this->hashPassword(Tools::passwdGen(16));
        $customer->firstname = $firstname;
        $customer->lastname = $lastname;
        $customer->is_guest = 1;
        $customer->id_default_group = (int) (Configuration::get('PS_GUEST_GROUP') ?: Configuration::get('PS_CUSTOMER_GROUP'));
        $customer->id_lang = (int) ($this->in('id_lang') ?: $this->context->language->id);
        $customer->id_shop = (int) $this->context->shop->id;
        $customer->id_shop_group = (int) $this->context->shop->id_shop_group;
        if (!$customer->add()) {
            return ['error' => 'create_failed'];
        }
        return ['created' => true, 'guest' => true, 'customer' => $this->customerPayload($customer)];
    }

    /**
     * « Mot de passe oublié » — DEMANDE.
     * Reçoit un e-mail et (optionnel) `reset_url_base` = URL de la page front de réinitialisation.
     * Si le compte existe et est actif : on pose le jeton natif PS (stampResetPasswordToken) et on
     * envoie l'e-mail natif « password_query » avec le lien vers le front (id_customer + reset_token).
     *
     * SÉCURITÉ : la réponse est TOUJOURS identique (`sent:true`) que l'e-mail existe ou non — aucun
     * oracle d'énumération de comptes (cf. faille newsletter connue). Le seul cas d'erreur renvoyé
     * concerne un format d'e-mail invalide (ne révèle rien sur l'existence d'un compte).
     */
    protected function forgotPassword()
    {
        $email = trim((string) $this->in('email'));
        if (!Validate::isEmail($email)) {
            return ['error' => 'invalid_email'];
        }

        // getByEmail() lève une exception sur un e-mail au format invalide : déjà filtré ci-dessus.
        $customer = new Customer();
        $customer->getByEmail($email);

        if (Validate::isLoadedObject($customer) && $customer->active) {
            // Ne régénère pas un jeton encore récent/valide (évite le harcèlement du lien « oublié »),
            // mais renvoie tout de même l'e-mail avec le jeton courant — comportement natif PS.
            if (!$customer->hasRecentResetPasswordToken()) {
                $customer->stampResetPasswordToken();
                $customer->update();
            }
            $this->sendResetLink($customer, (string) $this->in('reset_url_base'));
        }

        // Réponse volontairement invariante.
        return ['sent' => true];
    }

    /**
     * Construit le lien de réinitialisation vers le FRONT headless et envoie l'e-mail natif
     * « password_query ». Best-effort : un échec SMTP ne modifie pas la réponse renvoyée au client
     * (on reste non-oracle). Le lien porte id_customer + reset_token (le jeton sha1 natif est le secret).
     */
    protected function sendResetLink(Customer $customer, $resetUrlBase)
    {
        try {
            $token = (string) $customer->reset_password_token;
            if ($token === '') {
                return;
            }
            $query = 'id_customer=' . (int) $customer->id
                . '&reset_token=' . $token
                . '&token=' . urlencode((string) $customer->secure_key);

            // reset_url_base est fourni par le front (URL localisée de la page de réinitialisation).
            // Repli défensif sur le lien natif PS si absent (utile hors contexte headless).
            $base = trim((string) $resetUrlBase);
            if ($base !== '' && preg_match('#^https?://#i', $base)) {
                $url = $base . (strpos($base, '?') !== false ? '&' : '?') . $query;
            } else {
                $url = $this->context->link->getPageLink(
                    'password',
                    null,
                    null,
                    'token=' . $customer->secure_key . '&id_customer=' . (int) $customer->id . '&reset_token=' . $token
                );
            }

            Mail::Send(
                (int) $this->context->language->id,
                'password_query',
                (string) Mail::l('Password query confirmation', (int) $this->context->language->id),
                [
                    '{email}' => $customer->email,
                    '{lastname}' => $customer->lastname,
                    '{firstname}' => $customer->firstname,
                    '{url}' => $url,
                ],
                $customer->email,
                $customer->firstname . ' ' . $customer->lastname,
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
                PrestaShopLogger::addLog('HFM forgot-password: mail KO - ' . $e->getMessage(), 2);
            } catch (\Throwable $e2) {
                // journalisation impossible : on ignore, la réponse reste non-oracle
            }
        }
    }

    /**
     * « Mot de passe oublié » — RÉINITIALISATION.
     * Reçoit (id_customer OU email) + reset_token + password. Vérifie le jeton natif ET sa validité
     * temporelle (getValidResetPasswordToken), refuse si expiré/invalide, met à jour le mot de passe
     * (hashing PS9) puis invalide le jeton. Renvoie le client pour permettre l'auto-connexion côté front.
     */
    protected function resetPassword()
    {
        $idCustomer = (int) $this->in('id_customer');
        $email = trim((string) $this->in('email'));
        $token = (string) $this->in('reset_token');
        $password = (string) $this->in('password');

        if ($token === '' || $password === '' || (!$idCustomer && $email === '')) {
            return ['error' => 'missing_fields'];
        }

        // Chargement par id (prioritaire) ou par e-mail.
        if ($idCustomer) {
            $customer = new Customer($idCustomer);
        } else {
            if (!Validate::isEmail($email)) {
                return ['error' => 'invalid_or_expired_token'];
            }
            $customer = new Customer();
            $customer->getByEmail($email);
        }
        // Message VOLONTAIREMENT générique (compte introuvable/inactif/jeton faux se ressemblent)
        // pour ne pas distinguer « ce compte existe » de « ce jeton est faux ».
        if (!Validate::isLoadedObject($customer) || !$customer->active) {
            return ['error' => 'invalid_or_expired_token'];
        }

        // Vérifie le jeton natif ET sa fenêtre de validité (reset_password_validity).
        if ($customer->getValidResetPasswordToken() !== $token) {
            return ['error' => 'invalid_or_expired_token'];
        }

        if (!Validate::isAcceptablePasswordLength($password)) {
            return ['error' => 'password_too_short'];
        }

        // Hash PS9 + horodatage (utilisé par les fenêtres anti-rejeu natives).
        $customer->passwd = $this->hashPassword($password);
        $customer->last_passwd_gen = date('Y-m-d H:i:s');
        if (!$customer->update()) {
            return ['error' => 'reset_failed'];
        }

        // Parité PS : notifie les modules (sécurité/fidélité), invalide le jeton, confirme par e-mail.
        Hook::exec('actionPasswordRenew', ['customer' => $customer, 'password' => $password]);
        $customer->removeResetPasswordToken();
        $customer->update();
        $this->sendResetConfirmation($customer);

        return ['reset' => true, 'customer' => $this->customerPayload($customer)];
    }

    /** E-mail natif « password » de confirmation après changement (best-effort, jamais bloquant). */
    protected function sendResetConfirmation(Customer $customer)
    {
        try {
            Mail::Send(
                (int) $this->context->language->id,
                'password',
                (string) Mail::l('Your new password', (int) $this->context->language->id),
                [
                    '{email}' => $customer->email,
                    '{lastname}' => $customer->lastname,
                    '{firstname}' => $customer->firstname,
                ],
                $customer->email,
                $customer->firstname . ' ' . $customer->lastname,
                null,
                null,
                null,
                null,
                _PS_MAIL_DIR_,
                false,
                (int) $this->context->shop->id
            );
        } catch (\Throwable $e) {
            // La réinitialisation a réussi : l'e-mail de confirmation ne doit pas la faire échouer.
        }
    }

    /** Mise à jour du profil (prénom/nom/e-mail, et mot de passe si fourni). id_customer imposé par la session. */
    protected function updateProfile()
    {
        $idCustomer = (int) $this->in('id_customer');
        $customer = new Customer($idCustomer);
        if (!Validate::isLoadedObject($customer)) {
            return ['error' => 'customer_not_found'];
        }
        $firstname = (string) $this->in('firstname', $customer->firstname);
        $lastname = (string) $this->in('lastname', $customer->lastname);
        $email = (string) $this->in('email', $customer->email);
        if (!Validate::isName($firstname) || !Validate::isName($lastname)) {
            return ['error' => 'invalid_name'];
        }
        if (!Validate::isEmail($email)) {
            return ['error' => 'invalid_email'];
        }
        if ($email !== $customer->email && Customer::customerExists($email)) {
            return ['error' => 'email_already_exists'];
        }
        $customer->firstname = $firstname;
        $customer->lastname = $lastname;
        $customer->email = $email;
        // SIRET (facturation électronique : SIREN de l'acheteur pro) et société, si transmis.
        $siret = $this->siretInput();
        if ($siret === false) {
            return ['error' => 'invalid_siret'];
        }
        if ($siret !== null) {
            $customer->siret = $siret;
        }
        if ($this->in('company') !== null) {
            $company = trim((string) $this->in('company'));
            if ($company !== '' && !Validate::isGenericName($company)) {
                return ['error' => 'invalid_company'];
            }
            $customer->company = Tools::substr($company, 0, 255);
        }
        $newPassword = (string) $this->in('password', '');
        if ($newPassword !== '') {
            if (Tools::strlen($newPassword) < 5) {
                return ['error' => 'password_too_short'];
            }
            $customer->passwd = $this->hashPassword($newPassword);
        }
        if (!$customer->update()) {
            return ['error' => 'update_failed'];
        }
        return ['updated' => true, 'customer' => $this->customerPayload($customer)];
    }

    protected function addAddress()
    {
        $idCustomer = (int) $this->in('id_customer');
        $customer = new Customer($idCustomer);
        if (!Validate::isLoadedObject($customer)) {
            return ['error' => 'customer_not_found'];
        }
        $address = new Address();
        $address->id_customer = $idCustomer;
        // [30/11/2026] Nom de l'adresse limité à 32 caractères par PrestaShop : un nom plus long faisait
        // échouer TOUTE l'adresse avec une erreur générique (un client a réessayé 8 fois le 26/11).
        $address->alias = $this->cleanAlias((string) $this->in('alias', 'Mon adresse'));
        $address->firstname = (string) $this->in('firstname', $customer->firstname);
        $address->lastname = (string) $this->in('lastname', $customer->lastname);
        $address->address1 = (string) $this->in('address1');
        $address->postcode = (string) $this->in('postcode');
        $address->city = (string) $this->in('city');
        $address->id_country = (int) $this->in('id_country');
        // Société + n° de TVA intracommunautaire (B2B). S'ils sont renseignés, le module
        // Advanced VAT Manager valide le numéro via VIES/GOV.UK au moment du add()
        // (hook actionObjectAddAfter) et, si valide, exonère le client (passage groupe B2B).
        // On ne réimplémente pas VIES : on pose les champs, le moteur du module fait le reste.
        $company = trim((string) $this->in('company', ''));
        if ($company !== '') {
            $address->company = $company;
        }
        $vat = trim((string) $this->in('vat_number', ''));
        if ($vat !== '') {
            $address->vat_number = $vat;
        }
        // Téléphone OBLIGATOIRE.
        $phone = trim((string) $this->in('phone', ''));
        if ($phone === '' || !Validate::isPhoneNumber($phone)) {
            return ['error' => 'invalid_phone'];
        }
        $address->phone = $phone;
        $country = new Country($address->id_country);
        if (!Validate::isLoadedObject($country) || !$country->active) {
            return ['error' => 'invalid_country'];
        }
        if ($err = $this->applyCountryRules($address, null)) {
            return ['error' => $err];
        }
        if (!$address->add()) {
            return ['error' => 'address_create_failed'];
        }
        return [
            'created' => true,
            'id_address' => (int) $address->id,
            'vat' => $this->vatStatus($idCustomer, (int) $address->id, (int) $address->id_country, $vat),
            'addresses' => $this->listAddresses($idCustomer),
        ];
    }

    protected function updateAddress()
    {
        $idCustomer = (int) $this->in('id_customer');
        $idAddress = (int) $this->in('id_address');
        $old = new Address($idAddress);
        // Sécurité : l'adresse doit appartenir au client de la session.
        if (!Validate::isLoadedObject($old) || (int) $old->id_customer !== $idCustomer) {
            return ['error' => 'address_not_found'];
        }
        $phone = trim((string) $this->in('phone', $old->phone));
        if ($phone === '' || !Validate::isPhoneNumber($phone)) {
            return ['error' => 'invalid_phone'];
        }
        $idCountry = (int) $this->in('id_country', (int) $old->id_country);
        $country = new Country($idCountry);
        // Pays fermé : refusé seulement si le client CHANGE de pays (corriger une adresse existante
        // dans son pays reste possible, la commande sera de toute façon bloquée au tunnel).
        if (!Validate::isLoadedObject($country) || (!$country->active && $idCountry !== (int) $old->id_country)) {
            return ['error' => 'invalid_country'];
        }
        // Si l'adresse est déjà rattachée à une commande, PrestaShop impose d'en créer une
        // nouvelle (préservation de l'historique de commande) et de masquer l'ancienne.
        $used = (bool) $old->isUsed();
        $address = $used ? new Address() : $old;
        $address->id_customer = $idCustomer;
        $address->alias = $this->cleanAlias((string) $this->in('alias', $old->alias ?: 'Mon adresse'));
        $address->firstname = (string) $this->in('firstname', $old->firstname);
        $address->lastname = (string) $this->in('lastname', $old->lastname);
        $address->address1 = (string) $this->in('address1', $old->address1);
        $address->postcode = (string) $this->in('postcode', $old->postcode);
        $address->city = (string) $this->in('city', $old->city);
        $address->id_country = $idCountry;
        $address->phone = $phone;
        if ($err = $this->applyCountryRules($address, $old)) {
            return ['error' => $err];
        }
        // Société + TVA : le hook Advanced VAT Manager re-valide via VIES/GOV.UK à l'update().
        $address->company = (string) $this->in('company', '');
        $address->vat_number = trim((string) $this->in('vat_number', ''));
        $ok = $used ? $address->add() : $address->update();
        if (!$ok) {
            return ['error' => 'address_update_failed'];
        }
        if ($used) {
            $old->deleted = 1;
            $old->update();
        }
        return [
            'updated' => true,
            'id_address' => (int) $address->id,
            'vat' => $this->vatStatus($idCustomer, (int) $address->id, (int) $address->id_country, (string) $address->vat_number),
            'addresses' => $this->listAddresses($idCustomer),
        ];
    }

    protected function deleteAddress()
    {
        $idCustomer = (int) $this->in('id_customer');
        $idAddress = (int) $this->in('id_address');
        $address = new Address($idAddress);
        if (!Validate::isLoadedObject($address) || (int) $address->id_customer !== $idCustomer) {
            return ['error' => 'address_not_found'];
        }
        // Soft-delete : PrestaShop conserve l'adresse en base si elle est liée à une commande.
        $address->deleted = 1;
        if (!$address->update()) {
            return ['error' => 'address_delete_failed'];
        }
        return ['deleted' => true, 'addresses' => $this->listAddresses($idCustomer)];
    }

    /**
     * Statut de validation TVA d'une adresse APRÈS son enregistrement : le module
     * Advanced VAT Manager a déjà appelé VIES/GOV.UK dans le hook actionObjectAddAfter.
     * Renvoie null si pas de TVA saisie, ou un statut { number, valid, invalid, exempt, available }.
     */
    protected function vatStatus($idCustomer, $idAddress, $idCountry, $vat)
    {
        if ($vat === '') {
            return null;
        }
        $cvat = _PS_MODULE_DIR_ . 'advancedvatmanager/classes/CustomersVAT.php';
        $eng = _PS_MODULE_DIR_ . 'advancedvatmanager/classes/ValidationEngine.php';
        if (!file_exists($cvat) || !file_exists($eng)) {
            return ['number' => $vat, 'valid' => false, 'invalid' => false, 'exempt' => false, 'available' => false];
        }
        require_once $cvat;
        require_once $eng;
        $valid = (bool) CustomersVAT::checkCustomerVATValid($idCustomer, $idAddress);
        $invalid = (bool) CustomersVAT::checkCustomerVATInvalid($idCustomer, $idAddress);
        $exempt = $valid ? (bool) ValidationEngine::checkNoTax($idCustomer, $idAddress, $idCountry) : false;
        return ['number' => $vat, 'valid' => $valid, 'invalid' => $invalid, 'exempt' => $exempt, 'available' => true];
    }

    /**
     * Règles d'adresse PAR PAYS (miroir des contrôles du checkout PrestaShop natif) :
     *  - région (id_state) obligatoire et cohérente avec le pays quand le pays a des états ;
     *  - code postal exigé et conforme au format du pays (Country::checkZipCode) ;
     *  - identifiant fiscal (DNI) exigé quand le pays le demande.
     * Renvoie un code d'erreur, ou null si tout est valide. $old = adresse d'origine (édition).
     */
    protected function applyCountryRules(Address $address, $old)
    {
        $country = new Country((int) $address->id_country);
        $idState = (int) $this->in('id_state', $old ? (int) $old->id_state : 0);
        if ($country->contains_states) {
            $stateCountry = $idState ? (int) Db::getInstance()->getValue(
                'SELECT id_country FROM `' . _DB_PREFIX_ . 'state` WHERE active = 1 AND id_state = ' . $idState,
                false
            ) : 0;
            if ($stateCountry !== (int) $country->id) {
                return 'state_required';
            }
            $address->id_state = $idState;
        } else {
            $address->id_state = 0;
        }
        $postcode = trim((string) $address->postcode);
        if ($country->need_zip_code) {
            if ($postcode === '' || ($country->zip_code_format && !$country->checkZipCode($postcode))) {
                return 'invalid_postcode';
            }
        }
        $dni = trim((string) $this->in('dni', $old ? (string) $old->dni : ''));
        if ($country->need_identification_number) {
            if ($dni === '' || !Validate::isDniLite($dni)) {
                return 'dni_required';
            }
        }
        $address->dni = $dni;
        return null;
    }

    protected function listAddresses($idCustomer)
    {
        $out = [];
        $customer = new Customer((int) $idCustomer);
        if (!Validate::isLoadedObject($customer)) {
            return $out;
        }
        $hasCvat = file_exists(_PS_MODULE_DIR_ . 'advancedvatmanager/classes/CustomersVAT.php');
        if ($hasCvat) {
            require_once _PS_MODULE_DIR_ . 'advancedvatmanager/classes/CustomersVAT.php';
        }
        $hasEng = file_exists(_PS_MODULE_DIR_ . 'advancedvatmanager/classes/ValidationEngine.php');
        if ($hasEng) {
            require_once _PS_MODULE_DIR_ . 'advancedvatmanager/classes/ValidationEngine.php';
        }
        foreach ($customer->getAddresses((int) $this->context->language->id) as $a) {
            $vatNum = isset($a['vat_number']) ? (string) $a['vat_number'] : '';
            // Un pays NON listé dans ADVANCEDVATMANAGER_COUNTRY (ex. la France, pays de la boutique)
            // n'est pas soumis à validation : la TVA y est domestique, aucune exonération possible.
            $checkable = $hasEng ? !ValidationEngine::skipVATFieldBycountry((int) $a['id_country']) : true;
            $out[] = [
                'id_address' => (int) $a['id_address'],
                'alias' => $a['alias'],
                'firstname' => $a['firstname'],
                'lastname' => $a['lastname'],
                'address1' => $a['address1'],
                'postcode' => $a['postcode'],
                'city' => $a['city'],
                'country' => $a['country'],
                'id_country' => (int) $a['id_country'],
                'phone' => $a['phone'],
                'id_state' => (int) ($a['id_state'] ?? 0),
                'state' => isset($a['state']) ? (string) $a['state'] : '',
                'dni' => isset($a['dni']) ? (string) $a['dni'] : '',
                'company' => isset($a['company']) ? (string) $a['company'] : '',
                'vat_number' => $vatNum,
                'vat_checkable' => (bool) $checkable,
                'vat_valid' => ($hasCvat && $vatNum !== '') ? (bool) CustomersVAT::checkCustomerVATValid((int) $idCustomer, (int) $a['id_address']) : false,
                'vat_invalid' => ($hasCvat && $vatNum !== '') ? (bool) CustomersVAT::checkCustomerVATInvalid((int) $idCustomer, (int) $a['id_address']) : false,
            ];
        }
        return $out;
    }

    /** Enregistre le numéro RPPS du client (optionnel ; sert aux produits qui l'exigent). */
    protected function setRpps()
    {
        $idCustomer = (int) $this->in('id_customer');
        if (!$idCustomer) {
            return ['error' => 'unauthenticated'];
        }
        $rpps = preg_replace('/\s+/', '', (string) $this->in('rpps'));
        // [10/12/2026] Contrôle BLOQUANT : le numéro doit exister dans l'Annuaire Santé avec une
        // profession admise. Un numéro refusé n'est pas enregistré (erreur invalid_rpps, rpps_not_found
        // ou rpps_profession). Avant : seul le format bloquait, le rapprochement était indicatif.
        if ($rpps !== '') {
            $status = $this->rppsStatus($rpps);
            if ($status !== 'ok') {
                return ['error' => $status];
            }
        }
        $this->setCustomerRpps($idCustomer, $rpps);
        $info = $rpps !== '' ? $this->rppsRegistryInfo($rpps) : null;
        return ['ok' => true, 'rpps' => $rpps, 'practitioner' => $info, 'registry_match' => (bool) $info];
    }

    /**
     * Attestation "professionnel de santé" : alternative au numéro RPPS au checkout.
     * { attestation:1, doc_name?, doc_data? (base64, justificatif optionnel) }
     */
    protected function setProAttestation()
    {
        $idCustomer = (int) $this->in('id_customer');
        if (!$idCustomer) {
            return ['error' => 'unauthenticated'];
        }
        if ((int) $this->in('attestation') !== 1) {
            return ['error' => 'attestation_required'];
        }
        $docFile = null;
        $data = (string) $this->in('doc_data');
        if ($data !== '') {
            $saved = $this->saveProDoc($idCustomer, (string) $this->in('doc_name'), $data);
            if (isset($saved['error'])) {
                return $saved;
            }
            $docFile = $saved['file'];
        }
        $this->setCustomerProAttestation($idCustomer, true, $docFile);
        return ['ok' => true, 'attestation' => 1, 'doc' => $docFile];
    }

    /** Enregistre un justificatif (base64) dans modules/hfmstorefront/pro_docs/ (nom aléatoire non listable). */
    protected function saveProDoc($idCustomer, $name, $base64)
    {
        $b64 = preg_replace('#^data:[^;]+;base64,#', '', $base64);
        $bin = base64_decode($b64, true);
        if ($bin === false || $bin === '') {
            return ['error' => 'invalid_doc'];
        }
        if (strlen($bin) > 6 * 1024 * 1024) {
            return ['error' => 'doc_too_large'];
        }
        $ext = strtolower(pathinfo((string) $name, PATHINFO_EXTENSION));
        if (!in_array($ext, ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'heic'], true)) {
            $ext = 'pdf';
        }
        $dir = _PS_MODULE_DIR_ . 'hfmstorefront/pro_docs/';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        // Empêche le listing du dossier (le nom de fichier reste aléatoire et non devinable).
        if (!file_exists($dir . 'index.php')) {
            @file_put_contents($dir . 'index.php', "<?php header('HTTP/1.1 403 Forbidden'); exit;");
        }
        $file = 'pro-' . (int) $idCustomer . '-' . Tools::passwdGen(24) . '.' . $ext;
        if (@file_put_contents($dir . $file, $bin) === false) {
            return ['error' => 'doc_save_failed'];
        }
        return ['file' => $file];
    }

    protected function customerPayload(Customer $c)
    {
        // RPPS effectif : compte d'abord, sinon mémorisation par email.
        // [10/12/2026] « Validé » = numéro RPPS présent dans l'annuaire avec une profession admise.
        // Une attestation sans numéro, un ADELI ou un numéro absent de l'annuaire ne valident plus rien.
        $pro = $this->resolveProData((int) $c->id, $c->email);
        $validated = $pro['rpps'] !== '' && $this->rppsStatus($pro['rpps']) === 'ok';
        return [
            'id_customer' => (int) $c->id,
            'email' => $c->email,
            'firstname' => $c->firstname,
            'lastname' => $c->lastname,
            'id_lang' => (int) $c->id_lang,
            'is_guest' => (int) $c->is_guest,
            'groups' => array_map('intval', $c->getGroups()),
            'id_default_group' => (int) $c->id_default_group,
            'company' => (string) $c->company,
            'siret' => (string) $c->siret,
            'rpps' => $pro['rpps'],
            'pro_attestation' => (int) $pro['attestation'],
            'rpps_validated' => $validated,
        ];
    }

    /** Hash PS9 du mot de passe via le service de crypto. */
    protected function hashPassword($plain)
    {
        try {
            $crypto = $this->get('hashing'); // service PS9
            if (is_object($crypto) && method_exists($crypto, 'hash')) {
                return $crypto->hash($plain, _COOKIE_KEY_);
            }
        } catch (\Throwable $e) {
            // fallback
        }
        return Tools::hash($plain);
    }
}
