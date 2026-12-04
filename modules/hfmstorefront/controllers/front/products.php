<?php
/**
 * Endpoint catalogue headless : liste + fiche produit, en JSON propre (prix corrects via le moteur PS).
 *   GET ?id_lang=&id_currency=[&id_customer=]&limit=&page=&id_category=   -> liste de cartes produit
 *   GET ?id_product=..                                                    -> fiche produit détaillée
 */
require_once _PS_MODULE_DIR_ . 'hfmstorefront/lib/api_base.php';
require_once _PS_MODULE_DIR_ . 'hfmstorefront/lib/cache.php';

class HfmstorefrontProductsModuleFrontController extends HfmStorefrontApiController
{
    public function handleGet()
    {
        $idLang = (int) $this->context->language->id;
        $idCurrency = (int) $this->context->currency->id;
        $idShop = (int) $this->context->shop->id;
        $idProduct = (int) $this->in('id_product');

        // URL headless « parité prod » : /{categorie}/{slug} -> résolution par slug.
        // Le segment catégorie est cosmétique ; on résout par link_rewrite (id_product retourné
        // dans la réponse permet au front de rediriger 301 vers l'URL canonique).
        if (!$idProduct) {
            $slug = (string) $this->in('link_rewrite');
            if ($slug !== '') {
                $idProduct = $this->productIdFromSlug($slug);
                // Slug fourni mais introuvable -> 404 explicite (pas de repli sur la liste complète).
                if (!$idProduct) {
                    return ['error' => 'product_not_found'];
                }
            }
        }

        // Produit discontinué : renvoie le slug de sa catégorie par défaut (produit actif OU inactif)
        // pour que le front redirige 301 une ancienne URL produit indexée vers sa catégorie.
        $discSlug = (string) $this->in('disc_slug');
        if ($discSlug !== '') {
            $key = HfmCache::key(HfmCache::TAG_PRODUCTS, 'disc', ['slug' => $discSlug, 'id_lang' => $idLang, 'id_shop' => $idShop]);
            return HfmCache::remember($key, HfmCache::TTL_PRODUCTS, function () use ($discSlug, $idLang) {
                return ['discontinued_category' => $this->discontinuedCategory($discSlug, $idLang)];
            });
        }

        // Avis BOUTIQUE (home) : vraies statistiques Société des Avis Garantis + derniers avis réels.
        // Remplace les témoignages et le « 4,8/5 — 2 412 avis » codés en dur côté front, qui
        // n'existaient pas chez SAG (pratique commerciale trompeuse).
        if ((string) $this->in('action') === 'shop-reviews') {
            $limit = max(1, min(6, (int) $this->in('limit', 3)));
            $key = HfmCache::key(HfmCache::TAG_REVIEWS, 'shop-reviews', ['id_lang' => $idLang, 'limit' => $limit]);
            return HfmCache::remember($key, HfmCache::TTL_REVIEWS, function () use ($idLang, $limit) {
                return $this->shopReviews($idLang, $limit);
            });
        }

        // Comparateur : cartes + caractéristiques pour une liste d'ids (max 4, comme l'ancien site).
        // NB : aujourd'hui la matière est maigre (4 produits actifs sur 578 ont une caractéristique
        // non vide) -> le tableau s'appuie surtout sur prix/marque/dispo. Il se remplira de lui-même
        // quand les fiches produit seront refondues, sans toucher à ce code.
        if ((string) $this->in('action') === 'compare') {
            $ids = $this->parseIds((string) $this->in('ids'), 4);
            if (!$ids) {
                return ['items' => []];
            }
            $key = HfmCache::key(HfmCache::TAG_PRODUCTS, 'compare', [
                'ids' => implode(',', $ids),
                'id_lang' => $idLang,
                'id_shop' => $idShop,
                'id_currency' => $idCurrency,
            ]);
            return HfmCache::remember($key, HfmCache::TTL_PRODUCTS, function () use ($ids, $idLang) {
                $cards = $this->cardsForIds($ids, $idLang);
                $items = [];
                foreach ($ids as $id) {
                    if (!isset($cards[$id])) {
                        continue;
                    }
                    $p = new Product($id, false, $idLang);
                    $features = [];
                    if (Validate::isLoadedObject($p)) {
                        foreach ($p->getFrontFeatures($idLang) as $f) {
                            // Caractéristique sans valeur = bruit dans un tableau comparatif.
                            if (trim((string) $f['value']) !== '') {
                                $features[] = ['name' => $f['name'], 'value' => $f['value']];
                            }
                        }
                    }
                    $items[] = array_merge($cards[$id], ['features' => $features]);
                }
                return ['items' => $items];
            });
        }

        // Cartes produit pour une LISTE d'ids, dans l'ordre demandé (« Déjà vus » : l'ordre porte
        // l'information de récence). Les ids inconnus/inactifs sont simplement omis.
        $idsRaw = (string) $this->in('ids');
        if ($idsRaw !== '') {
            $ids = $this->parseIds($idsRaw, 24);
            if (!$ids) {
                return ['products' => []];
            }
            $key = HfmCache::key(HfmCache::TAG_PRODUCTS, 'byids', [
                'ids' => implode(',', $ids),
                'id_lang' => $idLang,
                'id_shop' => $idShop,
                'id_currency' => $idCurrency,
            ]);
            return HfmCache::remember($key, HfmCache::TTL_PRODUCTS, function () use ($ids, $idLang) {
                $cards = $this->cardsForIds($ids, $idLang);
                $out = [];
                foreach ($ids as $id) {
                    if (isset($cards[$id])) {
                        $out[] = $cards[$id];
                    }
                }
                return ['products' => $out];
            });
        }

        // Carte des slugs par langue de TOUS les produits actifs (pour l'hreflang du sitemap).
        // Sortie compacte { items: [ { id, alt: { <id_lang>: { c: catSlug, s: slug } } } ] }.
        if ((string) $this->in('action') === 'slugmap') {
            $key = HfmCache::key(HfmCache::TAG_PRODUCTS, 'slugmap', ['id_shop' => $idShop]);
            return HfmCache::remember($key, HfmCache::TTL_PRODUCTS, function () use ($idShop) {
                return ['items' => $this->slugMap($idShop)];
            });
        }

        // Cross-selling d'une fiche produit (accessoires, marque, catégorie, zone).
        $idRelated = (int) $this->in('related');
        if ($idRelated) {
            $key = HfmCache::key(HfmCache::TAG_PRODUCTS, 'related', [
                'id_product' => $idRelated,
                'id_lang' => $idLang,
                'id_shop' => $idShop,
                'id_currency' => $idCurrency,
            ]);
            return HfmCache::remember($key, HfmCache::TTL_PRODUCTS, function () use ($idRelated, $idLang) {
                return $this->related($idRelated, $idLang);
            });
        }

        // Lectures publiques -> cacheables (tag products, TTL 300).
        if ($idProduct) {
            // Fiche : clé = id_product + id_lang (+ shop/devise pour cohérence prix).
            $key = HfmCache::key(HfmCache::TAG_PRODUCTS, 'single', [
                'id_product' => $idProduct,
                'id_lang' => $idLang,
                'id_shop' => $idShop,
                'id_currency' => $idCurrency,
            ]);
            $res = HfmCache::remember($key, HfmCache::TTL_PRODUCTS, function () use ($idProduct, $idLang) {
                return $this->single($idProduct, $idLang);
            });
            // Slug trouvé dans une AUTRE langue (étape 4 de productIdFromSlug) : le front redirige vers
            // le slug de la langue demandée (sinon la même fiche répondrait sous deux URL).
            if ($this->slugFromOtherLang && is_array($res) && isset($res['product']) && is_array($res['product'])) {
                $res['product']['slug_from_other_lang'] = true;
            }
            // [04/12/2026] Mentions réglementaires (CE, classe, EUDAMED, injectable) : lues à chaque appel,
            // hors du cache de la fiche, pour qu'une saisie soit prise en compte tout de suite. null = le
            // site n'affiche aucune de ces mentions (lib/compliance.php).
            if (is_array($res) && isset($res['product']) && is_array($res['product'])) {
                $res['product']['compliance'] = HfmCompliance::forProduct($idProduct);
            }
            return $res;
        }

        // Liste : clé = id_category|id_manufacturer|q|filter|order|page|limit|id_lang|id_currency.
        // « order » DOIT figurer dans la clé : deux tris différents ne partagent pas le même cache.
        $key = HfmCache::key(HfmCache::TAG_PRODUCTS, 'list', [
            'id_category' => (int) $this->in('id_category'),
            'id_manufacturer' => (int) $this->in('id_manufacturer'),
            'q' => trim((string) $this->in('q')),
            'filter' => (string) $this->in('filter'),
            'order' => (string) $this->in('order', 'position'),
            'page' => max(1, (int) $this->in('page', 1)),
            'limit' => min(1000, max(1, (int) $this->in('limit', 24))),
            'id_lang' => $idLang,
            'id_shop' => $idShop,
            'id_currency' => $idCurrency,
        ]);
        return HfmCache::remember($key, HfmCache::TTL_PRODUCTS, function () use ($idLang) {
            return $this->listing($idLang);
        });
    }

