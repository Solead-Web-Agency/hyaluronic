<?php
/**
 * Rapprochement quotidien Viva <-> commandes (30/11/2026).
 *
 * Du 20 au 29/11/2026, quatre paiements Viva ont été encaissés sans qu'une commande soit créée, et un
 * client a été débité deux fois ; tout a été découvert à la main, jusqu'à 36 heures après. Ce contrôle
 * relit chaque jour les encaissements Viva des derniers jours et les compare aux commandes :
 *   - « sans_commande » : paiement encaissé, non remboursé, et aucune commande pour son panier ;
 *   - « double_debit »   : plus de paiements encaissés que de commandes pour un même panier ;
 *   - « non_enregistre » : (15/12/2026) la commande existe mais ce paiement n'y est pas enregistré et
 *                          elle n'a aucun paiement (commande par virement payée ensuite par carte).
 * Chaque anomalie est signalée UNE fois par e-mail à la boutique, puis rappelée tant qu'elle reste
 * ouverte. Elle se referme seule dès que le paiement est remboursé ou que la commande existe.
 *
 * Le panier est lu dans le libellé marchand du paiement (« cart:<id>;cust:<id>;lang:<iso> », posé par
 * le site). Un paiement sans ce libellé (lien de paiement créé à la main chez Viva) est ignoré.
 * Lecture seule chez Viva : ce contrôle ne rembourse rien et ne crée aucune commande.
 */
require_once __DIR__ . '/viva_admin.php';

class HfmVivaReconcile
{
    const CHARGE_TYPES = [0, 5];   // 5 = paiement par carte, 0 = capture d'une pré-autorisation
    const GRACE_MINUTES = 30;      // un paiement tout récent peut encore être en cours de traitement

