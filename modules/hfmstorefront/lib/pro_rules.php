<?php
/**
 * Produits réservés aux professionnels : règle appliquée selon le PAYS DE LIVRAISON
 * (demande client 16 & 19/10/2026, modèle « FD Restrictions professionnelles ») :
 *   - rpps        : numéro RPPS / attestation pro (parcours existant, France) ;
 *   - declaration : déclaration sur l'honneur + double validation (reste de l'Europe) ;
 *   - forbidden   : vente impossible vers ce pays ;
 *   - none        : aucune exigence ;
 *   - medical_id  : numéro de médecin OBLIGATOIRE (non vérifié) + case « je suis médecin », dans les
 *                   pays choisis PRODUIT PAR PRODUIT dans la grille (colonne « Soumis à RPPS hors FR »,
 *                   demande client du 30/11/2026). Jamais le mot « RPPS » hors de France.
 * Listes de pays éditables en BO (configuration du module hfmstorefront).
 *
 * Chaque commande concernée garde une trace dans `hfm_pro_declaration` (règle, pays, champs saisis,
 * double validation, produits, date, IP, langue, version et texte de la déclaration), affichée en
 * haut de la fiche commande en BO.
 */
class HfmProRules
{
    const RULE_NONE = 'none';
    const RULE_RPPS = 'rpps';
    const RULE_DECLARATION = 'declaration';
    const RULE_FORBIDDEN = 'forbidden';
    const RULE_MEDICAL = 'medical_id';
    // Adresse de livraison pas encore choisie : règle inconnue.
    const RULE_PENDING = 'pending';

    // Version du texte de déclaration affiché au client (à incrémenter si le texte change).
    const TEXT_VERSION = '2026-10-20';

    const DEFAULT_RPPS = 'FR,GP,MQ,GF,RE,YT';
    const DEFAULT_DECLARATION = 'AT,BE,BG,HR,CY,CZ,DK,EE,FI,DE,GR,HU,IE,IT,LV,LT,LU,MT,NL,PL,PT,RO,SK,SI,ES,SE,IS,LI,NO,CH,GB,MC,AD,SM';

    /** Liste ISO normalisée d'une clé de configuration (repli sur la valeur par défaut si jamais définie). */
    public static function countryList($key, $default = '')
    {
        $raw = Configuration::get($key);
        if ($raw === false) {
            $raw = $default;
        }
        $out = [];
        foreach (preg_split('/[\s,;]+/', Tools::strtoupper((string) $raw)) as $iso) {
            if (preg_match('/^[A-Z]{2}$/', $iso)) {
                $out[$iso] = true;
            }
        }
        return array_keys($out);
    }

    public static function ruleForIso($iso)
    {
        $iso = Tools::strtoupper(trim((string) $iso));
        if ($iso === '') {
            return self::RULE_PENDING;
        }
        // [10/12/2026] « Corse (France) » est une entrée de pays à part (code « cos ») : même règle que
        // la France. Sans cette ligne, une livraison en Corse n'était soumise à aucun contrôle.
        if ($iso === 'COS') {
            $iso = 'FR';
        }
        if (in_array($iso, self::countryList('HFM_PRO_FORBIDDEN_COUNTRIES'), true)) {
            return self::RULE_FORBIDDEN;
        }
        if (in_array($iso, self::countryList('HFM_PRO_RPPS_COUNTRIES', self::DEFAULT_RPPS), true)) {
            return self::RULE_RPPS;
        }
        if (in_array($iso, self::countryList('HFM_PRO_DECLARATION_COUNTRIES', self::DEFAULT_DECLARATION), true)) {
            return self::RULE_DECLARATION;
        }
        $default = (string) Configuration::get('HFM_PRO_DEFAULT_RULE');
        return in_array($default, [self::RULE_RPPS, self::RULE_DECLARATION, self::RULE_FORBIDDEN], true) ? $default : self::RULE_NONE;
    }

    public static function deliveryIso(Cart $cart)
    {
        if (!$cart->id_address_delivery) {
            return '';
        }
        $idCountry = (int) Db::getInstance()->getValue(
            'SELECT id_country FROM `' . _DB_PREFIX_ . 'address` WHERE id_address = ' . (int) $cart->id_address_delivery
        );
        return $idCountry ? (string) Country::getIsoById($idCountry) : '';
    }