    protected function listing($idLang)
    {
        // Plafond 1000 : garde-fou anti-DoS conservé. La VRAIE pagination se fait désormais côté
        // front (infinite scroll, ~48/page) qui demande page 2, 3… à la demande ; le catalogue ne
        // « charge plus tout ». On renvoie aussi le TOTAL du filtre courant (avant pagination) pour
        // que le front sache quand s'arrêter (hasMore = chargés < total).
        $limit = min(1000, max(1, (int) $this->in('limit', 24)));
        $page = max(1, (int) $this->in('page', 1));
        $start = ($page - 1) * $limit;
        $idCategory = (int) $this->in('id_category');
        $idManufacturer = (int) $this->in('id_manufacturer');
        $q = trim((string) $this->in('q'));
        // Filtres dynamiques de l'onglet « Promos & Top » (pas des catégories).
        $filter = (string) $this->in('filter');
        // Tri demandé : position (défaut) | name-asc | price-asc | price-desc.
        $order = (string) $this->in('order', 'position');

        $total = 0;
        $blocked = HfmCountryRules::blockedForVisitor();
        if ($q === '' && $filter === '' && $order === 'position') {
            // Tri par défaut : ordre du catalogue, mais produits achetables d'abord (en stock, puis
            // sur commande, puis indisponibles) — audit parcours 27/10, M6 : « Juvederm Volite
            // indisponible en 1re position ». Le classement doit précéder la pagination : on prend
            // tous les ids dans l'ordre (SQL léger), on classe, puis on découpe la page.
            $allIds = $this->defaultOrderIds($idCategory, $idManufacturer, $idLang);
            if ($blocked) {
                $allIds = array_values(array_diff($allIds, $blocked));
            }
            $allIds = $this->availableFirst($allIds);
            $total = count($allIds);
            $rows = array_map(function ($id) { return ['id_product' => $id]; }, array_slice($allIds, $start, $limit));
        } elseif ($blocked && $q === '') {
            // Pays avec produits interdits (aujourd'hui US/JP) : on récupère la liste complète du
            // filtre courant, on retire les interdits, PUIS on pagine -> total et pages exacts.
            if ($filter !== '') {
                $all = $this->filtered($filter, $idLang, 1, 1000);
            } elseif ($idManufacturer) {
                list($orderBy, $orderWay) = $this->orderFor($order, 'manufacturer');
                $all = Manufacturer::getProducts($idManufacturer, $idLang, 1, 1000, $orderBy, $orderWay);
            } elseif ($idCategory) {
                list($orderBy, $orderWay) = $this->orderFor($order, 'category');
                $all = (new Category($idCategory, $idLang))->getProducts($idLang, 1, 1000, $orderBy, $orderWay);
            } else {
                list($orderBy, $orderWay) = $this->orderFor($order, 'all');
                $all = Product::getProducts($idLang, 0, 1000, $orderBy, $orderWay, false, true);
            }
            $allIds = array_values(array_diff(array_map(function ($r) { return (int) $r['id_product']; }, (array) $all), $blocked));
            $total = count($allIds);
            $rows = array_map(function ($id) { return ['id_product' => $id]; }, array_slice($allIds, $start, $limit));
        } elseif ($q !== '') {
            // Recherche : ids des produits ACTIFS et visibles en recherche, filtrés AVANT pagination
            // (Product::searchByName renvoyait aussi les inactifs : la page 1 perdait des résultats,
            // ex. « hyamira » -> 11 trouvés dont 5 inactifs -> Hyamira Forte absent). Le tri « order »
            // ne s'applique pas : ordre de pertinence (nom commençant par la requête, puis alphabétique).
            $allIds = $this->searchIds($q, $idLang);
            if ($blocked) {
                $allIds = array_values(array_diff($allIds, $blocked));
            }
            $total = count($allIds);
            $ids = array_slice($allIds, $start, $limit);
            $rows = array_map(function ($id) { return ['id_product' => $id]; }, $ids);
        } elseif ($filter === 'promo') {
            // Promotions (M6) : seulement des produits achetables (5 sur 6 étaient indisponibles),
            // sans doublon, en stock d'abord.
            $allIds = array_values(array_unique(array_map(function ($r) { return (int) $r['id_product']; }, $this->filtered('promo', $idLang, 1, 1000))));
            $allIds = array_values(array_diff($this->availableFirst($allIds), $this->unavailableIds($allIds)));
            $total = count($allIds);
            $rows = array_map(function ($id) { return ['id_product' => $id]; }, array_slice($allIds, $start, $limit));
        } elseif ($filter !== '') {
            $rows = $this->filtered($filter, $idLang, $page, $limit);
            $total = $this->filteredTotal($filter, $idLang);
        } elseif ($idManufacturer) {
            list($orderBy, $orderWay) = $this->orderFor($order, 'manufacturer');
            $rows = Manufacturer::getProducts($idManufacturer, $idLang, $page, $limit, $orderBy, $orderWay);
            $total = (int) Manufacturer::getProducts($idManufacturer, $idLang, 1, 1, null, null, true);
        } elseif ($idCategory) {
            list($orderBy, $orderWay) = $this->orderFor($order, 'category');
            $category = new Category($idCategory, $idLang);
            $rows = $category->getProducts($idLang, $page, $limit, $orderBy, $orderWay);
            // 6e argument getTotal=true -> compte les produits de la catégorie (mêmes filtres actif/visibilité).
            $total = (int) $category->getProducts($idLang, 1, 1, null, null, true);
        } else {
            list($orderBy, $orderWay) = $this->orderFor($order, 'all');
            $rows = Product::getProducts($idLang, $start, $limit, $orderBy, $orderWay, false, true);
            $total = $this->allProductsTotal($idLang);
        }
        // Batch : une seule passe groupée pour toutes les cartes de la liste.
        $ids = array_map(function ($r) { return (int) $r['id_product']; }, (array) $rows);
        $cards = $this->cardsForIds($ids, $idLang);
        $items = [];
        foreach ($ids as $id) {
            if (isset($cards[$id])) {
                $items[] = $cards[$id];
            }
        }
        return ['page' => $page, 'limit' => $limit, 'total' => (int) $total, 'count' => count($items), 'products' => $items];
    }

