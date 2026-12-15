<?php
/**
 * [15/12/2026] Pack de glace : option payante proposée à l'étape « transporteur » du tunnel.
 *
 * Demande du client du 25/06/2026, rappelée le 14/12 (« comme chez Centrale Fillers ») : une case à
 * cocher, payante, qui ajoute « un article additionnel à la commande », dont l'équipe modifie le prix
 * « depuis la fiche produit ». L'option est donc un vrai PRODUIT du catalogue :
 *   - son identifiant est rangé dans la configuration HFM_ICE_PACK_ID_PRODUCT ;
 *   - son prix, son nom (par langue), sa taxe et son image se règlent sur sa fiche, comme tout produit ;
 *   - il est créé avec la visibilité « nulle part » : absent des listes, de la recherche et du plan du site ;
 *   - cocher la case l'ajoute au panier (1 exemplaire au plus), la décocher le retire. Il apparaît sur la
 *     commande, la facture et le bon de préparation comme une ligne ordinaire.
 *
 * L'option n'est PROPOSÉE que si le produit est configuré, activé, commandable et d'un prix supérieur
 * à zéro : tant que l'équipe n'a pas fixé le prix et activé le produit, rien ne change sur le site.
 */
class HfmIcePack
{
    const CONFIG = 'HFM_ICE_PACK_ID_PRODUCT';

    /** Identifiant du produit « pack de glace » (0 = option non configurée). */
    public static function idProduct()
    {
        return (int) Configuration::get(self::CONFIG);
    }

    public static function isIcePack($idProduct)
    {
        $id = self::idProduct();
        return $id > 0 && (int) $idProduct === $id;
    }

    /**
     * L'option pour CE panier, ou null si elle n'est pas proposée.
     *
     * @return array|null ['id_product', 'name', 'price_incl_tax', 'price_excl_tax', 'selected']
     */
    public static function option(Cart $cart, $idLang = 0)
    {
        $id = self::idProduct();
        if ($id <= 0 || !Validate::isLoadedObject($cart)) {
            return null;
        }
        $idLang = (int) $idLang ?: (int) $cart->id_lang;
        $idShop = (int) $cart->id_shop ?: (int) Context::getContext()->shop->id;
        $row = Db::getInstance()->getRow(
            'SELECT ps.active, ps.available_for_order, pl.name
             FROM `' . _DB_PREFIX_ . 'product_shop` ps
             LEFT JOIN `' . _DB_PREFIX_ . 'product_lang` pl
               ON (pl.id_product = ps.id_product AND pl.id_shop = ps.id_shop AND pl.id_lang = ' . $idLang . ')
             WHERE ps.id_product = ' . $id . ' AND ps.id_shop = ' . $idShop,
            false
        );
        if (!$row || !(int) $row['active'] || !(int) $row['available_for_order']) {
            return null;
        }
        $selected = false;
        $incl = null;
        $excl = null;
        foreach ($cart->getProducts() as $p) {
            if ((int) $p['id_product'] === $id) {
                $selected = true;
                $incl = (float) $p['price_wt'];
                $excl = (float) $p['price'];
                break;
            }
        }
        if (!$selected) {
            // Même calcul que pour une ligne du panier : client, panier et adresse de livraison comptent
            // (prix de groupe, exonération de TVA, pays).
            $idCustomer = (int) $cart->id_customer ?: null;
            $idAddress = (int) $cart->id_address_delivery ?: null;
            $incl = (float) Product::getPriceStatic($id, true, null, 6, null, false, true, 1, false, $idCustomer, (int) $cart->id, $idAddress);
            $excl = (float) Product::getPriceStatic($id, false, null, 6, null, false, true, 1, false, $idCustomer, (int) $cart->id, $idAddress);
        }
        if ($incl <= 0) {
            return null;
        }
        return [
            'id_product' => $id,
            'name' => (string) $row['name'],
            'price_incl_tax' => (float) Tools::ps_round($incl, 2),
            'price_excl_tax' => (float) Tools::ps_round($excl, 2),
            'selected' => $selected,
        ];
    }
}
