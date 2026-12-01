<?php
/**
 * Fusion des fiches clients en double (demande client du 29-30/11/2026 : « ce client a 2 comptes avec
 * la même adresse mail »).
 *
 * D'où viennent les doublons : commander en invité crée une fiche invitée à part, même quand un compte
 * existe avec le même e-mail (c'est voulu : un invité ne doit JAMAIS agir sous l'identité du compte, il
 * verrait ses adresses et ses commandes sans mot de passe). On garde ce fonctionnement pendant la
 * commande, et on fusionne APRÈS :
 *   - fiche invitée + compte du même e-mail  -> tout est rattaché au COMPTE ;
 *   - plusieurs fiches invitées, aucun compte -> tout est rattaché à la fiche invitée la plus récente ;
 *   - plusieurs comptes pour un même e-mail  -> rien (à trancher à la main).
 *
 * L'e-mail seul ne suffit pas : un même e-mail (secrétariat, cabinet) sert parfois à plusieurs
 * praticiens. Trois cas, selon le NOM de la fiche source comparé à celui de la cible :
 *   - même nom et prénom (ou inversés)            -> fusion complète (statut « fusionne ») ;
 *   - nom différent, AUCUNE commande sur la fiche  -> la fiche est seulement masquée, rien n'est
 *     déplacé (statut « masque ») : ce sont les fiches fantômes « a a » de 2022-2023 et les
 *     commandes abandonnées ;
 *   - nom différent ET des commandes               -> on n'y touche pas (statut « ignore_nom ») :
 *     probablement une autre personne.
 *
 * « Fusionner » = rattacher à la fiche cible les commandes, paniers, adresses, bons de réduction
 * personnels, messages, avoirs et traces RPPS de la fiche source, puis masquer la fiche source
 * (deleted = 1 : elle disparaît du back-office mais reste en base). Les adresses identiques à une
 * adresse déjà visible de la cible sont masquées (deleted = 1), comme PrestaShop le fait quand un
 * client supprime une adresse déjà utilisée par une commande.
 *
 * Tout est journalisé pour pouvoir revenir en arrière :
 *   - hfm_customer_merge     : une ligne par fiche source (cible, origine, état) ;
 *   - hfm_customer_merge_row : chaque ligne déplacée (table, identifiant, source, cible).
 */
class HfmCustomerMerge
{
    /** Tables rattachées à un client : nom => clé primaire journalisée. */
    protected static function movedTables()
    {
        return [
            'address' => 'id_address',
            'cart' => 'id_cart',
            'orders' => 'id_order',
            'cart_rule' => 'id_cart_rule',
            'customer_thread' => 'id_customer_thread',
            'message' => 'id_message',
            'order_slip' => 'id_order_slip',
            'gls_cart_carrier' => 'id_cart',
            'hfm_pro_declaration' => 'id_cart',
            'hfm_relance' => 'id_cart',
            'psgdpr_log' => 'id_gdpr_log',
            'advancedvatmanager_customers' => 'id_advancedvatmanager_customers',
            'advancedvatmanager_orders' => 'id_advancedvatmanager_orders',
        ];
    }

    protected static function tableExists($table)
    {
        return (bool) Db::getInstance()->getValue(
            "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = '" . _DB_PREFIX_ . pSQL($table) . "'",
            false
        );
    }