    /**
     * Ids des produits actifs, visibles en recherche (visibility both|search), dont CHAQUE mot de la
     * requête apparaît dans le nom (langue courante), la marque, la référence, l'EAN ou la
     * description (« canule » : 9 résultats sur le nom seul contre 35 avec les descriptions, le
     * site actuel en trouvait 37 — audit parcours 27/10). Ordre : nom commençant par la requête,
     * puis tous les mots dans le nom, puis le reste ; alphabétique à égalité. Avec moins de 5
     * résultats, une recherche tolérante aux fautes de frappe complète (« profilo » -> Profhilo).
     * Plafond 1000 (garde-fou).
     */
    protected function searchIds($q, $idLang)
    {
        $words = array_values(array_filter(preg_split('/\s+/u', Tools::strtolower(trim((string) $q))), function ($w) {
            return Tools::strlen($w) >= 1;
        }));
        if (!$words) {
            return [];
        }
        $words = array_slice($words, 0, 6);
        $conds = [];
        $inName = [];
        foreach ($words as $w) {
            $like = '\'%' . pSQL(addcslashes($w, '%_')) . '%\'';
            $conds[] = '(pl.name LIKE ' . $like . ' OR m.name LIKE ' . $like . ' OR p.reference LIKE ' . $like
                . ' OR p.ean13 LIKE ' . $like . ' OR pl.description_short LIKE ' . $like . ' OR pl.description LIKE ' . $like . ')';
            $inName[] = '(pl.name LIKE ' . $like . ' OR m.name LIKE ' . $like . ')';
        }
        $prefix = '\'' . pSQL(addcslashes(Tools::strtolower(trim((string) $q)), '%_')) . '%\'';
        $idShop = (int) $this->context->shop->id;
        $rows = Db::getInstance()->executeS(
            'SELECT DISTINCT p.id_product, pl.name, (pl.name LIKE ' . $prefix . ') AS starts, (' . implode(' AND ', $inName) . ') AS in_name
             FROM `' . _DB_PREFIX_ . 'product` p
             INNER JOIN `' . _DB_PREFIX_ . 'product_shop` ps ON ps.id_product = p.id_product AND ps.id_shop = ' . $idShop . '
             INNER JOIN `' . _DB_PREFIX_ . 'product_lang` pl ON pl.id_product = p.id_product AND pl.id_lang = ' . (int) $idLang . ' AND pl.id_shop = ' . $idShop . '
             LEFT JOIN `' . _DB_PREFIX_ . 'manufacturer` m ON m.id_manufacturer = p.id_manufacturer
             WHERE ps.active = 1 AND ps.visibility IN (\'both\', \'search\') AND ' . implode(' AND ', $conds) . '
             ORDER BY starts DESC, in_name DESC, pl.name ASC
             LIMIT 1000'
        );
        $ids = array_map(function ($r) { return (int) $r['id_product']; }, (array) $rows);
        if (count($ids) < 5) {
            // Peu ou pas de résultats exacts : on complète avec les noms proches.
            $ids = array_values(array_unique(array_merge($ids, $this->fuzzySearchIds($words, $idLang))));
        }
        return $ids;
    }

    /**
     * Repli tolérant aux fautes : chaque mot de 4 lettres ou plus doit être proche (distance de
     * Levenshtein ≤ 1, ≤ 2 à partir de 7 lettres) d'un mot du nom ou de la marque d'un produit.
     * Calculé en PHP sur les noms des produits actifs (quelques centaines).
     */
    protected function fuzzySearchIds(array $words, $idLang)
    {
        $words = array_values(array_filter($words, function ($w) { return Tools::strlen($w) >= 4; }));
        if (!$words) {
            return [];
        }
        $idShop = (int) $this->context->shop->id;
        $rows = Db::getInstance()->executeS(
            'SELECT p.id_product, pl.name, IFNULL(m.name, \'\') AS brand
             FROM `' . _DB_PREFIX_ . 'product` p
             INNER JOIN `' . _DB_PREFIX_ . 'product_shop` ps ON ps.id_product = p.id_product AND ps.id_shop = ' . $idShop . '
             INNER JOIN `' . _DB_PREFIX_ . 'product_lang` pl ON pl.id_product = p.id_product AND pl.id_lang = ' . (int) $idLang . ' AND pl.id_shop = ' . $idShop . '
             LEFT JOIN `' . _DB_PREFIX_ . 'manufacturer` m ON m.id_manufacturer = p.id_manufacturer
             WHERE ps.active = 1 AND ps.visibility IN (\'both\', \'search\')
             ORDER BY pl.name ASC'
        );
        $norm = function ($s) {
            $s = Tools::strtolower(Tools::replaceAccentedChars((string) $s));
            return preg_split('/[^a-z0-9]+/', $s, -1, PREG_SPLIT_NO_EMPTY);
        };
        $queryWords = array_map(function ($w) use ($norm) { return implode('', $norm($w)); }, $words);
        $ids = [];
        foreach ((array) $rows as $r) {
            $tokens = $norm($r['name'] . ' ' . $r['brand']);
            $all = true;
            foreach ($queryWords as $qw) {
                $max = Tools::strlen($qw) >= 7 ? 2 : 1;
                $hit = false;
                foreach ($tokens as $t) {
                    if (abs(Tools::strlen($t) - Tools::strlen($qw)) <= $max && levenshtein($qw, $t) <= $max) {
                        $hit = true;
                        break;
                    }
                }
                if (!$hit) {
                    $all = false;
                    break;
                }
            }
            if ($all) {
                $ids[] = (int) $r['id_product'];
            }
        }
        return array_slice($ids, 0, 1000);
    }

    /**
     * Mappe le tri demandé par le front -> couple (orderBy, orderWay) de PrestaShop.
     *   position (défaut) | name-asc | price-asc | price-desc
     *
     * NOTE HONNÊTE (tri prix) : l'ordre s'appuie sur la colonne `price` de base du produit
     * (product_shop.price). Le prix FINAL réellement affiché sur la carte (specific_price,
     * promotions, remises groupe/quantité via getPriceStatic) n'est PAS triable en SQL simple :
     * l'ordre peut donc différer à la marge du prix affiché. Limitation PrestaShop assumée.
     *
     * @param string $order  clé de tri front
     * @param string $source 'category' | 'manufacturer' | 'all' (pour le défaut « position »)
     *
     * @return array{0:string,1:string} [orderBy, orderWay]
     */
    protected function orderFor($order, $source)
    {
        switch ($order) {
            case 'name-asc':
                return ['name', 'ASC'];
            case 'price-asc':
                return ['price', 'ASC'];
            case 'price-desc':
                return ['price', 'DESC'];
            case 'position':
            default:
                // « position » = ordre catalogue PS (drag-drop BO). Hors catégorie (liste « tout le
                // catalogue »), la position n'existe pas -> on garde l'ordre historique id_product DESC.
                // Pour un fabricant, PS remappe lui-même « position » -> nom.
                return $source === 'all' ? ['id_product', 'DESC'] : ['position', 'ASC'];
        }
    }

    /**
     * Ids dans l'ordre « position » (même population que Category::getProducts /
     * Manufacturer::getProducts / Product::getProducts en front : actifs, visibles en catalogue).
     * Catégorie : position du BO ; marque : nom ; catalogue complet : plus récents d'abord.
     */
    protected function defaultOrderIds($idCategory, $idManufacturer, $idLang)
    {
        $p = _DB_PREFIX_;
        $idShop = (int) $this->context->shop->id;
        $base = "FROM `{$p}product` pr
                 INNER JOIN `{$p}product_shop` ps ON ps.id_product = pr.id_product AND ps.id_shop = $idShop
                    AND ps.active = 1 AND ps.visibility IN ('both', 'catalog')";
        if ($idCategory) {
            $sql = "SELECT pr.id_product $base
                    INNER JOIN `{$p}category_product` cp ON cp.id_product = pr.id_product AND cp.id_category = " . (int) $idCategory . '
                    ORDER BY cp.position ASC, pr.id_product DESC';
        } elseif ($idManufacturer) {
            $sql = "SELECT pr.id_product $base
                    INNER JOIN `{$p}product_lang` pl ON pl.id_product = pr.id_product AND pl.id_lang = " . (int) $idLang . " AND pl.id_shop = $idShop
                    WHERE pr.id_manufacturer = " . (int) $idManufacturer . '
                    ORDER BY pl.name ASC';
        } else {
            $sql = "SELECT pr.id_product $base ORDER BY pr.id_product DESC";
        }
        return array_map('intval', array_column((array) Db::getInstance()->executeS($sql . ' LIMIT 2000'), 'id_product'));
    }

    /**
     * Classement stable : en stock, puis sur commande (vente hors stock autorisée), puis
     * indisponibles — même règle que availability() et que le panier.
     */
    protected function availableFirst(array $ids)
    {
        if (!$ids) {
            return [];
        }
        $globalAllow = (int) Configuration::get('PS_ORDER_OUT_OF_STOCK') === 1;
        $rank = [];
        foreach ((array) Db::getInstance()->executeS(
            'SELECT id_product, quantity, out_of_stock FROM `' . _DB_PREFIX_ . 'stock_available`
             WHERE id_product_attribute = 0
               AND id_product IN (' . implode(',', array_map('intval', $ids)) . ')'
        ) as $r) {
            $oos = (int) $r['out_of_stock'];
            $rank[(int) $r['id_product']] = (int) $r['quantity'] > 0 ? 0
                : (($oos === 1 || ($oos === 2 && $globalAllow)) ? 1 : 2);
        }
        $pos = array_flip($ids);
        usort($ids, function ($a, $b) use ($rank, $pos) {
            $ra = isset($rank[$a]) ? $rank[$a] : 2;
            $rb = isset($rank[$b]) ? $rank[$b] : 2;
            return $ra === $rb ? $pos[$a] - $pos[$b] : $ra - $rb;
        });
        return $ids;
    }

    /** Parmi $ids, ceux qui ne sont ni en stock ni vendables hors stock. */
    protected function unavailableIds(array $ids)
    {
        if (!$ids) {
            return [];
        }
        $globalAllow = (int) Configuration::get('PS_ORDER_OUT_OF_STOCK') === 1;
        $out = [];
        foreach ((array) Db::getInstance()->executeS(
            'SELECT id_product, quantity, out_of_stock FROM `' . _DB_PREFIX_ . 'stock_available`
             WHERE id_product_attribute = 0 AND id_product IN (' . implode(',', array_map('intval', $ids)) . ')'
        ) as $r) {
            $oos = (int) $r['out_of_stock'];
            if ((int) $r['quantity'] <= 0 && !($oos === 1 || ($oos === 2 && $globalAllow))) {
                $out[] = (int) $r['id_product'];
            }
        }
        return $out;
    }

    /** Total du catalogue complet (mêmes conditions que Product::getProducts en front : actif + visible). */
    protected function allProductsTotal($idLang)
    {
        $idShop = (int) $this->context->shop->id;
        return (int) Db::getInstance()->getValue(
            'SELECT COUNT(DISTINCT p.id_product)
             FROM ' . _DB_PREFIX_ . 'product p
             INNER JOIN ' . _DB_PREFIX_ . 'product_shop ps
                ON (ps.id_product = p.id_product AND ps.id_shop = ' . $idShop . '
                    AND ps.active = 1 AND ps.visibility IN ("both","catalog"))
             INNER JOIN ' . _DB_PREFIX_ . 'product_lang pl
                ON (pl.id_product = p.id_product AND pl.id_lang = ' . (int) $idLang . ' AND pl.id_shop = ' . $idShop . ')'
        );
    }

    /**
     * Total d'un filtre « Promos & Top » (avant pagination), pour la même population que filtered() :
     *   new/promo -> compteur natif PS ; best -> pas de compteur natif (compte les produits vendus,
     *   actifs & visibles, comme getBestSalesLight) ; nolido -> COUNT du même SQL.
     */
    protected function filteredTotal($filter, $idLang)
    {
        $idShop = (int) $this->context->shop->id;
        switch ($filter) {
            case 'new':
                return (int) Product::getNewProducts($idLang, 1, 1, true);
            case 'promo':
                return (int) Product::getPricesDrop($idLang, 1, 1, true);
            case 'best':
                return (int) Db::getInstance()->getValue(
                    'SELECT COUNT(DISTINCT ps.id_product)
                     FROM ' . _DB_PREFIX_ . 'product_sale ps
                     INNER JOIN ' . _DB_PREFIX_ . 'product p ON p.id_product = ps.id_product
                     INNER JOIN ' . _DB_PREFIX_ . 'product_shop pshop
                        ON (pshop.id_product = p.id_product AND pshop.id_shop = ' . $idShop . ' AND pshop.active = 1)
                     WHERE p.visibility != "none"'
                );
            case 'nolido':
                return (int) Db::getInstance()->getValue(
                    'SELECT COUNT(DISTINCT p.id_product)
                     FROM ' . _DB_PREFIX_ . 'product p
                     INNER JOIN ' . _DB_PREFIX_ . 'product_shop ps
                        ON (ps.id_product = p.id_product AND ps.id_shop = ' . $idShop . ' AND ps.active = 1 AND ps.visibility != "none")
                     INNER JOIN ' . _DB_PREFIX_ . 'product_lang pl
                        ON (pl.id_product = p.id_product AND pl.id_lang = ' . (int) $idLang . ' AND pl.id_shop = ' . $idShop . ')
                     WHERE pl.name NOT LIKE "%lidoca%"'
                );
            default:
                return 0;
        }
    }

    /**
     * Listes dynamiques de l'onglet « Promos & Top » :
     *   new     -> nouveautés (moteur PS)
     *   best    -> meilleures ventes (moteur PS)
     *   promo   -> prix en baisse / promotions (moteur PS)
     *   nolido  -> produits SANS lidocaïne (le complément de la recherche « lidocaïne »)
     * Renvoie un tableau de lignes contenant au moins 'id_product'.
     */
    protected function filtered($filter, $idLang, $page, $limit)
    {
        // NB conventions PS : getNewProducts / getPricesDrop attendent un numéro de page
        // 1-based ; getBestSalesLight est 0-based. Passer un offset comme numéro de page
        // (bug d'origine) faisait sauter offset*limit produits dès la page 2.
        $start = ($page - 1) * $limit;
        switch ($filter) {
            case 'new':
                return (array) Product::getNewProducts($idLang, $page, $limit);
            case 'best':
                return (array) ProductSale::getBestSalesLight($idLang, $page - 1, $limit);
            case 'promo':
                return (array) Product::getPricesDrop($idLang, $page, $limit);
            case 'nolido':
                $idShop = (int) $this->context->shop->id;
                $sql = 'SELECT p.id_product
                        FROM ' . _DB_PREFIX_ . 'product p
                        INNER JOIN ' . _DB_PREFIX_ . 'product_shop ps
                            ON (ps.id_product = p.id_product AND ps.id_shop = ' . $idShop . ' AND ps.active = 1 AND ps.visibility != "none")
                        INNER JOIN ' . _DB_PREFIX_ . 'product_lang pl
                            ON (pl.id_product = p.id_product AND pl.id_lang = ' . (int) $idLang . ' AND pl.id_shop = ' . $idShop . ')
                        WHERE pl.name NOT LIKE "%lidoca%"
                        ORDER BY p.id_product DESC
                        LIMIT ' . (int) $start . ', ' . (int) $limit;
                return (array) Db::getInstance()->executeS($sql, true, false);
            default:
                return [];
        }
    }

    /**
     * Cross-selling de la fiche produit, en un appel :
     *   bought_together  accessoires PrestaShop du produit (croisement curatif BO)
     *   you_may_like     mélange marque + catégorie (recommandations génériques)
     *   brand            autres produits de la même marque (+ id/nom pour le lien)
     *   category         autres produits de la catégorie par défaut
     *   zone             autres produits de la même zone (catégories filles de « Par zone »)
     * Chaque produit n'apparaît que dans UNE section (dédoublonnage en cascade).
     */
    protected function related($idProduct, $idLang)
    {
        $p = new Product($idProduct, false, $idLang);
        if (!Validate::isLoadedObject($p)) {
            return ['error' => 'product_not_found'];
        }

        $seen = [$idProduct => true];
        // Transforme des lignes produit en cartes uniques (jamais déjà vues).
        // Transforme des lignes produit en cartes uniques (jamais déjà vues), en
        // GROUPANT le chargement (cardsForIds) : ~5 requêtes par section au lieu de N.
        $cards = function ($rows, $max) use (&$seen, $idLang) {
            $ids = [];
            foreach ((array) $rows as $r) {
                $id = (int) (isset($r['id_product']) ? $r['id_product'] : 0);
                if ($id && !isset($seen[$id])) {
                    $ids[] = $id;
                }
            }
            $loaded = $this->cardsForIds($ids, $idLang);
            $out = [];
            foreach ($ids as $id) {
                if (count($out) >= $max) {
                    break;
                }
                if (isset($loaded[$id]) && !isset($seen[$id])) {
                    $seen[$id] = true;
                    $out[] = $loaded[$id];
                }
            }
            return $out;
        };

        // 1) Accessoires (croisement curatif renseigné dans le BO).
        $boughtTogether = $cards(Product::getAccessoriesLight($idLang, $idProduct), 4);

        // Viviers marque / catégorie / zone (élargis, dédoublonnés à la sélection).
        $brandRows = $p->id_manufacturer
            ? (array) Manufacturer::getProducts((int) $p->id_manufacturer, $idLang, 1, 24, 'id_product', 'DESC')
            : [];
        $catRows = [];
        $catName = '';
        if ((int) $p->id_category_default) {
            $cat = new Category((int) $p->id_category_default, $idLang);
            if (Validate::isLoadedObject($cat)) {
                $catName = (string) $cat->name;
                $catRows = (array) $cat->getProducts($idLang, 1, 24, 'id_product', 'DESC');
            }
        }
        // Zone : première catégorie du produit fille de la racine « Par zone » (302).
        $zoneId = (int) Db::getInstance()->getValue(
            'SELECT cp.id_category FROM ' . _DB_PREFIX_ . 'category_product cp
             INNER JOIN ' . _DB_PREFIX_ . 'category c ON c.id_category = cp.id_category AND c.id_parent = 302
             WHERE cp.id_product = ' . (int) $idProduct . ' ORDER BY cp.id_category'
        );
        $zoneRows = [];
        $zoneName = '';
        if ($zoneId) {
            $zoneCat = new Category($zoneId, $idLang);
            if (Validate::isLoadedObject($zoneCat)) {
                $zoneName = (string) $zoneCat->name;
                $zoneRows = (array) $zoneCat->getProducts($idLang, 1, 24, 'id_product', 'DESC');
            }
        }

        // 2-4) Sections spécifiques d'abord (elles ont priorité sur le mélange générique).
        $brand = [
            'id_manufacturer' => (int) $p->id_manufacturer,
            'name' => $p->id_manufacturer ? (string) Manufacturer::getNameById((int) $p->id_manufacturer) : '',
            'products' => $cards($brandRows, 8),
        ];
        $category = [
            'id_category' => (int) $p->id_category_default,
            'name' => $catName,
            'products' => $cards($catRows, 8),
        ];
        $zone = [
            'id_category' => $zoneId,
            'name' => $zoneName,
            'products' => $cards($zoneRows, 8),
        ];

        // 5) « Vous aimerez aussi » : marque et catégorie entrelacées (le reste).
        $mixRows = [];
        $max = max(count($brandRows), count($catRows));
        for ($i = 0; $i < $max; $i++) {
            if (isset($brandRows[$i])) {
                $mixRows[] = $brandRows[$i];
            }
            if (isset($catRows[$i])) {
                $mixRows[] = $catRows[$i];
            }
        }
        $youMayLike = $cards($mixRows, 12);

        return [
            'bought_together' => $boughtTogether,
            'you_may_like' => $youMayLike,
            'brand' => $brand,
            'category' => $category,
            'zone' => $zone,
        ];
    }

    /**
     * Disponibilité en 3 états, pour des CTA distincts côté front :
     *   in_stock     quantité > 0
     *   backorder    épuisé mais commandable (précommande, out_of_stock résolu via le réglage global)
     *   unavailable  épuisé et non commandable
     */
    protected function availability($idProduct, $qty)
    {
        if ((int) $qty > 0) {
            return 'in_stock';
        }
        $backorder = Product::isAvailableWhenOutOfStock((int) StockAvailable::outOfStock((int) $idProduct));

        return $backorder ? 'backorder' : 'unavailable';
    }

    protected function card($idProduct, $idLang)
    {
        $cards = $this->cardsForIds([(int) $idProduct], $idLang);
        return isset($cards[(int) $idProduct]) ? $cards[(int) $idProduct] : null;
    }

    /**
     * Construit les cartes produit d'une LISTE d'ids en ~5 requêtes GROUPÉES au lieu
     * d'une boucle N+1 (elle faisait new Product + getCover + getQuantity + outOfStock
     * + rpps par produit, soit ~1800 requêtes pour 300 cartes). Seul le prix reste
     * calculé par produit via le moteur PS (getPriceStatic, résultat identique à
     * getPrice) — irréductible et correct.
     *
     * @param int[] $ids
     * @param int   $idLang
     *
     * @return array<int, array> [id_product => carte] ; produits inactifs absents.
     */
    protected function cardsForIds(array $ids, $idLang)
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        // Produits interdits dans le pays du visiteur (blockproductsbycountry) : jamais listés.
        $blocked = HfmCountryRules::blockedForVisitor();
        if ($blocked) {
            $ids = array_values(array_diff($ids, $blocked));
        }
        if (empty($ids)) {
            return [];
        }
        $idLang = (int) $idLang;
        $idShop = (int) $this->context->shop->id;
        $in = implode(',', $ids);
        $db = Db::getInstance();

        // 1) Champs de base (produits ACTIFS uniquement) + nom localisé + marque.
        $base = [];
        $rows = $db->executeS(
            'SELECT p.id_product, p.id_manufacturer, p.reference, pl.name, pl.link_rewrite, m.name AS brand
             FROM ' . _DB_PREFIX_ . 'product p
             INNER JOIN ' . _DB_PREFIX_ . 'product_shop ps
                ON (ps.id_product = p.id_product AND ps.id_shop = ' . $idShop . ' AND ps.active = 1)
             INNER JOIN ' . _DB_PREFIX_ . 'product_lang pl
                ON (pl.id_product = p.id_product AND pl.id_lang = ' . $idLang . ' AND pl.id_shop = ' . $idShop . ')
             LEFT JOIN ' . _DB_PREFIX_ . 'manufacturer m ON m.id_manufacturer = p.id_manufacturer
             WHERE p.id_product IN (' . $in . ')'
        );
        foreach ((array) $rows as $r) {
            $base[(int) $r['id_product']] = $r;
        }
        if (empty($base)) {
            return [];
        }

        // 2) Couvertures (une image de couverture par produit).
        $covers = [];
        $rows = $db->executeS(
            'SELECT id_product, id_image FROM ' . _DB_PREFIX_ . 'image
             WHERE cover = 1 AND id_product IN (' . $in . ')'
        );
        foreach ((array) $rows as $r) {
            $covers[(int) $r['id_product']] = (int) $r['id_image'];
        }

        // 3) Stock (quantité + réglage out_of_stock) — pour la dispo en 3 états.
        $stock = [];
        $rows = $db->executeS(
            'SELECT id_product, quantity, out_of_stock FROM ' . _DB_PREFIX_ . 'stock_available
             WHERE id_product IN (' . $in . ') AND id_product_attribute = 0 AND id_shop = ' . $idShop
        );
        foreach ((array) $rows as $r) {
            $stock[(int) $r['id_product']] = ['qty' => (int) $r['quantity'], 'oos' => (int) $r['out_of_stock']];
        }

        // 4) Flag RPPS (produits réservés aux professionnels).
        $rpps = [];
        $rows = $db->executeS(
            'SELECT DISTINCT fp.id_product FROM ' . _DB_PREFIX_ . 'feature_product fp
             JOIN ' . _DB_PREFIX_ . 'feature_lang fl ON fl.id_feature = fp.id_feature
             WHERE fl.name = \'RPPS\' AND fp.id_product IN (' . $in . ')'
        );
        foreach ((array) $rows as $r) {
            $rpps[(int) $r['id_product']] = true;
        }

        // 5) Slug de la catégorie par défaut (pour l'URL /{categorie}/{slug}).
        $catSlug = [];
        $rows = $db->executeS(
            'SELECT p.id_product, cl.link_rewrite AS cat_slug
             FROM ' . _DB_PREFIX_ . 'product p
             INNER JOIN ' . _DB_PREFIX_ . 'category_lang cl
                ON (cl.id_category = p.id_category_default AND cl.id_lang = ' . $idLang . ' AND cl.id_shop = ' . $idShop . ')
             WHERE p.id_product IN (' . $in . ')'
        );
        foreach ((array) $rows as $r) {
            $catSlug[(int) $r['id_product']] = $r['cat_slug'];
        }

        // 6) Note moyenne « Société des Avis Garantis » (étoiles sur les cartes), produits notés.
        $ratings = [];
        $rows = $db->executeS(
            'SELECT product_id, rate, reviews_nb FROM `' . _DB_PREFIX_ . 'steavisgarantis_average_rating`
             WHERE id_lang = \'' . (int) $idLang . '\' AND reviews_nb > 0 AND product_id IN (' . $in . ')'
        );
        foreach ((array) $rows as $r) {
            $ratings[(int) $r['product_id']] = [
                'rate' => (float) $r['rate'],
                'count' => (int) $r['reviews_nb'],
            ];
        }

        // 7) Repli des slugs CASSÉS (JA « -1ml »…) : slugs FR/EN, chargés en UNE requête, et
        //    seulement pour les produits dont le slug de la langue courante est dégénéré (aucune
        //    requête si la langue est saine, ex. FR). Le slug reste inchangé pour les produits sains.
        $degenIds = [];
        foreach ($base as $id => $b) {
            if ($this->isDegenerateSlug($b['link_rewrite'])) {
                $degenIds[] = $id;
            }
        }
        $fb = $degenIds ? $this->fallbackSlugs($degenIds) : [];

        // Assemblage — l'ordre d'entrée est préservé (utile pour le tri des listes).
        $out = [];
        foreach ($ids as $id) {
            if (!isset($base[$id])) {
                continue; // produit inactif / hors boutique : exclu comme avant
            }
            $b = $base[$id];
            $qty = isset($stock[$id]) ? $stock[$id]['qty'] : 0;
            $oos = isset($stock[$id]) ? $stock[$id]['oos'] : 0;
            $availability = $this->availabilityFromStock($qty, $oos);
            $idImage = isset($covers[$id]) ? $covers[$id] : 0;
            // Slug de repli si le slug de la langue courante est cassé (sinon : slug d'origine intact).
            $slug = $this->pickHealthySlug(
                $b['link_rewrite'],
                isset($fb[$id][1]) ? $fb[$id][1] : '',
                isset($fb[$id][2]) ? $fb[$id][2] : '',
                $b['name'],
                $b['reference']
            );

            $out[$id] = [
                'id_product' => $id,
                'name' => $b['name'],
                'reference' => $b['reference'],
                'link_rewrite' => $slug,
                'category' => isset($catSlug[$id]) ? $catSlug[$id] : null,
                'rating' => isset($ratings[$id]) ? $ratings[$id] : null,
                'brand' => $b['id_manufacturer'] ? $b['brand'] : null,
                'price_incl_tax' => (float) Tools::ps_round(Product::getPriceStatic($id, true), 2),
                'price_excl_tax' => (float) Tools::ps_round(Product::getPriceStatic($id, false), 2),
                // Prix avant remise : prix barré des cartes (page Promotions, audit 27/10 M6).
                'price_without_reduction_incl_tax' => (float) Tools::ps_round(Product::getPriceStatic($id, true, null, 2, null, false, false), 2),
                'price_without_reduction_excl_tax' => (float) Tools::ps_round(Product::getPriceStatic($id, false, null, 2, null, false, false), 2),
                'image' => $idImage ? $this->context->link->getImageLink($slug, $idImage, 'home_default') : null,
                'quantity' => $qty,
                'available' => $availability !== 'unavailable',
                'availability' => $availability,
                'rpps_required' => isset($rpps[$id]),
            ];
        }
        return $out;
    }

    /**
     * Dispo en 3 états à partir de la quantité et du réglage out_of_stock (0/1/2)
     * DÉJÀ lus en base (pas de requête ici, contrairement à availability()).
     */
    protected function availabilityFromStock($qty, $oos)
    {
        if ((int) $qty > 0) {
            return 'in_stock';
        }
        return Product::isAvailableWhenOutOfStock((int) $oos) ? 'backorder' : 'unavailable';
    }

    /** Slug de la catégorie par défaut d'un produit (ACTIF OU INACTIF) résolu par son slug. null sinon. */
    protected function discontinuedCategory($slug, $idLang)
    {
        $idShop = (int) $this->context->shop->id;
        $idProduct = (int) Db::getInstance()->getValue(
            'SELECT id_product FROM ' . _DB_PREFIX_ . 'product_lang
             WHERE link_rewrite = \'' . pSQL($slug) . '\' AND id_lang = ' . (int) $idLang . '
             ORDER BY id_product DESC'
        );
        if (!$idProduct) {
            return null;
        }
        $idCat = (int) Db::getInstance()->getValue(
            'SELECT id_category_default FROM ' . _DB_PREFIX_ . 'product WHERE id_product = ' . $idProduct
        );
        if (!$idCat) {
            return null;
        }
        $lr = Db::getInstance()->getValue(
            'SELECT link_rewrite FROM ' . _DB_PREFIX_ . 'category_lang
             WHERE id_category = ' . $idCat . ' AND id_lang = ' . (int) $idLang . ' AND id_shop = ' . $idShop
        );
        return $lr ?: null;
    }

    /**
     * Un slug de langue est-il DÉGÉNÉRÉ (inutilisable pour une URL propre) ?
     *   - vide ;
     *   - commence par un tiret (translittération JA qui a vidé le nom -> il ne reste que
     *     le suffixe volume/code : « -1ml », « -nctf-135-ha- », « -516-5ml10 », « -l-1ml2 ») ;
     *   - ne contient QUE des chiffres et des tirets ;
     *   - moins de 2 lettres latines « utiles ».
     * Sains : « hyamira-forte », « juvederm-voluma ».
     */
    protected function isDegenerateSlug($s)
    {
        $s = trim((string) $s);
        if ($s === '' || $s[0] === '-') {
            return true;
        }
        if (preg_match('/^[0-9-]+$/', $s)) {
            return true;
        }
        return preg_match_all('/[a-z]/i', $s) < 2;
    }

    /** Rogne les tirets parasites en tête/fin (réversible via SQL TRIM lors de la résolution). */
    protected function trimDashes($s)
    {
        return trim((string) $s, '-');
    }

    /**
     * Slug de repli VALIDE pour une langue au slug cassé. On NE TOUCHE JAMAIS un slug sain
     * (retour immédiat). Sinon, premier candidat sain parmi, dans l'ordre :
     *   FR (1) brut, EN (2) brut, FR/EN débarrassés d'un tiret parasite, puis (dernier recours)
     *   un slug dérivé du nom (déjà latin) ou de la référence. À défaut : on garde le slug d'origine.
     * Sur ce catalogue, FR/EN (brut ou rogné) couvrent 100 % des 205 slugs JA cassés ; la dérivation
     * nom/référence n'est qu'un garde-fou (jamais atteint ici) — cf. rapport.
     */
    protected function pickHealthySlug($rawSlug, $frSlug, $enSlug, $name = '', $reference = '')
    {
        if (!$this->isDegenerateSlug($rawSlug)) {
            return (string) $rawSlug;
        }
        $candidates = [
            (string) $frSlug,
            (string) $enSlug,
            $this->trimDashes($frSlug),
            $this->trimDashes($enSlug),
            Tools::str2url((string) $name),
            Tools::str2url((string) $reference),
        ];
        foreach ($candidates as $c) {
            if ($c !== '' && !$this->isDegenerateSlug($c)) {
                return $c;
            }
        }
        return (string) $rawSlug;
    }

    /**
     * Slugs FR (1) et EN (2) d'une liste de produits, en une requête groupée.
     * Source de repli des slugs cassés (typiquement le JA). Vide si $ids vide.
     *
     * @return array<int, array<int, string>> [id_product => [id_lang => slug]]
     */
    protected function fallbackSlugs(array $ids)
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (empty($ids)) {
            return [];
        }
        $idShop = (int) $this->context->shop->id;
        $out = [];
        foreach ((array) Db::getInstance()->executeS(
            'SELECT id_product, id_lang, link_rewrite FROM ' . _DB_PREFIX_ . 'product_lang
             WHERE id_shop = ' . $idShop . ' AND id_lang IN (1, 2) AND id_product IN (' . implode(',', $ids) . ')'
        ) as $r) {
            $out[(int) $r['id_product']][(int) $r['id_lang']] = (string) $r['link_rewrite'];
        }
        return $out;
    }