    public static function ensureTable()
    {
        Db::getInstance()->execute('CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'hfm_viva_controle` (
            `transaction_id` VARCHAR(64) NOT NULL,
            `id_cart` INT UNSIGNED NOT NULL DEFAULT 0,
            `montant` DECIMAL(20,2) NOT NULL DEFAULT 0,
            `anomalie` VARCHAR(24) NOT NULL,
            `date_paiement` DATETIME NULL,
            `date_alerte` DATETIME NULL,
            `date_resolu` DATETIME NULL,
            PRIMARY KEY (`transaction_id`),
            KEY `idx_cart` (`id_cart`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    }

    /** Heure Viva (Athènes) -> heure de Paris, « AAAA-MM-JJ HH:MM:SS ». */
    protected static function toParis($insDate)
    {
        try {
            $d = new DateTime(substr((string) $insDate, 0, 19), new DateTimeZone('Europe/Athens'));
            $d->setTimezone(new DateTimeZone('Europe/Paris'));
            return $d->format('Y-m-d H:i:s');
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * Anomalies ouvertes sur les $days derniers jours.
     * @return array|null liste de [transaction_id, id_cart, montant, anomalie, date_paiement, commande], ou
     *                    null si Viva n'a pas pu être interrogé (on ne conclut rien dans ce cas).
     */
    public static function anomalies($days = 7)
    {
        $athens = new DateTimeZone('Europe/Athens');
        $charges = [];
        for ($i = 0; $i < max(1, (int) $days); $i++) {
            $day = (new DateTime('now', $athens))->modify('-' . $i . ' day')->format('Y-m-d');
            $list = HfmVivaAdmin::transactionsOn($day);
            if ($list === null) {
                return null;
            }
            foreach ($list as $t) {
                // Le type est dans TransactionType.TransactionTypeId (5 = paiement par carte, 7 = annulation, 4 = remboursement).
                $type = (int) ($t['TransactionType']['TransactionTypeId'] ?? ($t['TransactionTypeId'] ?? -1));
                $status = (string) ($t['StatusId'] ?? '');
                // Encaissé ET toujours acquis : « F ». Remboursé (R), annulé (X), en échec (E)… ne comptent pas.
                if (!in_array($type, self::CHARGE_TYPES, true) || $status !== 'F' || (float) ($t['Amount'] ?? 0) <= 0) {
                    continue;
                }
                if (!preg_match('/cart:(\d+)/', (string) ($t['MerchantTrns'] ?? ''), $m)) {
                    continue;
                }
                $paris = self::toParis($t['InsDate'] ?? '');
                if ($paris !== '' && strtotime($paris) > time() - self::GRACE_MINUTES * 60) {
                    continue;
                }
                $charges[(int) $m[1]][] = [
                    'transaction_id' => (string) ($t['TransactionId'] ?? ''),
                    'id_cart' => (int) $m[1],
                    'montant' => (float) $t['Amount'],
                    'date_paiement' => $paris,
                ];
            }
        }
        $out = [];
        $db = Db::getInstance();
        foreach ($charges as $idCart => $list) {
            usort($list, function ($a, $b) { return strcmp($a['date_paiement'], $b['date_paiement']); });
            $orders = $db->executeS('SELECT id_order, reference FROM `' . _DB_PREFIX_ . 'orders` WHERE id_cart = ' . (int) $idCart . ' ORDER BY id_order', true, false) ?: [];
            $nbOrders = count($orders);
            $label = $nbOrders ? implode(', ', array_map(function ($o) { return $o['reference'] . ' (n° ' . (int) $o['id_order'] . ')'; }, $orders)) : '';
            foreach ($list as $i => $c) {
                if ($c['transaction_id'] === '') {
                    continue;
                }
                if ($nbOrders === 0) {
                    $out[] = $c + ['anomalie' => 'sans_commande', 'commande' => ''];
                } elseif ($i >= $nbOrders) {
                    // Les premiers paiements couvrent les commandes existantes ; les suivants sont en trop.
                    $out[] = $c + ['anomalie' => 'double_debit', 'commande' => $label];
                } else {
                    // [15/12/2026] La commande existe, mais ce paiement y est-il enregistré ? Cas de la
                    // GUOVSKESJ (09/12) : commande par virement, puis 95,12 € payés par carte sur le même
                    // panier ; la commande est restée « en attente de virement » et ce contrôle ne disait
                    // rien, puisqu'une commande existait. Signalé quand la transaction n'est portée par
                    // aucun paiement de la commande ET que la commande n'a aucun paiement enregistré.
                    $refs = implode(',', array_map(function ($o) { return "'" . pSQL((string) $o['reference']) . "'"; }, $orders));
                    $known = (bool) $db->getValue(
                        'SELECT 1 FROM `' . _DB_PREFIX_ . "order_payment` WHERE transaction_id = '" . pSQL($c['transaction_id']) . "' AND order_reference IN ($refs)",
                        false
                    );
                    $recorded = (float) $db->getValue('SELECT COALESCE(SUM(amount), 0) FROM `' . _DB_PREFIX_ . "order_payment` WHERE order_reference IN ($refs)", false);
                    if (!$known && $recorded < 0.01) {
                        $out[] = $c + ['anomalie' => 'non_enregistre', 'commande' => $label];
                    }
                }
            }
        }
        return $out;
    }

    /**
     * Passe le contrôle. $send = false : rien n'est écrit ni envoyé (aperçu).
     * @return array ['ok', 'ouvertes' => [...], 'nouvelles' => n, 'resolues' => n, 'mail' => bool]
     */
    public static function run($days = 7, $send = true)
    {
        if (!HfmVivaAdmin::configured()) {
            return ['ok' => false, 'erreur' => 'Viva non configuré'];
        }
        $found = self::anomalies($days);
        if ($found === null) {
            return ['ok' => false, 'erreur' => 'Viva injoignable : aucun contrôle effectué'];
        }
        self::ensureTable();
        $db = Db::getInstance();
        $t = '`' . _DB_PREFIX_ . 'hfm_viva_controle`';
        $known = [];
        foreach ((array) $db->executeS("SELECT transaction_id, date_alerte, date_resolu FROM {$t}", true, false) as $r) {
            $known[$r['transaction_id']] = $r;
        }
        $openIds = [];
        $new = [];
        foreach ($found as $a) {
            $openIds[$a['transaction_id']] = true;
            if (!isset($known[$a['transaction_id']]) || $known[$a['transaction_id']]['date_resolu'] !== null) {
                $new[] = $a;
            }
        }
        // Anomalies connues qui ne le sont plus (remboursées, ou commande créée) : refermées.
        $resolved = [];
        foreach ($known as $id => $r) {
            if ($r['date_resolu'] === null && !isset($openIds[$id])) {
                $resolved[] = $id;
            }
        }
        $out = ['ok' => true, 'ouvertes' => $found, 'nouvelles' => count($new), 'resolues' => count($resolved), 'mail' => false];
        if (!$send) {
            return $out;
        }
        foreach ($resolved as $id) {
            $db->execute("UPDATE {$t} SET date_resolu = NOW() WHERE transaction_id = '" . pSQL($id) . "'");
        }
        foreach ($new as $a) {
            $db->execute(
                "INSERT INTO {$t} (transaction_id, id_cart, montant, anomalie, date_paiement, date_alerte, date_resolu)
                 VALUES ('" . pSQL($a['transaction_id']) . "', " . (int) $a['id_cart'] . ', ' . (float) $a['montant'] . ", '" . pSQL($a['anomalie']) . "', "
                . ($a['date_paiement'] !== '' ? "'" . pSQL($a['date_paiement']) . "'" : 'NULL') . ', NOW(), NULL)
                 ON DUPLICATE KEY UPDATE anomalie = VALUES(anomalie), date_alerte = NOW(), date_resolu = NULL'
            );
        }
        if ($new) {
            $out['mail'] = self::sendMail($found, $new);
        }
        return $out;
    }

    protected static function line(array $a)
    {
        $db = Db::getInstance();
        $c = $db->getRow(
            'SELECT cu.firstname, cu.lastname, cu.email, cu.id_customer FROM `' . _DB_PREFIX_ . 'cart` ca
             LEFT JOIN `' . _DB_PREFIX_ . 'customer` cu ON cu.id_customer = ca.id_customer WHERE ca.id_cart = ' . (int) $a['id_cart'],
            false
        );
        $who = $c && $c['email'] ? trim($c['firstname'] . ' ' . $c['lastname']) . ' — ' . $c['email'] . ' (client n° ' . (int) $c['id_customer'] . ')' : 'client inconnu';
        $when = $a['date_paiement'] !== '' ? date('d/m/Y à H:i', strtotime($a['date_paiement'])) : 'date inconnue';
        if ($a['anomalie'] === 'double_debit') {
            $what = 'DOUBLE DÉBIT : paiement en trop pour le panier n° ' . (int) $a['id_cart'] . ', déjà couvert par la commande ' . $a['commande'] . '. À rembourser.';
        } elseif ($a['anomalie'] === 'non_enregistre') {
            $what = 'PAIEMENT NON ENREGISTRÉ : encaissé chez Viva pour le panier n° ' . (int) $a['id_cart'] . ', mais la commande ' . $a['commande']
                . ' n\'a aucun paiement enregistré (elle n\'est pas passée en payée). Passer la commande en payée, ou rembourser.';
        } else {
            $what = 'PAIEMENT SANS COMMANDE : aucune commande pour le panier n° ' . (int) $a['id_cart'] . '. Créer la commande ou rembourser.';
        }
        return '- ' . number_format((float) $a['montant'], 2, ',', ' ') . ' € encaissés le ' . $when . "\n  " . $what . "\n  Client : " . $who . "\n  Transaction Viva : " . $a['transaction_id'];
    }

    protected static function sendMail(array $open, array $new)
    {
        try {
            $to = (string) Configuration::get('PS_SHOP_EMAIL');
            if ($to === '') {
                return false;
            }
            $newIds = array_column($new, 'transaction_id');
            $old = array_values(array_filter($open, function ($a) use ($newIds) { return !in_array($a['transaction_id'], $newIds, true); }));
            $msg = "Contrôle quotidien des paiements Viva : " . count($new) . ' nouvelle(s) anomalie(s).' . "\n\n" . implode("\n\n", array_map([self::class, 'line'], $new));
            if ($old) {
                $msg .= "\n\nToujours en attente (déjà signalé) :\n\n" . implode("\n\n", array_map([self::class, 'line'], $old));
            }
            $msg .= "\n\nUne anomalie disparaît de ce contrôle dès que le paiement est remboursé chez Viva ou que la commande est créée.";
            return (bool) Mail::Send(
                (int) Configuration::get('PS_LANG_DEFAULT'),
                'contact',
                'Contrôle Viva : ' . count($new) . ' paiement(s) à traiter [no_sync]',
                ['{email}' => $to, '{message}' => Tools::nl2br(htmlspecialchars($msg, ENT_QUOTES, 'UTF-8')), '{order_name}' => '-', '{attached_file}' => ''],
                $to,
                null,
                null,
                null,
                null,
                null,
                _PS_MAIL_DIR_,
                false,
                (int) Context::getContext()->shop->id
            );
        } catch (\Throwable $e) {
            return false;
        }
    }
}
