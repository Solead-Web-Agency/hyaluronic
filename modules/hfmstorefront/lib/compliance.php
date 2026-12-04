<?php
/**
 * Mentions réglementaires d'un produit : marquage CE, classe de dispositif médical, injectable.
 *
 * Décision du propriétaire (04/12/2026) : ces mentions ne s'affichent sur une fiche que si elles sont
 * justifiées pour la référence EXACTE. Avant, le site affichait « CE classe III · MDR 2017/745 »,
 * « EUDAMED » et un bloc « dispositif médical » sur toutes les fiches, cosmétiques compris.
 * Pas de donnée EUDAMED : le site ne cite plus EUDAMED du tout (note du client, v2 du 04/12/2026 :
 * EUDAMED enregistre le type d'identifiant de production, pas le lot expédié — MDCG 2022-7).
 *
 * Une ligne par produit dans `hfm_product_compliance`, remplie référence par référence, uniquement avec
 * une preuve (colonnes *_proof, jamais renvoyées au site : elles servent à l'audit). Sans ligne, ou
 * sans donnée utile, le pont renvoie `compliance: null` et le site n'affiche rien.
 */
class HfmCompliance
{
    const CLASSES = ['I', 'IIa', 'IIb', 'III'];

    public static function table()
    {
        return _DB_PREFIX_ . 'hfm_product_compliance';
    }

    public static function ensureTable()
    {
        static $done = false;
        if ($done) {
            return;
        }
        Db::getInstance()->execute(
            'CREATE TABLE IF NOT EXISTS `' . self::table() . '` (
                `id_product` INT UNSIGNED NOT NULL,
                `ce_notified_body` VARCHAR(16) NOT NULL DEFAULT \'\' COMMENT \'n° de l organisme notifié, ex. 0123 (vide pour la classe I)\',
                `ce_proof` VARCHAR(255) NOT NULL DEFAULT \'\' COMMENT \'référence du certificat ou de la déclaration UE de conformité — OBLIGATOIRE pour afficher le marquage CE\',
                `device_class` VARCHAR(4) NOT NULL DEFAULT \'\' COMMENT \'I, IIa, IIb ou III ; vide = pas un dispositif médical\',
                `injectable` TINYINT(1) NULL DEFAULT NULL COMMENT \'1 = produit injectable, 0 = non, NULL = non renseigné\',
                `date_upd` DATETIME NOT NULL,
                PRIMARY KEY (`id_product`)
            ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4'
        );
        $done = true;
    }

    /**
     * Mentions justifiées pour ce produit, ou null :
     *   ce           : ['notified_body' => '0123'] si une preuve de marquage CE est enregistrée, sinon null ;
     *   device_class : 'I' | 'IIa' | 'IIb' | 'III' | null ;
     *   injectable   : true | false | null.
     */
    public static function forProduct($idProduct)
    {
        self::ensureTable();
        $row = Db::getInstance()->getRow(
            'SELECT * FROM `' . self::table() . '` WHERE id_product = ' . (int) $idProduct,
            false
        );
        if (!$row) {
            return null;
        }
        $class = trim((string) $row['device_class']);
        $out = [
            'ce' => trim((string) $row['ce_proof']) !== '' ? ['notified_body' => trim((string) $row['ce_notified_body'])] : null,
            'device_class' => in_array($class, self::CLASSES, true) ? $class : null,
            'injectable' => $row['injectable'] === null ? null : (bool) (int) $row['injectable'],
        ];
        if ($out['ce'] === null && $out['device_class'] === null && $out['injectable'] === null) {
            return null;
        }
        return $out;
    }
}