    /**
     * Résout un slug produit (link_rewrite) en id_product actif. Newest gagne (slugs ~uniques).
     *
     * Robuste au REPLI de slug : une langue au slug cassé (JA) est servie avec le slug FR/EN.
     * On résout donc en cascade : (1) langue courante exacte (comportement historique) ; sinon
     * (2) FR/EN exact (le slug de repli qu'on a émis) ; sinon (3) FR/EN une fois les tirets
     * parasites rognés (repli « assaini »). FR est préféré à EN, puis le plus récent.
     */
    /** Vrai quand le slug demandé n'a été trouvé que dans une autre langue (étape 4). */
    protected $slugFromOtherLang = false;

    protected function productIdFromSlug($slug)
    {
        $idShop = (int) $this->context->shop->id;
        $idLang = (int) $this->context->language->id;
        $db = Db::getInstance();
        $s = pSQL((string) $slug);
        $join = ' INNER JOIN ' . _DB_PREFIX_ . 'product_shop ps
                    ON (ps.id_product = pl.id_product AND ps.id_shop = ' . $idShop . ' AND ps.active = 1)';

        // 1) Correspondance exacte dans la langue demandée (inchangé).
        $id = (int) $db->getValue(
            'SELECT pl.id_product FROM ' . _DB_PREFIX_ . 'product_lang pl' . $join . '
             WHERE pl.link_rewrite = \'' . $s . '\' AND pl.id_lang = ' . $idLang . '
             ORDER BY pl.id_product DESC'
        );
        if ($id) {
            return $id;
        }
        // Un slug ENTRANT dégénéré est une vieille URL indexée : elle se résout à l'étape 1
        // (la ligne cassée existe toujours en base). On ne tente le repli FR/EN que pour un slug
        // propre resté introuvable dans la langue courante = le slug de repli qu'on a nous-mêmes servi.
        if (!$this->isDegenerateSlug($slug)) {
            // 2) Le slug servi pour une langue cassée EST un slug FR/EN : on le résout dans ces langues.
            $id = (int) $db->getValue(
                'SELECT pl.id_product FROM ' . _DB_PREFIX_ . 'product_lang pl' . $join . '
                 WHERE pl.link_rewrite = \'' . $s . '\' AND pl.id_lang IN (1, 2)
                 ORDER BY (pl.id_lang = 1) DESC, pl.id_product DESC'
            );
            if ($id) {
                return $id;
            }
            // 3) Repli « assaini » : le slug émis a pu perdre un tiret parasite -> on re-trimme en base.
            $id = (int) $db->getValue(
                'SELECT pl.id_product FROM ' . _DB_PREFIX_ . 'product_lang pl' . $join . '
                 WHERE TRIM(BOTH \'-\' FROM pl.link_rewrite) = \'' . $s . '\' AND pl.id_lang IN (1, 2)
                 ORDER BY (pl.id_lang = 1) DESC, pl.id_product DESC'
            );
            if ($id) {
                return $id;
            }
            // 4) Slug d'une AUTRE langue sous le mauvais préfixe (ex. /ro/riempitivi-dermici/sculptra-2-fiale :
            //    slug italien sous /ro/, constaté le 18/11) : on retrouve le produit dans n'importe quelle
            //    langue ; le front redirige ensuite (301) vers l'URL canonique de la langue demandée.
            $id = (int) $db->getValue(
                'SELECT pl.id_product FROM ' . _DB_PREFIX_ . 'product_lang pl' . $join . '
                 WHERE pl.link_rewrite = \'' . $s . '\'
                 ORDER BY pl.id_product DESC'
            );
            if ($id) {
                $this->slugFromOtherLang = true;
                return $id;
            }
        }
        return 0;
    }

    /** Slug + nom de la catégorie par défaut d'un produit (pour l'URL /{categorie}/{slug}). */
    protected function defaultCategory($idCategoryDefault, $idLang)
    {
        if (!(int) $idCategoryDefault) {
            return [null, null];
        }
        $cat = new Category((int) $idCategoryDefault, (int) $idLang);
        if (!Validate::isLoadedObject($cat)) {
            return [null, null];
        }
        return [$cat->link_rewrite, $cat->name];
    }

    /**
     * Slugs par langue (id_lang => ['category' => ..., 'slug' => ...]) pour des hreflang corrects.
     * Le link_rewrite du produit ET celui de sa catégorie par défaut varient d'une langue à l'autre
     * (ex. FR « vivacy » -> DE « lebhaftigkeit ») : sans ça, l'alternate /de pointerait vers le slug FR
     * (404). Indexé sur id_lang ; le front mappe locale -> id_lang. Ne renvoie que les langues où le
     * produit existe réellement (ligne product_lang présente).
     */
    protected function alternateSlugs($idProduct, $idCategoryDefault, $name = '', $reference = '')
    {
        $idShop = (int) $this->context->shop->id;
        $out = [];
        // INNER JOIN lang active : product_lang porte encore des slugs pour des langues
        // DÉSINSTALLÉES (6 et 7 ici, sur ~325 produits) -> sans ce filtre elles fuiteraient dans
        // chaque réponse (bloat) et piégeraient tout consommateur qui itère les clés de la map.
        $rows = Db::getInstance()->executeS(
            'SELECT pl.id_lang, pl.link_rewrite FROM `' . _DB_PREFIX_ . 'product_lang` pl
             INNER JOIN `' . _DB_PREFIX_ . 'lang` l ON (l.id_lang = pl.id_lang AND l.active = 1)
             WHERE pl.id_product = ' . (int) $idProduct . ' AND pl.id_shop = ' . $idShop
        );
        // Slugs bruts indexés par langue (on GARDE les vides : ils recevront un repli).
        $raw = [];
        foreach ((array) $rows as $r) {
            $raw[(int) $r['id_lang']] = (string) $r['link_rewrite'];
        }
        $fr = isset($raw[1]) ? $raw[1] : '';
        $en = isset($raw[2]) ? $raw[2] : '';
        foreach ($raw as $l => $s) {
            // Slug cassé (JA « -1ml »…) OU vide -> repli FR/EN ; slug sain -> inchangé.
            $slug = $this->pickHealthySlug($s, $fr, $en, $name, $reference);
            if ($slug === '') {
                continue; // aucun repli exploitable : on omet la langue (comme avant sur slug vide)
            }
            $out[$l] = ['slug' => $slug, 'category' => null];
        }
        if ((int) $idCategoryDefault) {
            $catRows = Db::getInstance()->executeS(
                'SELECT id_lang, link_rewrite FROM `' . _DB_PREFIX_ . 'category_lang`
                 WHERE id_category = ' . (int) $idCategoryDefault . ' AND id_shop = ' . $idShop
            );
            foreach ((array) $catRows as $r) {
                $l = (int) $r['id_lang'];
                if (isset($out[$l]) && (string) $r['link_rewrite'] !== '') {
                    $out[$l]['category'] = (string) $r['link_rewrite'];
                }
            }
        }
        return $out;
    }

    /**
     * Slugs par langue de TOUS les produits actifs, en 3 requêtes batch (pas d'objet Product).
     * Sert l'hreflang du sitemap : chaque produit -> { id, alt: { id_lang: { c: catSlug, s: slug } } }.
     * Ne renvoie que les langues où le produit a un slug non vide ; catégorie = catégorie par défaut.
     */
    protected function slugMap($idShop)
    {
        // 1) Produits actifs + leur catégorie par défaut.
        $prod = [];
        $catIds = [];
        foreach ((array) Db::getInstance()->executeS(
            'SELECT p.id_product, p.id_category_default
             FROM ' . _DB_PREFIX_ . 'product p
             INNER JOIN ' . _DB_PREFIX_ . 'product_shop ps
                ON (ps.id_product = p.id_product AND ps.id_shop = ' . (int) $idShop . '
                    AND ps.active = 1 AND ps.visibility != "none")'
        ) as $r) {
            $id = (int) $r['id_product'];
            $prod[$id] = ['cat' => (int) $r['id_category_default'], 'alt' => []];
            if ((int) $r['id_category_default']) {
                $catIds[(int) $r['id_category_default']] = true;
            }
        }
        if (!$prod) {
            return [];
        }
        $ids = array_map('intval', array_keys($prod));

        // 2) Slugs produit par langue (langues INSTALLÉES uniquement : cf. alternateSlugs).
        //    On collecte d'abord les slugs BRUTS (même vides) pour appliquer ensuite le même repli
        //    FR/EN que la fiche : sans ça l'hreflang JA du sitemap pointerait vers « -1ml » (cassé).
        $raw = []; // [id_product][id_lang] = slug brut
        foreach ((array) Db::getInstance()->executeS(
            'SELECT pl.id_product, pl.id_lang, pl.link_rewrite FROM ' . _DB_PREFIX_ . 'product_lang pl
             INNER JOIN ' . _DB_PREFIX_ . 'lang l ON (l.id_lang = pl.id_lang AND l.active = 1)
             WHERE pl.id_shop = ' . (int) $idShop . ' AND pl.id_product IN (' . implode(',', $ids) . ')'
        ) as $r) {
            $id = (int) $r['id_product'];
            if (isset($prod[$id])) {
                $raw[$id][(int) $r['id_lang']] = (string) $r['link_rewrite'];
            }
        }
        foreach ($raw as $id => $byLang) {
            $fr = isset($byLang[1]) ? $byLang[1] : '';
            $en = isset($byLang[2]) ? $byLang[2] : '';
            foreach ($byLang as $l => $s) {
                $slug = $this->pickHealthySlug($s, $fr, $en); // pas de nom/réf en batch : FR/EN suffit
                if ($slug !== '') {
                    $prod[$id]['alt'][(int) $l] = ['s' => $slug, 'c' => null];
                }
            }
        }

        // 3) Slugs catégorie par défaut par langue.
        $catSlugs = [];
        if ($catIds) {
            foreach ((array) Db::getInstance()->executeS(
                'SELECT id_category, id_lang, link_rewrite FROM ' . _DB_PREFIX_ . 'category_lang
                 WHERE id_shop = ' . (int) $idShop . ' AND id_category IN (' . implode(',', array_map('intval', array_keys($catIds))) . ')'
            ) as $r) {
                if ((string) $r['link_rewrite'] !== '') {
                    $catSlugs[(int) $r['id_category']][(int) $r['id_lang']] = (string) $r['link_rewrite'];
                }
            }
        }

        // [23/11/2026] Pays où le produit est bloqué (codes ISO) : sa fiche y répond 404, le sitemap
        // ne déclare donc pas l'URL de la langue de ce pays.
        $blockedIsos = HfmCountryRules::blockedIsosByProduct();

        $out = [];
        foreach ($prod as $id => $info) {
            $cat = $info['cat'];
            foreach ($info['alt'] as $l => &$entry) {
                if ($cat && isset($catSlugs[$cat][$l])) {
                    $entry['c'] = $catSlugs[$cat][$l];
                }
            }
            unset($entry);
            if ($info['alt']) {
                $row = ['id' => (int) $id, 'alt' => $info['alt']];
                if (!empty($blockedIsos[(int) $id])) {
                    $row['blocked'] = array_values(array_unique($blockedIsos[(int) $id]));
                }
                $out[] = $row;
            }
        }
        return $out;
    }

    /** Liste d'ids « ?ids=1,2,3 » -> entiers positifs uniques, bornés (garde-fou de charge). */
    protected function parseIds($raw, $max)
    {
        $out = [];
        foreach (explode(',', (string) $raw) as $v) {
            $v = (int) trim($v);
            if ($v > 0 && !in_array($v, $out, true)) {
                $out[] = $v;
            }
        }
        return array_slice($out, 0, (int) $max);
    }

    /**
     * Déclinaisons vendables d'un produit (taille, teinte…).
     *
     * Le bridge ne lisait que `id_product_attribute = 0` : les variantes étaient donc invisibles et
     * INVENDABLES côté headless (11 variantes en stock sur 5 produits actifs, dont une à 248,75 € HT
     * avec 98 en stock), alors que l'ancien site affichait un sélecteur. Le panier (cart.php) sait
     * déjà les gérer : il ne manquait que l'exposition.
     *
     * Le prix est demandé au moteur PS PAR déclinaison (getPriceStatic) : il inclut donc les
     * promotions/specific_price propres à la variante, au lieu du simple « impact » brut.
     */
    protected function combinations($idProduct, $idLang)
    {
        $p = new Product($idProduct, false, $idLang);
        if (!Validate::isLoadedObject($p)) {
            return [];
        }
        $rows = $p->getAttributeCombinations($idLang);
        if (!$rows) {
            return [];
        }
        // Une ligne PAR attribut : on regroupe par déclinaison et on concatène les libellés
        // (ex. « Volume : 10 ml » + « Teinte : Ivoire »).
        $byId = [];
        foreach ((array) $rows as $r) {
            $id = (int) $r['id_product_attribute'];
            if (!isset($byId[$id])) {
                $byId[$id] = [
                    'id_product_attribute' => $id,
                    'parts' => [],
                    'reference' => (string) $r['reference'],
                    'default' => (bool) (int) $r['default_on'],
                    'quantity' => (int) $r['quantity'],
                ];
            }
            $label = trim((string) $r['group_name'] . ' : ' . (string) $r['attribute_name']);
            $byId[$id]['parts'][] = $label;
        }
        $out = [];
        foreach ($byId as $id => $c) {
            $qty = (int) $c['quantity'];
            $out[] = [
                'id_product_attribute' => $id,
                'label' => implode(' · ', array_unique($c['parts'])),
                'reference' => $c['reference'],
                'default' => $c['default'],
                'quantity' => $qty,
                // Même règle que le produit (vente hors stock du produit / réglage boutique).
                'availability' => $this->availability($idProduct, $qty),
                'available' => $this->availability($idProduct, $qty) !== 'unavailable',
                'price_incl_tax' => (float) Tools::ps_round(Product::getPriceStatic($idProduct, true, $id), 2),
                'price_excl_tax' => (float) Tools::ps_round(Product::getPriceStatic($idProduct, false, $id), 2),
            ];
        }
        // Déclinaison par défaut en tête (c'est celle dont le prix s'affiche sur la fiche).
        usort($out, function ($a, $b) {
            return ($b['default'] ? 1 : 0) - ($a['default'] ? 1 : 0);
        });
        return $out;
    }

    /**
     * Paliers de remise par quantité (« à partir de 10 : x € »).
     *
     * L'ancien site affichait ce tableau sur la fiche (2 produits actifs concernés). Le nouveau
     * front APPLIQUE bien le dégressif au panier (le moteur PS le fait), mais ne l'affichait pas :
     * le client B2B ignorait donc que le palier existait -> upsell perdu.
     * Le prix de chaque palier est demandé au moteur PS avec la quantité correspondante.
     */
    protected function quantityDiscounts($idProduct)
    {
        $idShop = (int) $this->context->shop->id;
        $idCurrency = (int) $this->context->currency->id;
        $idCountry = (int) $this->context->country->id;
        $idGroup = (int) Group::getCurrent()->id;

        $rows = SpecificPrice::getQuantityDiscounts(
            (int) $idProduct,
            $idShop,
            $idCurrency,
            $idCountry,
            $idGroup,
            null,
            false,
            0
        );
        $seen = [];
        $out = [];
        foreach ((array) $rows as $r) {
            $q = (int) (isset($r['from_quantity']) ? $r['from_quantity'] : 0);
            // from_quantity <= 1 = une promo simple, pas un palier : déjà reflétée par le prix affiché.
            if ($q < 2 || isset($seen[$q])) {
                continue;
            }
            $seen[$q] = true;
            $out[] = [
                'from_quantity' => $q,
                'price_incl_tax' => (float) Tools::ps_round(Product::getPriceStatic($idProduct, true, null, 2, null, false, true, $q), 2),
                'price_excl_tax' => (float) Tools::ps_round(Product::getPriceStatic($idProduct, false, null, 2, null, false, true, $q), 2),
            ];
        }
        usort($out, function ($a, $b) {
            return $a['from_quantity'] - $b['from_quantity'];
        });
        return $out;
    }

    protected function single($idProduct, $idLang)
    {
        $p = new Product($idProduct, true, $idLang);
        if (!Validate::isLoadedObject($p)) {
            return ['error' => 'product_not_found'];
        }
        list($catSlug, $catName) = $this->defaultCategory($p->id_category_default, $idLang);
        // Slugs par langue (repli déjà appliqué sur les langues cassées, ex. JA « -1ml »).
        $alternates = $this->alternateSlugs($idProduct, $p->id_category_default, $p->name, $p->reference);
        // Slug de CETTE fiche : celui de la langue courante après repli (ou reconstruit si la
        // ligne de langue est absente/vide). Sert au link_rewrite ET aux URLs d'image.
        $selfSlug = (isset($alternates[$idLang]['slug']) && $alternates[$idLang]['slug'] !== '')
            ? $alternates[$idLang]['slug']
            : $this->pickHealthySlug(
                (string) $p->link_rewrite,
                isset($alternates[1]['slug']) ? $alternates[1]['slug'] : '',
                isset($alternates[2]['slug']) ? $alternates[2]['slug'] : '',
                $p->name,
                $p->reference
            );
        $images = [];
        foreach ($p->getImages($idLang) as $img) {
            $images[] = $this->context->link->getImageLink($selfSlug, (int) $img['id_image'], 'large_default');
        }
        $features = [];
        foreach ($p->getFrontFeatures($idLang) as $f) {
            $features[] = ['name' => $f['name'], 'value' => $f['value']];
        }
        // Contenus éditoriaux générés par l'IA (module hfmaiproducts), si présents.
        $extra = false;
        try {
            $extra = Db::getInstance()->getRow(
                'SELECT key_points, faq, composition FROM `' . _DB_PREFIX_ . 'hfm_product_extra`
                 WHERE id_product = ' . (int) $idProduct . ' AND id_lang = ' . (int) $idLang
            );
        } catch (Exception $e) {
            // Table absente (module hfmaiproducts non installé) : pas de contenus IA.
        }
        $decode = static function ($json) {
            $v = is_string($json) ? json_decode($json, true) : null;
            return is_array($v) ? $v : [];
        };
        return ['product' => [
            'id_product' => (int) $p->id,
            'name' => $p->name,
            'reference' => $p->reference,
            'ean13' => (string) $p->ean13,
            'link_rewrite' => $selfSlug,
            'category' => $catSlug,
            'category_name' => $catName,
            'alternates' => $alternates,
            'description' => $p->description,
            'description_short' => $p->description_short,
            'meta_title' => (string) $p->meta_title,
            'meta_description' => (string) $p->meta_description,
            'price_incl_tax' => (float) Tools::ps_round($p->getPrice(true), 2),
            'price_excl_tax' => (float) Tools::ps_round($p->getPrice(false), 2),
            'manufacturer' => $p->id_manufacturer ? Manufacturer::getNameById((int) $p->id_manufacturer) : null,
            'quantity' => (int) Product::getQuantity($idProduct),
            'available' => $this->availability($idProduct, (int) Product::getQuantity($idProduct)) !== 'unavailable',
            'availability' => $this->availability($idProduct, (int) Product::getQuantity($idProduct)),
            'rpps_required' => $this->productRequiresRpps($idProduct),
            // [30/11/2026] Pays (hors France) où CE produit exige un numéro de médecin, et pays à règle
            // « RPPS » : le front choisit la mention selon le pays du visiteur (jamais « RPPS » hors de
            // France). Listes indépendantes du visiteur -> réponse partageable en cache.
            'pro_medical_countries' => HfmProRules::medicalCountries($idProduct),
            'pro_rpps_countries' => HfmProRules::countryList('HFM_PRO_RPPS_COUNTRIES', HfmProRules::DEFAULT_RPPS),
            // Produit interdit à la vente dans le pays du visiteur. Depuis le 23/11/2026 (demande
            // client) le front répond 404 sur la fiche dans ce cas ; il a besoin de ce drapeau pour
            // distinguer « bloqué ici » de « produit inexistant » (qui, lui, redirige en 301).
            'blocked_country' => HfmCountryRules::isBlocked($idProduct, (int) HfmCountryRules::pricingCountryId()),
            'images' => $images,
            'features' => $features,
            'key_points' => $extra ? $decode($extra['key_points']) : [],
            'faq' => $extra ? $decode($extra['faq']) : [],
            'composition' => $extra ? $decode($extra['composition']) : [],
            'reviews' => $this->productReviews($idProduct, $idLang),
            'combinations' => $this->combinations($idProduct, $idLang),
            // Prix AVANT remise : permet au front d'afficher le prix barré + le badge « -X € »
            // (l'ancien site les affichait ; sans ça la promo s'applique mais ne se voit pas).
            'price_without_reduction_incl_tax' => (float) Tools::ps_round(
                Product::getPriceStatic($idProduct, true, null, 2, null, false, false),
                2
            ),
            'price_without_reduction_excl_tax' => (float) Tools::ps_round(
                Product::getPriceStatic($idProduct, false, null, 2, null, false, false),
                2
            ),
            // Bouton Amazon Pay sur la fiche : réglage global de l'ancien module (BO > Amazon Pay >
            // emplacement « fiche produit »), conservé comme interrupteur (demande client 21/10).
            'amazon_product_button' => (bool) (int) Configuration::get('AMAZONPAY_PLACEMENT_PRODUCT'),
            // Paliers dégressifs publics (l'ancien site affichait le tableau « 2 → x € »).
            'quantity_discounts' => $this->quantityDiscounts($idProduct),
        ]];
    }

    /**
     * Avis « Société des Avis Garantis » d'un produit (langue courante).
     * Fetch LIVE depuis l'API SAG (frais), avec repli sur le snapshot en base si l'API échoue.
     * Gate sur la présence en base : évite d'appeler l'API sur les produits jamais notés.
     *
     * Cache DÉDIÉ (tag reviews, TTL 12 h) et NON products : la fiche produit se reconstruit à
     * chaque commande (purge products via actionUpdateQuantity) ; sans ce découplage, l'appel API
     * SAG bloquant (curl jusqu'à 5 s) se relancerait au premier affichage post-commande. Ici il ne
     * se relance qu'à l'expiration du TTL avis -> ~2 appels/produit/jour, indépendants des stocks.
     */
    protected function productReviews($idProduct, $idLang)
    {
        $lang = (string) (int) $idLang;
        $hasReviews = (int) Db::getInstance()->getValue(
            'SELECT reviews_nb FROM `' . _DB_PREFIX_ . 'steavisgarantis_average_rating`
             WHERE product_id = \'' . pSQL((string) (int) $idProduct) . '\' AND id_lang = \'' . pSQL($lang) . '\''
        );
        if ($hasReviews < 1) {
            return null;
        }
        $key = HfmCache::key(HfmCache::TAG_REVIEWS, 'sag', [
            'id_product' => (int) $idProduct,
            'id_lang' => (int) $idLang,
        ]);
        return HfmCache::remember($key, HfmCache::TTL_REVIEWS, function () use ($idProduct, $idLang) {
            $live = $this->sagLiveReviews($idProduct, $idLang);
            return $live !== null ? $live : $this->reviewsFromDb($idProduct, $idLang);
        });
    }

    /** Récupère les avis EN DIRECT depuis l'API SAG (reviews.php par produit). null si échec. */
    protected function sagLiveReviews($idProduct, $idLang)
    {
        $apiKey = Configuration::get('steavisgarantis_apiKey_' . (int) $idLang);
        if (!$apiKey || strpos($apiKey, '/') === false) {
            return null;
        }
        $parts = explode('/', $apiKey);
        $langCode = isset($parts[1]) ? $parts[1] : 'fr';
        $url = $this->sagDomain($langCode)
            . 'wp-content/plugins/ag-core/api/reviews.php?translation=1&apiPost=1&productID=' . (int) $idProduct;

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_POST, 1);
        curl_setopt($ch, CURLOPT_POSTFIELDS, 'apiKey=' . urlencode($apiKey));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        // TLS vérifié (la clé API transite dans le POST -> pas de MITM). Domaines SAG en HTTPS valide.
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, 1);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);
        curl_setopt($ch, CURLOPT_TIMEOUT, 5);
        $resp = curl_exec($ch);
        $curlErrNo = curl_errno($ch);
        $curlErr = $curlErrNo ? curl_error($ch) : '';
        curl_close($ch);
        if (!$resp) {
            // Échec = repli SILENCIEUX sur le snapshot en base : les avis se figeraient
            // indéfiniment sans aucun signal (typiquement un bundle CA manquant/périmé côté
            // hébergeur depuis l'activation de la vérification TLS). On loggue pour rendre
            // la panne détectable ; on ne casse jamais la fiche produit pour autant.
            if ($curlErrNo) {
                try {
                    PrestaShopLogger::addLog('HFM SAG: curl #' . $curlErrNo . ' ' . $curlErr, 2);
                } catch (\Throwable $e) {
                    // le log ne doit jamais faire échouer la lecture des avis
                }
            }
            return null;
        }
        $resp = preg_replace('/^\xEF\xBB\xBF/', '', $resp);
        $data = json_decode($resp, true);
        if (!is_array($data) || empty($data)) {
            return null;
        }

        $items = [];
        $sum = 0;
        $dist = [0, 0, 0, 0, 0];
        foreach ($data as $r) {
            if (!is_array($r) || (string) (isset($r['review_status']) ? $r['review_status'] : '') !== '1') {
                continue;
            }
            $rate = (int) (isset($r['review_rating']) ? $r['review_rating'] : 0);
            if ($rate < 1 || $rate > 5) {
                continue;
            }
            $name = trim((string) (isset($r['reviewer_name']) ? $r['reviewer_name'] : ''));
            $last = trim((string) (isset($r['lastname']) ? $r['lastname'] : ''));
            if ($last !== '') {
                $name = trim($name . ' ' . Tools::strtoupper(Tools::substr($last, 0, 1)) . '.');
            }
            $order = (string) (isset($r['order_date']) ? $r['order_date'] : '');
            $answer = trim((string) (isset($r['answer_text']) ? $r['answer_text'] : ''));
            $items[] = [
                'name' => $name,
                'rate' => $rate,
                'review' => (string) (isset($r['review_text']) ? $r['review_text'] : ''),
                'date' => $this->sagDate(isset($r['date_time']) ? $r['date_time'] : ''),
                'orderDate' => ($order !== '' && $order !== 'None' && $order !== '0000-00-00 00:00:00') ? $order : null,
                'translated' => (string) (isset($r['translated']) ? $r['translated'] : '0') === '1',
                'sourceLang' => (string) (isset($r['sourceLang']) ? $r['sourceLang'] : ''),
                'answer' => $answer !== '' ? $answer : null,
                'answerDate' => null,
            ];
            $sum += $rate;
            $dist[$rate - 1]++;
        }
        $count = count($items);
        if ($count < 1) {
            return null;
        }
        usort($items, function ($a, $b) {
            return strcmp((string) $b['date'], (string) $a['date']);
        });
        $rate = round($sum / $count, 2);
        $cert = Configuration::get('steavisgarantis_certificateUrl_' . (int) $idLang);
        if (!$cert) {
            $cert = Configuration::get('steavisgarantis_certificateUrl_1');
        }

        return [
            'rate' => (float) $rate,
            'rate10' => round($rate * 2, 1),
            'count' => $count,
            'distribution' => $dist,
            'certificateUrl' => $cert ?: null,
            'items' => $items,
        ];
    }

    /** Domaine de l'API SAG selon le code langue. */
    protected function sagDomain($langCode)
    {
        switch ($langCode) {
            case 'en': return 'https://www.guaranteed-reviews.com/';
            case 'de': return 'https://www.g-g-b.de/';
            case 'es': return 'https://www.sociedad-de-opiniones-contrastadas.es/';
            case 'it': return 'https://www.societa-recensioni-garantite.it/';
            case 'nl': return 'https://www.g-b-n.nl/';
            case 'pl': return 'https://www.gwarantowane-opinie.pl/';
            case 'pt': return 'https://www.sdag.pt/';
            case 'fr':
            default: return 'https://www.societe-des-avis-garantis.fr/';
        }
    }

    /** Avis SAG lus dans le snapshot en base (repli si l'API live échoue). */
    /**
     * Statistiques boutique SAG (`steavisgarantis_shopStats_{id_lang}` = {"globalRate":9.4,"reviewsCount":452},
     * note /10) + derniers avis réels avec texte, dans la langue demandée. SAG ne couvre que
     * quelques langues : repli sur l'anglais (id_lang 2) pour les autres. Renvoie `null` dans
     * `stats` si aucune donnée : le front masque alors la section au lieu d'inventer.
     */
    protected function shopReviews($idLang, $limit)
    {
        $db = Db::getInstance();
        $pick = function ($lang) {
            $raw = Configuration::get('steavisgarantis_shopStats_' . (int) $lang);
            $s = $raw ? json_decode((string) $raw, true) : null;
            if (!is_array($s) || empty($s['reviewsCount']) || !isset($s['globalRate'])) {
                return null;
            }
            return ['rate10' => round((float) $s['globalRate'], 1), 'count' => (int) $s['reviewsCount']];
        };
        $lang = (int) $idLang;
        $stats = $pick($lang);
        if (!$stats) {
            $lang = (int) Language::getIdByIso('en') ?: 2;
            $stats = $pick($lang);
        }
        if (!$stats) {
            return ['stats' => null, 'items' => []];
        }
        $stats['rate5'] = round($stats['rate10'] / 2, 1);
        $cert = (string) Configuration::get('steavisgarantis_certificateUrl_' . $lang);
        $stats['certificateUrl'] = $cert !== '' ? $cert : null;

        $rows = $db->executeS(
            'SELECT r.ag_reviewer_name, r.rate, r.review, r.date_time, r.product_id
             FROM `' . _DB_PREFIX_ . 'steavisgarantis_reviews` r
             WHERE r.id_lang = \'' . pSQL((string) $lang) . '\' AND CAST(r.rate AS DECIMAL(3,1)) >= 4
               AND CHAR_LENGTH(r.review) BETWEEN 60 AND 400'
        );
        $items = [];
        foreach ((array) $rows as $r) {
            $items[] = [
                'name' => (string) $r['ag_reviewer_name'],
                'rate' => (int) round((float) $r['rate']),
                'review' => trim((string) $r['review']),
                'date' => $this->sagDate($r['date_time']),
                'id_product' => (int) $r['product_id'],
            ];
        }
        // Meilleures notes d'abord, puis les plus récents (avis réels uniquement, note globale affichée à côté).
        usort($items, function ($a, $b) {
            return $b['rate'] <=> $a['rate'] ?: strcmp((string) $b['date'], (string) $a['date']);
        });

        return ['stats' => $stats, 'items' => array_slice($items, 0, (int) $limit)];
    }

    protected function reviewsFromDb($idProduct, $idLang)
    {
        $pid = (string) (int) $idProduct;
        $lang = (string) (int) $idLang;
        $db = Db::getInstance();

        $avg = $db->getRow(
            'SELECT rate, reviews_nb, nb1, nb2, nb3, nb4, nb5
             FROM `' . _DB_PREFIX_ . 'steavisgarantis_average_rating`
             WHERE product_id = \'' . pSQL($pid) . '\' AND id_lang = \'' . pSQL($lang) . '\''
        );
        if (!$avg || (int) $avg['reviews_nb'] < 1) {
            return null;
        }

        $rows = $db->executeS(
            'SELECT ag_reviewer_name, rate, review, date_time, order_date, translated, source_lang, answer_text, answer_date_time
             FROM `' . _DB_PREFIX_ . 'steavisgarantis_reviews`
             WHERE product_id = \'' . pSQL($pid) . '\' AND id_lang = \'' . pSQL($lang) . '\''
        );
        $items = [];
        foreach ((array) $rows as $r) {
            $items[] = [
                'name' => (string) $r['ag_reviewer_name'],
                'rate' => (int) $r['rate'],
                'review' => (string) $r['review'],
                'date' => $this->sagDate($r['date_time']),
                'orderDate' => $r['order_date'] && $r['order_date'] !== '0000-00-00 00:00:00' ? $r['order_date'] : null,
                'translated' => (int) $r['translated'] === 1,
                'sourceLang' => (string) $r['source_lang'],
                'answer' => trim((string) $r['answer_text']) !== '' ? (string) $r['answer_text'] : null,
                'answerDate' => $r['answer_date_time'] && $r['answer_date_time'] !== '0000-00-00 00:00:00' ? $r['answer_date_time'] : null,
            ];
        }
        // Tri par date de publication décroissante (dates normalisées en ISO).
        usort($items, function ($a, $b) {
            return strcmp((string) $b['date'], (string) $a['date']);
        });

        $cert = Configuration::get('steavisgarantis_certificateUrl_' . $lang);
        if (!$cert) {
            $cert = Configuration::get('steavisgarantis_certificateUrl_1');
        }

        return [
            'rate' => (float) $avg['rate'],
            'rate10' => round((float) $avg['rate'] * 2, 1),
            'count' => (int) $avg['reviews_nb'],
            'distribution' => [
                (int) $avg['nb1'], (int) $avg['nb2'], (int) $avg['nb3'], (int) $avg['nb4'], (int) $avg['nb5'],
            ],
            'certificateUrl' => $cert ?: null,
            'items' => $items,
        ];
    }

    /** Normalise une date SAG (timestamp Unix OU datetime) en 'Y-m-d H:i:s'. */
    /**
     * Date d'avis normalisée en ISO 8601 (ex. 2024-10-24T19:08:08+00:00).
     * schema.org/datePublished exige de l'ISO : « 2024-10-24 19:08:08 » (espace, sans fuseau)
     * n'est pas valide et fait tomber le champ côté Google.
     */
    protected function sagDate($v)
    {
        $v = trim((string) $v);
        if ($v === '') {
            return '';
        }
        $ts = ctype_digit($v) ? (int) $v : strtotime($v);
        if (!$ts) {
            return '';
        }
        return date('c', $ts);
    }
}