    public static function ruleForCart(Cart $cart)
    {
        return self::ruleForIso(self::deliveryIso($cart));
    }

    // ---------- Numéro de médecin hors France : pays choisis produit par produit ----------

    public static function countryTable()
    {
        return _DB_PREFIX_ . 'hfm_product_pro_country';
    }

    public static function ensureCountryTable()
    {
        static $done = false;
        if ($done) {
            return;
        }
        Db::getInstance()->execute(
            'CREATE TABLE IF NOT EXISTS `' . self::countryTable() . '` (
                `id_product` INT UNSIGNED NOT NULL,
                `country_iso` CHAR(2) NOT NULL,
                PRIMARY KEY (`id_product`, `country_iso`),
                KEY `country_iso` (`country_iso`)
            ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4'
        );
        $done = true;
    }

    /** Pays (codes ISO) où ce produit exige un numéro de médecin. */
    public static function medicalCountries($idProduct)
    {
        self::ensureCountryTable();
        $out = [];
        foreach ((array) Db::getInstance()->executeS(
            'SELECT country_iso FROM `' . self::countryTable() . '` WHERE id_product = ' . (int) $idProduct . ' ORDER BY country_iso',
            true,
            false
        ) as $row) {
            $out[] = (string) $row['country_iso'];
        }
        return $out;
    }

    /**
     * Remplace la liste des pays d'un produit. Les pays à règle « RPPS » (France et DOM) sont écartés :
     * ils relèvent déjà de la colonne « Soumis à RPPS ». Renvoie la liste enregistrée.
     */
    public static function setMedicalCountries($idProduct, array $isos)
    {
        self::ensureCountryTable();
        $idProduct = (int) $idProduct;
        $rpps = self::countryList('HFM_PRO_RPPS_COUNTRIES', self::DEFAULT_RPPS);
        $clean = [];
        foreach ($isos as $iso) {
            $iso = Tools::strtoupper(trim((string) $iso));
            if (preg_match('/^[A-Z]{2}$/', $iso) && !in_array($iso, $rpps, true)) {
                $clean[$iso] = true;
            }
        }
        $db = Db::getInstance();
        $db->execute('DELETE FROM `' . self::countryTable() . '` WHERE id_product = ' . $idProduct);
        foreach (array_keys($clean) as $iso) {
            $db->execute('INSERT INTO `' . self::countryTable() . '` (id_product, country_iso) VALUES (' . $idProduct . ', \'' . pSQL($iso) . '\')');
        }
        return self::medicalCountries($idProduct);
    }

    /** Produits du panier qui exigent un numéro de médecin dans le pays de livraison. */
    public static function medicalProducts(Cart $cart)
    {
        $iso = self::deliveryIso($cart);
        if ($iso === '') {
            return [];
        }
        self::ensureCountryTable();
        $out = [];
        foreach ($cart->getProducts() as $p) {
            $hit = (bool) Db::getInstance()->getValue(
                'SELECT 1 FROM `' . self::countryTable() . '` WHERE id_product = ' . (int) $p['id_product'] . ' AND country_iso = \'' . pSQL($iso) . '\'',
                false
            );
            if ($hit) {
                $out[] = ['id_product' => (int) $p['id_product'], 'name' => (string) $p['name'], 'quantity' => (int) $p['cart_quantity']];
            }
        }
        return $out;
    }

    /**
     * Règle appliquée à CE panier + produits concernés : ['rule' => ..., 'products' => [...]].
     * Ordre : vente interdite > RPPS (France) > numéro de médecin (pays cochés sur un produit du panier)
     * > règle du pays (déclaration sur l'honneur, aucune).
     */
    public static function cartRule(Cart $cart)
    {
        $pro = self::proProducts($cart);
        $base = $pro ? self::ruleForCart($cart) : self::RULE_NONE;
        if ($base === self::RULE_FORBIDDEN || $base === self::RULE_RPPS) {
            return ['rule' => $base, 'products' => $pro];
        }
        $medical = self::medicalProducts($cart);
        if ($medical) {
            $seen = [];
            $products = [];
            foreach (array_merge($medical, $pro) as $row) {
                if (!isset($seen[$row['id_product']])) {
                    $seen[$row['id_product']] = true;
                    $products[] = $row;
                }
            }
            return ['rule' => self::RULE_MEDICAL, 'products' => $products];
        }
        return ['rule' => $base, 'products' => $pro];
    }