    public static function ensureTables()
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        $p = _DB_PREFIX_;
        $db = Db::getInstance();
        $db->execute("CREATE TABLE IF NOT EXISTS `{$p}hfm_customer_merge` (
            `id_source` INT UNSIGNED NOT NULL,
            `id_cible` INT UNSIGNED NOT NULL,
            `type_cible` VARCHAR(12) NOT NULL DEFAULT '',
            `email` VARCHAR(191) NOT NULL DEFAULT '',
            `origine` VARCHAR(24) NOT NULL DEFAULT '',
            `statut` VARCHAR(16) NOT NULL DEFAULT 'a_fusionner',
            `lot` VARCHAR(24) NOT NULL DEFAULT '',
            `date_add` DATETIME NOT NULL,
            `date_done` DATETIME NULL,
            PRIMARY KEY (`id_source`),
            KEY `idx_cible` (`id_cible`),
            KEY `idx_statut` (`statut`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $db->execute("CREATE TABLE IF NOT EXISTS `{$p}hfm_customer_merge_row` (
            `id_row` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `lot` VARCHAR(24) NOT NULL DEFAULT '',
            `tbl` VARCHAR(40) NOT NULL,
            `pk` BIGINT UNSIGNED NOT NULL,
            `id_source` INT UNSIGNED NOT NULL,
            `id_cible` INT UNSIGNED NOT NULL,
            PRIMARY KEY (`id_row`),
            KEY `idx_tbl_pk` (`tbl`, `pk`),
            KEY `idx_source` (`id_source`),
            KEY `idx_lot` (`lot`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    /**
     * Planifie la fusion de TOUTES les fiches invitées en double. Sont laissées de côté (elles seront
     * reprises à un passage suivant) : les fiches créées ou dont un panier a bougé depuis moins de
     * $quietDays jours (commande peut-être en cours), et celles dont la cible est inactive.
     * $accountMustBeOlder (passages automatiques) : une fiche invitée n'est rattachée à un compte que si
     * ce compte existait DÉJÀ quand elle a été créée, ou a été créé dans les 24 h qui suivent (le client
     * commence en invité puis crée son compte). L'inscription ne vérifie pas l'adresse e-mail : sans
     * cette règle, créer un compte avec l'e-mail et le nom d'un tiers suffirait à récupérer ses anciennes
     * commandes passées en invité.
     * Renvoie le nombre de fiches planifiées.
     */
    public static function planAll($quietDays = 14, $origine = 'rattrapage', $accountMustBeOlder = false)
    {
        self::ensureTables();
        $p = _DB_PREFIX_;
        $days = max(0, (int) $quietDays);
        // Seuil calculé en heure de PHP (Paris), comme les dates des fiches et des paniers : NOW() est
        // en UTC sur ce serveur, ce qui allongeait d'une à deux heures le délai d'attente.
        $limit = pSQL(date('Y-m-d H:i:s', time() - $days * 86400));
        $db = Db::getInstance();
        $db->execute(
            "INSERT IGNORE INTO `{$p}hfm_customer_merge` (id_source, id_cible, type_cible, email, origine, statut, date_add)
             SELECT g.id_customer, t.id_cible, t.type_cible, t.email, '" . pSQL($origine) . "', " . self::statusSql('g', 'c') . ", NOW()
             FROM `{$p}customer` g
             JOIN (
                 SELECT LOWER(TRIM(email)) AS email,
                        CASE WHEN SUM(is_guest = 0) = 1 THEN MAX(IF(is_guest = 0, id_customer, 0))
                             WHEN SUM(is_guest = 0) = 0 THEN MAX(id_customer) ELSE 0 END AS id_cible,
                        CASE WHEN SUM(is_guest = 0) = 1 THEN 'compte' WHEN SUM(is_guest = 0) = 0 THEN 'invite' ELSE '' END AS type_cible
                 FROM `{$p}customer` WHERE deleted = 0 AND email <> ''
                 GROUP BY LOWER(TRIM(email)) HAVING COUNT(*) > 1
             ) t ON t.email = LOWER(TRIM(g.email))
             JOIN `{$p}customer` c ON c.id_customer = t.id_cible AND c.active = 1 AND c.deleted = 0
             WHERE g.deleted = 0 AND g.is_guest = 1 AND t.id_cible > 0 AND g.id_customer <> t.id_cible
               AND g.date_add < '{$limit}'
               " . ($accountMustBeOlder ? "AND (t.type_cible <> 'compte' OR c.date_add <= DATE_ADD(g.date_add, INTERVAL 1 DAY))" : '') . "
               AND NOT EXISTS (SELECT 1 FROM `{$p}cart` ca WHERE ca.id_customer = g.id_customer AND ca.date_upd >= '{$limit}')"
        );
        return (int) $db->Affected_Rows();
    }

    /** Les deux fiches portent-elles le même nom (prénom et nom, éventuellement inversés) ? Expression SQL. */
    protected static function sameNameSql($g, $c)
    {
        return "((TRIM({$g}.lastname) = TRIM({$c}.lastname) AND TRIM({$g}.firstname) = TRIM({$c}.firstname))"
            . " OR (TRIM({$g}.lastname) = TRIM({$c}.firstname) AND TRIM({$g}.firstname) = TRIM({$c}.lastname)))";
    }

    /** Statut d'une fusion planifiée, selon le nom et la présence de commandes sur la fiche source. Expression SQL. */
    protected static function statusSql($g, $c)
    {
        return 'CASE WHEN ' . self::sameNameSql($g, $c) . " THEN 'a_fusionner'"
            . ' WHEN NOT EXISTS (SELECT 1 FROM `' . _DB_PREFIX_ . "orders` o WHERE o.id_customer = {$g}.id_customer) THEN 'a_masquer'"
            . " ELSE 'ignore_nom' END";
    }

    /**
     * Planifie la fusion d'UNE fiche invitée vers le compte du même e-mail (après une commande passée en
     * invité). Sans effet si la source n'est pas une fiche invitée, si la cible n'est pas un compte
     * actif, si les e-mails diffèrent ou si les noms ne concordent pas. Renvoie true si planifiée.
     */
    public static function planOne($idSource, $idCible, $origine)
    {
        self::ensureTables();
        $idSource = (int) $idSource;
        $idCible = (int) $idCible;
        if ($idSource <= 0 || $idCible <= 0 || $idSource === $idCible) {
            return false;
        }
        $p = _DB_PREFIX_;
        $db = Db::getInstance();
        $ok = (bool) $db->getValue(
            "SELECT 1 FROM `{$p}customer` g JOIN `{$p}customer` c ON c.id_customer = {$idCible}
             WHERE g.id_customer = {$idSource} AND g.is_guest = 1 AND c.is_guest = 0 AND c.active = 1 AND c.deleted = 0
               AND g.email <> '' AND LOWER(TRIM(g.email)) = LOWER(TRIM(c.email))
               AND " . self::sameNameSql('g', 'c'),
            false
        );
        if (!$ok) {
            return false;
        }
        return (bool) $db->execute(
            "INSERT INTO `{$p}hfm_customer_merge` (id_source, id_cible, type_cible, email, origine, statut, date_add)
             SELECT g.id_customer, {$idCible}, 'compte', LOWER(TRIM(g.email)), '" . pSQL($origine) . "', 'a_fusionner', NOW()
             FROM `{$p}customer` g WHERE g.id_customer = {$idSource}
             ON DUPLICATE KEY UPDATE id_cible = VALUES(id_cible), origine = VALUES(origine), statut = 'a_fusionner', date_add = NOW(), date_done = NULL"
        );
    }

    /** Compte actif (unique) portant cet e-mail, ou 0. */
    public static function accountIdForEmail($email)
    {
        $email = Tools::strtolower(trim((string) $email));
        if ($email === '') {
            return 0;
        }
        $rows = Db::getInstance()->executeS(
            'SELECT id_customer FROM `' . _DB_PREFIX_ . "customer` WHERE is_guest = 0 AND active = 1 AND deleted = 0 AND LOWER(TRIM(email)) = '" . pSQL($email) . "'",
            true,
            false
        );
        return is_array($rows) && count($rows) === 1 ? (int) $rows[0]['id_customer'] : 0;
    }

    /** Fiches invitées actives portant cet e-mail. */
    public static function guestIdsForEmail($email)
    {
        $email = Tools::strtolower(trim((string) $email));
        if ($email === '') {
            return [];
        }
        return array_map('intval', array_column((array) Db::getInstance()->executeS(
            'SELECT id_customer FROM `' . _DB_PREFIX_ . "customer` WHERE is_guest = 1 AND deleted = 0 AND LOWER(TRIM(email)) = '" . pSQL($email) . "'",
            true,
            false
        ), 'id_customer'));
    }

    /**
     * Exécute les fusions planifiées, dans une transaction. $dryRun = true : tout est annulé à la fin
     * (répétition), les fusions restent planifiées. Renvoie les compteurs par table.
     */
    public static function execute($dryRun = false, $onlySource = 0)
    {
        self::ensureTables();
        $p = _DB_PREFIX_;
        $db = Db::getInstance();
        $lot = date('ymdHis') . '-' . Tools::passwdGen(6, 'NUMERIC');
        $map = "`{$p}hfm_customer_merge`";
        $rows = "`{$p}hfm_customer_merge_row`";
        // $onlySource : ne traiter que cette fiche (fusion à la commande), jamais tout le rattrapage en attente.
        $only = (int) $onlySource > 0 ? ' AND m.id_source = ' . (int) $onlySource : '';
        $on = "m.statut = 'a_fusionner'" . $only;
        $onHide = "m.statut = 'a_masquer'" . $only;
        $out = ['lot' => $lot, 'dry_run' => (bool) $dryRun];

        // Toute écriture de la transaction passe par $run(), qui LÈVE une erreur en cas d'échec : en
        // production Db::execute renvoie simplement false, et on validerait sinon une fusion partielle.
        $run = function ($sql) use ($db) {
            if ($db->execute($sql) === false) {
                throw new \RuntimeException('requête refusée : ' . $db->getMsgError() . ' — ' . Tools::substr(preg_replace('/\s+/', ' ', $sql), 0, 160));
            }
        };
        $db->execute('START TRANSACTION');
        try {
            $out['fiches'] = (int) $db->getValue("SELECT COUNT(*) FROM {$map} m WHERE {$on}", false);
            $out['fiches_masquees'] = (int) $db->getValue("SELECT COUNT(*) FROM {$map} m WHERE {$onHide}", false);
            if (!$out['fiches'] && !$out['fiches_masquees']) {
                $db->execute('ROLLBACK');
                return $out;
            }
            // 0) Fiches au nom différent et sans commande : masquées, rien n'est déplacé.
            $run(
                "UPDATE `{$p}customer` c JOIN {$map} m ON m.id_source = c.id_customer AND {$onHide}
                 SET c.deleted = 1, c.note = CONCAT(IFNULL(c.note, ''), ' [Fiche invitée en double masquée le " . date('d/m/Y') . " (client n° ', m.id_cible, ')]')"
            );
            // 1) Journal puis rattachement, table par table.
            foreach (self::movedTables() as $table => $pk) {
                if (!self::tableExists($table)) {
                    continue;
                }
                if ($table === 'gls_cart_carrier') {
                    // Relais GLS choisi : clé primaire (id_cart, id_customer), et le module GLS relit la ligne
                    // avec le panier ET le client de la commande -> elle doit suivre la commande. Un même
                    // panier peut avoir une ligne pour plusieurs fiches (invité puis compte) : on ne garde
                    // qu'UNE ligne par panier côté cible, en priorité celle de la fiche qui a passé la commande.
                    $run('DROP TEMPORARY TABLE IF EXISTS t_hfm_gls_move');
                    $run('CREATE TEMPORARY TABLE t_hfm_gls_move (id_cart INT UNSIGNED NOT NULL, id_cible INT UNSIGNED NOT NULL, id_source INT UNSIGNED NOT NULL, de_commande TINYINT NOT NULL DEFAULT 0, PRIMARY KEY (id_cart, id_cible))');
                    // a) lignes des commandes déplacées dans ce lot (le journal garde le client d'origine)
                    $run(
                        "INSERT IGNORE INTO t_hfm_gls_move (id_cart, id_cible, id_source, de_commande)
                         SELECT x.id_cart, l.id_cible, l.id_source, 1
                         FROM {$rows} l JOIN `{$p}orders` o ON o.id_order = l.pk
                         JOIN `{$p}{$table}` x ON x.id_cart = o.id_cart AND x.id_customer = l.id_source
                         WHERE l.lot = '{$lot}' AND l.tbl = 'orders'"
                    );
                    // b) les autres lignes des fiches fusionnées, une seule par panier et par cible
                    $run(
                        "INSERT IGNORE INTO t_hfm_gls_move (id_cart, id_cible, id_source, de_commande)
                         SELECT x.id_cart, m.id_cible, x.id_customer, 0
                         FROM `{$p}{$table}` x JOIN {$map} m ON m.id_source = x.id_customer AND {$on}
                         ORDER BY x.id_customer DESC"
                    );
                    // Une ligne existe déjà côté cible : celle d'une commande la remplace, les autres n'y touchent pas.
                    $run("DELETE y FROM `{$p}{$table}` y JOIN t_hfm_gls_move g ON g.id_cart = y.id_cart AND g.id_cible = y.id_customer AND g.de_commande = 1");
                    $run("DELETE g FROM t_hfm_gls_move g JOIN `{$p}{$table}` y ON y.id_cart = g.id_cart AND y.id_customer = g.id_cible WHERE g.de_commande = 0");
                    $run(
                        "INSERT INTO {$rows} (lot, tbl, pk, id_source, id_cible)
                         SELECT '{$lot}', '{$table}', g.id_cart, g.id_source, g.id_cible FROM t_hfm_gls_move g"
                    );
                    $run("UPDATE `{$p}{$table}` x JOIN t_hfm_gls_move g ON g.id_cart = x.id_cart AND g.id_source = x.id_customer SET x.id_customer = g.id_cible");
                    $out[$table] = (int) $db->getValue('SELECT COUNT(*) FROM t_hfm_gls_move', false);
                    $run('DROP TEMPORARY TABLE IF EXISTS t_hfm_gls_move');
                    continue;
                }
                $run(
                    "INSERT INTO {$rows} (lot, tbl, pk, id_source, id_cible)
                     SELECT '{$lot}', '{$table}', x.`{$pk}`, m.id_source, m.id_cible FROM `{$p}{$table}` x JOIN {$map} m ON m.id_source = x.id_customer AND {$on}"
                );
                if ($table === 'cart' || $table === 'orders') {
                    // Le panier / la commande prend aussi la clé de sécurité de la fiche cible (cf. bug du 20-29/11).
                    $run(
                        "UPDATE `{$p}{$table}` x JOIN {$map} m ON m.id_source = x.id_customer AND {$on}
                         JOIN `{$p}customer` t ON t.id_customer = m.id_cible
                         SET x.id_customer = m.id_cible, x.secure_key = t.secure_key"
                    );
                } else {
                    $run("UPDATE `{$p}{$table}` x JOIN {$map} m ON m.id_source = x.id_customer AND {$on} SET x.id_customer = m.id_cible");
                }
                $out[$table] = (int) $db->getValue("SELECT COUNT(*) FROM {$rows} WHERE lot = '{$lot}' AND tbl = '{$table}'", false);
            }
            // 2) RPPS du compte : repris de la fiche source seulement si la cible n'en a pas.
            if (self::tableExists('hfm_customer_rpps')) {
                $run(
                    "INSERT IGNORE INTO `{$p}hfm_customer_rpps` (id_customer, rpps, attestation, pro_doc, date_upd)
                     SELECT m.id_cible, h.rpps, h.attestation, h.pro_doc, h.date_upd
                     FROM `{$p}hfm_customer_rpps` h JOIN {$map} m ON m.id_source = h.id_customer AND {$on} AND m.type_cible = 'compte'
                     WHERE h.rpps <> '' OR h.attestation = 1"
                );
            }
            // 3) Adresses déplacées identiques à une adresse déjà visible de la cible : masquées. On garde une
            //    adresse d'origine de la cible si elle existe, sinon la plus récente des adresses déplacées.
            //    Jamais une adresse d'un panier récent sans commande, ni d'une commande pas encore expédiée.
            $key = function ($a) {
                return "CONCAT_WS('|', LOWER(TRIM({$a}.address1)), LOWER(TRIM(IFNULL({$a}.address2, ''))), REPLACE(IFNULL({$a}.postcode, ''), ' ', ''), LOWER(TRIM({$a}.city)), {$a}.id_country, IFNULL({$a}.id_state, 0), LOWER(TRIM({$a}.lastname)), LOWER(TRIM({$a}.firstname)), LOWER(TRIM(IFNULL({$a}.company, ''))))";
            };
            $run('DROP TEMPORARY TABLE IF EXISTS t_hfm_addr_dup');
            $run(
                "CREATE TEMPORARY TABLE t_hfm_addr_dup AS
                 SELECT a.id_address, a.id_customer
                 FROM `{$p}address` a
                 JOIN {$rows} l ON l.lot = '{$lot}' AND l.tbl = 'address' AND l.pk = a.id_address
                 WHERE a.deleted = 0
                   AND EXISTS (
                       SELECT 1 FROM `{$p}address` x
                       LEFT JOIN {$rows} lx ON lx.lot = '{$lot}' AND lx.tbl = 'address' AND lx.pk = x.id_address
                       WHERE x.id_customer = a.id_customer AND x.deleted = 0 AND x.id_address <> a.id_address
                         AND " . $key('x') . ' = ' . $key('a') . "
                         AND (lx.pk IS NULL OR x.id_address > a.id_address)
                   )
                   AND NOT EXISTS (
                       SELECT 1 FROM `{$p}cart` c
                       WHERE (c.id_address_delivery = a.id_address OR c.id_address_invoice = a.id_address)
                         AND c.date_upd >= DATE_SUB(NOW(), INTERVAL 30 DAY)
                         AND NOT EXISTS (SELECT 1 FROM `{$p}orders` o WHERE o.id_cart = c.id_cart)
                   )
                   AND NOT EXISTS (
                       SELECT 1 FROM `{$p}orders` o
                       WHERE (o.id_address_delivery = a.id_address OR o.id_address_invoice = a.id_address)
                         AND o.current_state NOT IN (4, 5, 6, 7, 8)
                   )"
            );
            $run("INSERT INTO {$rows} (lot, tbl, pk, id_source, id_cible) SELECT '{$lot}', 'address_masquee', d.id_address, 0, d.id_customer FROM t_hfm_addr_dup d");
            $run("UPDATE `{$p}address` a JOIN t_hfm_addr_dup d ON d.id_address = a.id_address SET a.deleted = 1");
            $out['address_masquee'] = (int) $db->getValue('SELECT COUNT(*) FROM t_hfm_addr_dup', false);
            $run('DROP TEMPORARY TABLE IF EXISTS t_hfm_addr_dup');
            // 4) La fiche source disparaît du back-office (elle reste en base).
            $run(
                "UPDATE `{$p}customer` c JOIN {$map} m ON m.id_source = c.id_customer AND {$on}
                 SET c.deleted = 1, c.note = CONCAT(IFNULL(c.note, ''), ' [Fusionné dans le client n° ', m.id_cible, ' le " . date('d/m/Y') . "]')"
            );
            // Contrôles : plus rien ne doit pointer vers une fiche fusionnée.
            $left = 0;
            foreach (self::movedTables() as $table => $pk) {
                if ($table !== 'gls_cart_carrier' && self::tableExists($table)) {
                    $left += (int) $db->getValue("SELECT COUNT(*) FROM `{$p}{$table}` x JOIN {$map} m ON m.id_source = x.id_customer AND {$on}", false);
                }
            }
            $out['restes'] = $left;
            $out['cibles'] = (int) $db->getValue("SELECT COUNT(DISTINCT id_cible) FROM {$map} m WHERE {$on}", false);
            if ($dryRun || $left > 0) {
                $db->execute('ROLLBACK');
                $out['applique'] = false;
                return $out;
            }
            $run("UPDATE {$map} m SET m.statut = 'masque', m.lot = '{$lot}', m.date_done = NOW() WHERE {$onHide}");
            $run("UPDATE {$map} m SET m.statut = 'fusionne', m.lot = '{$lot}', m.date_done = NOW() WHERE {$on}");
            $db->execute('COMMIT');
            $out['applique'] = true;
            return $out;
        } catch (\Throwable $e) {
            $db->execute('ROLLBACK');
            $out['applique'] = false;
            $out['erreur'] = $e->getMessage();
            return $out;
        }
    }
}