    // ---------- Journal des déclarations ----------

    public static function table()
    {
        return _DB_PREFIX_ . 'hfm_pro_declaration';
    }

    public static function ensureTable()
    {
        static $done = false;
        if ($done) {
            return;
        }
        Db::getInstance()->execute(
            'CREATE TABLE IF NOT EXISTS `' . self::table() . '` (
                `id_cart` INT UNSIGNED NOT NULL,
                `id_order` INT UNSIGNED NOT NULL DEFAULT 0,
                `id_customer` INT UNSIGNED NOT NULL DEFAULT 0,
                `rule` VARCHAR(16) NOT NULL,
                `country_iso` VARCHAR(2) NOT NULL DEFAULT \'\',
                `rpps` VARCHAR(16) NOT NULL DEFAULT \'\',
                `double_validation` TINYINT(1) NOT NULL DEFAULT 0,
                `profession` VARCHAR(128) NOT NULL DEFAULT \'\',
                `pro_number` VARCHAR(64) NOT NULL DEFAULT \'\',
                `tax_number` VARCHAR(64) NOT NULL DEFAULT \'\',
                `products` TEXT,
                `ip` VARCHAR(45) NOT NULL DEFAULT \'\',
                `lang` VARCHAR(8) NOT NULL DEFAULT \'\',
                `text_version` VARCHAR(16) NOT NULL DEFAULT \'\',
                `text` TEXT,
                `date_accepted` DATETIME NULL,
                `date_upd` DATETIME NOT NULL,
                PRIMARY KEY (`id_cart`),
                KEY `id_order` (`id_order`)
            ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4'
        );
        $done = true;
    }

    /** Enregistre (ou remplace) la déclaration sur l'honneur du panier. */
    public static function saveDeclaration(Cart $cart, array $d)
    {
        self::ensureTable();
        $clip = function ($v, $n) {
            return pSQL(Tools::substr(trim(strip_tags((string) $v)), 0, $n));
        };
        return Db::getInstance()->execute(
            'REPLACE INTO `' . self::table() . '`
               (id_cart, id_order, id_customer, rule, country_iso, rpps, double_validation, profession, pro_number,
                tax_number, products, ip, lang, text_version, text, date_accepted, date_upd)
             VALUES (' . (int) $cart->id . ', 0, ' . (int) $cart->id_customer . ', \'' . self::RULE_DECLARATION . '\', \''
                . pSQL(self::deliveryIso($cart)) . '\', \'\', 1, \'' . $clip($d['profession'] ?? '', 128) . '\', \''
                . $clip($d['pro_number'] ?? '', 64) . '\', \'' . $clip($d['tax_number'] ?? '', 64) . '\', \''
                . pSQL(self::productsLabel($cart)) . '\', \'' . $clip($d['ip'] ?? '', 45) . '\', \''
                . $clip($d['lang'] ?? '', 8) . '\', \'' . pSQL(self::TEXT_VERSION) . '\', \''
                . $clip($d['text'] ?? '', 2000) . '\', NOW(), NOW())'
        );
    }

    /**
     * Numéro de médecin + case « je suis médecin » (pays à règle « medical_id ») : enregistrés sur le
     * panier, puis rattachés à la commande. Le numéro n'est PAS vérifié (aucun annuaire hors de France).
     */
    public static function saveMedical(Cart $cart, array $d)
    {
        self::ensureTable();
        $clip = function ($v, $n) {
            return pSQL(Tools::substr(trim(strip_tags((string) $v)), 0, $n));
        };
        $parts = [];
        foreach (self::cartRule($cart)['products'] as $p) {
            $parts[] = $p['id_product'] . ':' . $p['name'] . ($p['quantity'] > 1 ? ' ×' . $p['quantity'] : '');
        }
        return Db::getInstance()->execute(
            'REPLACE INTO `' . self::table() . '`
               (id_cart, id_order, id_customer, rule, country_iso, rpps, double_validation, profession, pro_number,
                tax_number, products, ip, lang, text_version, text, date_accepted, date_upd)
             VALUES (' . (int) $cart->id . ', 0, ' . (int) $cart->id_customer . ', \'' . self::RULE_MEDICAL . '\', \''
                . pSQL(self::deliveryIso($cart)) . '\', \'\', 1, \'\', \'' . $clip($d['pro_number'] ?? '', 64) . '\', \'\', \''
                . pSQL(Tools::substr(implode(' | ', $parts), 0, 4000)) . '\', \'' . $clip($d['ip'] ?? '', 45) . '\', \''
                . $clip($d['lang'] ?? '', 8) . '\', \'' . pSQL(self::TEXT_VERSION) . '\', \''
                . $clip($d['text'] ?? '', 2000) . '\', NOW(), NOW())'
        );
    }

    /** Retire le numéro de médecin du panier (case décochée) tant qu'aucune commande n'y est rattachée. */
    public static function clearMedical(Cart $cart)
    {
        self::ensureTable();
        return Db::getInstance()->execute(
            'DELETE FROM `' . self::table() . '` WHERE id_cart = ' . (int) $cart->id . ' AND id_order = 0 AND rule = \'' . self::RULE_MEDICAL . '\''
        );
    }

    /** Numéro de médecin enregistré sur ce panier (numéro non vide + case cochée), ou null. */
    public static function medicalForCart($idCart)
    {
        self::ensureTable();
        $row = Db::getInstance()->getRow(
            'SELECT * FROM `' . self::table() . '` WHERE id_cart = ' . (int) $idCart . ' AND rule = \'' . self::RULE_MEDICAL
            . '\' AND pro_number <> \'\' AND double_validation = 1',
            false
        );
        return $row ?: null;
    }

    /** Dernier numéro de médecin saisi par ce client (pré-remplissage ; la case reste à cocher à chaque commande). */
    public static function lastMedicalNumber($idCustomer)
    {
        if ((int) $idCustomer <= 0) {
            return '';
        }
        self::ensureTable();
        return (string) Db::getInstance()->getValue(
            'SELECT pro_number FROM `' . self::table() . '` WHERE id_customer = ' . (int) $idCustomer . ' AND rule = \'' . self::RULE_MEDICAL
            . '\' AND pro_number <> \'\' ORDER BY date_upd DESC',
            false
        );
    }

    public static function declarationForCart($idCart)
    {
        self::ensureTable();
        $row = Db::getInstance()->getRow(
            'SELECT * FROM `' . self::table() . '` WHERE id_cart = ' . (int) $idCart . ' AND rule = \'' . self::RULE_DECLARATION . '\''
        );
        return $row ?: null;
    }

    /**
     * Rattache la trace à la commande. Déclaration : la ligne saisie dans le tunnel. RPPS : une
     * ligne est créée avec le numéro (ou l'attestation) retenu, pour un journal homogène.
     */
    public static function recordForOrder(Cart $cart, $idOrder, $rule, $rpps = '', array $meta = [])
    {
        self::ensureTable();
        $db = Db::getInstance();
        if ($rule === self::RULE_DECLARATION || $rule === self::RULE_MEDICAL) {
            $db->execute(
                'UPDATE `' . self::table() . '` SET id_order = ' . (int) $idOrder . ', country_iso = \''
                . pSQL(self::deliveryIso($cart)) . '\', date_upd = NOW() WHERE id_cart = ' . (int) $cart->id
            );
            return;
        }
        // Date, IP et langue du client au moment où il valide la commande (preuve, comme la déclaration).
        // Commande créée par une notification serveur (webhook Viva, IPN Amazon) : pas d'IP dans la requête,
        // on reprend celles posées sur le panier avant le départ vers le paiement (saveConsent).
        if (trim((string) ($meta['ip'] ?? '')) === '' || trim((string) ($meta['lang'] ?? '')) === '') {
            $prev = $db->getRow('SELECT ip, lang FROM `' . self::table() . '` WHERE id_cart = ' . (int) $cart->id);
            if ($prev) {
                $meta['ip'] = trim((string) ($meta['ip'] ?? '')) !== '' ? $meta['ip'] : $prev['ip'];
                $meta['lang'] = trim((string) ($meta['lang'] ?? '')) !== '' ? $meta['lang'] : $prev['lang'];
            }
        }
        $clip = function ($v, $n) {
            return pSQL(Tools::substr(trim(strip_tags((string) $v)), 0, $n));
        };
        $db->execute(
            'REPLACE INTO `' . self::table() . '`
               (id_cart, id_order, id_customer, rule, country_iso, rpps, products, ip, lang, date_accepted, date_upd)
             VALUES (' . (int) $cart->id . ', ' . (int) $idOrder . ', ' . (int) $cart->id_customer . ', \''
                . pSQL($rule) . '\', \'' . pSQL(self::deliveryIso($cart)) . '\', \'' . pSQL(Tools::substr((string) $rpps, 0, 16))
                . '\', \'' . pSQL(self::productsLabel($cart)) . '\', \'' . $clip($meta['ip'] ?? '', 45) . '\', \''
                . $clip($meta['lang'] ?? '', 8) . '\', NOW(), NOW())'
        );
    }

    /**
     * IP + langue du client posées sur le panier avant le départ vers le paiement (ligne sans commande,
     * remplacée par recordForOrder). Ne touche pas une ligne déjà rattachée à une commande.
     */
    public static function saveConsent(Cart $cart, $rule, $ip, $lang)
    {
        self::ensureTable();
        $ip = Tools::substr(trim(strip_tags((string) $ip)), 0, 45);
        $lang = Tools::substr(trim(strip_tags((string) $lang)), 0, 8);
        if ($ip === '' && $lang === '') {
            return false;
        }
        return Db::getInstance()->execute(
            'INSERT INTO `' . self::table() . '` (id_cart, id_order, id_customer, rule, country_iso, ip, lang, date_upd)
             VALUES (' . (int) $cart->id . ', 0, ' . (int) $cart->id_customer . ', \'' . pSQL($rule) . '\', \''
                . pSQL(self::deliveryIso($cart)) . '\', \'' . pSQL($ip) . '\', \'' . pSQL($lang) . '\', NOW())
             ON DUPLICATE KEY UPDATE
               ip = IF(id_order = 0 AND VALUES(ip) <> \'\', VALUES(ip), ip),
               lang = IF(id_order = 0 AND VALUES(lang) <> \'\', VALUES(lang), lang),
               rule = IF(id_order = 0, VALUES(rule), rule),
               date_upd = IF(id_order = 0, NOW(), date_upd)'
        );
    }

    public static function forOrder($idOrder)
    {
        self::ensureTable();
        $row = Db::getInstance()->getRow('SELECT * FROM `' . self::table() . '` WHERE id_order = ' . (int) $idOrder);
        return $row ?: null;
    }

    /** Produits du panier soumis à la restriction (même critère que le RPPS : caractéristique « RPPS »). */
    public static function proProducts(Cart $cart)
    {
        $out = [];
        foreach ($cart->getProducts() as $p) {
            $isPro = (bool) Db::getInstance()->getValue(
                'SELECT 1 FROM `' . _DB_PREFIX_ . 'feature_product` fp
                 JOIN `' . _DB_PREFIX_ . 'feature_lang` fl ON fl.id_feature = fp.id_feature
                 WHERE fp.id_product = ' . (int) $p['id_product'] . ' AND fl.name = \'RPPS\''
            );
            if ($isPro) {
                $out[] = ['id_product' => (int) $p['id_product'], 'name' => (string) $p['name'], 'quantity' => (int) $p['cart_quantity']];
            }
        }
        return $out;
    }

    protected static function productsLabel(Cart $cart)
    {
        $parts = [];
        foreach (self::proProducts($cart) as $p) {
            $parts[] = $p['id_product'] . ':' . $p['name'] . ($p['quantity'] > 1 ? ' ×' . $p['quantity'] : '');
        }
        return Tools::substr(implode(' | ', $parts), 0, 4000);
    }
}
