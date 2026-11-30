<?php
/**
 * INFORMATION SUR LA LICENCE D'UTILISATION
 *
 * L'utilisation de ce fichier source est soumise a une licence commerciale
 * concedee par la societe WebXY SAS
 * Toute utilisation, reproduction, modification ou distribution du present
 * fichier source sans contrat de licence ecrit de la part de WebXY SAS est
 * expressement interdite.
 * Pour obtenir une licence, veuillez contacter WebXY SAS a l'adresse:
 *                  infocom@webxy.com
 * 
 *    @author    WebXY
 *    @copyright 2015 Prestaddons
 *    @license
 */
 
 
define('_PS_ADMIN_DIR_', getcwd());
if (!defined('PS_ADMIN_DIR')) define('PS_ADMIN_DIR', _PS_ADMIN_DIR_);

define('UNFRIENDLY_ERROR', false);
define('ORDER_STATUS', 2);

define('TOKEN', '68fVkzFqb0aYyIkbUJRtBA==');

/** @var int Permet de savoir si le script se trouve dans le module ou à la racine du site (util pour les require)*/
define('XY_MODULE', isXYModule());

if(XY_MODULE){
    require_once(dirname(__FILE__) . '/../../../config/config.inc.php');
} else {
    require_once(dirname(__FILE__) . '/config/config.inc.php');
    include_once(dirname(__FILE__) . '/images.inc.php');
}

// Vérification de la validité du token
if (TOKEN !== null) {
    if (Tools::getValue('token') != TOKEN) {
        echo 'token incorrect';
        return false;
    }
}

/**
 * Permet de savoir si le script est situé dans le module xyconnect ou à la racine du site
 * @return bool true = dans module, false = à la racine
 */

function isXYModule(){
    $parent_folder = basename(__DIR__);
    return ($parent_folder == "scripts");
}

function displayDate($date, $full = false, $separator = '-')
{
    if (!$date or ! strtotime($date)) {
        return $date;
    }
    if (!Validate::isDate($date) or ! Validate::isBool($full)) {
        echo 'Invalid date';die();
    }
    $tmpTab = explode($separator, Tools::substr($date, 0, 10));
    $hour = ' ' . Tools::substr($date, -8);

    return ($tmpTab[0] . '-' . $tmpTab[1] . '-' . $tmpTab[2] . ($full ? $hour : ''));
}

try
{
Db::getInstance()->execute('CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'zorders` (id_order INT(10), `flag_export` INT( 10 ) NULL, PRIMARY KEY (id_order))');

$result = Db::getInstance(_PS_USE_SQL_SLAVE_)->ExecuteS('
		SELECT o.id_order
		FROM ' . _DB_PREFIX_ . 'orders o
		LEFT JOIN '._DB_PREFIX_.'zorders zo ON o.id_order = zo.id_order
		WHERE ' . (int) ORDER_STATUS . ' = (
			SELECT id_order_state
			FROM ' . _DB_PREFIX_ . 'order_history oh
			WHERE oh.id_order = o .id_order
			ORDER BY date_add DESC, id_order_history DESC
			LIMIT 1
		) AND (zo.flag_export <> 1 OR zo.flag_export IS NULL)
		ORDER BY invoice_date ASC');

$orders = array();
$ordersId = array();
foreach ($result as $order) {
    $ordersId[] = (int) ($order['id_order']);
}

//création du xml à envoyer
$commande = array();

$commande[] = "<?xml version=\"1.0\" encoding=\"utf-8\"?>";
$commande[] = "<ArrayOfCommande xmlns:xsi=\"http://www.w3.org/2001/XMLSchema-instance\" xmlns:xsd=\"http://www.w3.org/2001/XMLSchema\">";

foreach ($ordersId as $orderId) {
    $order = new Order($orderId);
    $customer = new Customer((int) $order->id_customer);
    $addressInvoice = new Address((int) $order->id_address_invoice, (int) Configuration::get('PS_LANG_DEFAULT'));
    $addressDelivery = new Address((int) $order->id_address_delivery, (int) Configuration::get('PS_LANG_DEFAULT'));
    $products = $order->getProducts();
    $message = Db::getInstance(_PS_USE_SQL_SLAVE_)->ExecuteS('
                SELECT *
			FROM `' . _DB_PREFIX_ . 'message`
			WHERE `id_order` = ' . (int) $orderId . '
			ORDER BY `id_message`');
    // récupération des codes ERP de client et adresses livraison
    $ids_erp = Db::getInstance()->ExecuteS('select cu.code_ERP, zal.code_ERP  as id_delivery, zaf.code_ERP as id_invoice, cf.iso_code as pays_fact, cl.iso_code as payslivr
                                        from '._DB_PREFIX_.'orders  o
                                        LEFT JOIN '._DB_PREFIX_.'zcustomer cu ON o.id_customer = cu.id_customer
                                        LEFT JOIN '._DB_PREFIX_.'address al ON o.id_address_delivery = al.id_address
                                        LEFT JOIN '._DB_PREFIX_.'zaddress zal ON o.id_address_delivery = zal.id_address
                                        LEFT JOIN '._DB_PREFIX_.'country cl ON al.id_country = cl.id_country
                                        LEFT JOIN '._DB_PREFIX_.'address af ON o.id_address_invoice = af.id_address
                                        LEFT JOIN '._DB_PREFIX_.'zaddress zaf ON o.id_address_invoice = zaf.id_address
                                        LEFT JOIN '._DB_PREFIX_.'country cf ON af.id_country = cf.id_country
                                        WHERE id_order = '.$orderId);
    $commande[] = "<Commande>";
    $commande[] = "<CodeClientERP>" . $ids_erp[0]['code_ERP'] . "</CodeClientERP>";
    $commande[] = "<CodeClientWEB>" . $order->id_customer . "</CodeClientWEB>";
    $commande[] = '<DateCde>' . displayDate($order->date_add) . '</DateCde>';
    $commande[] = "<Email>" . $customer->email . "</Email>";
    $commande[] = "<NumeroCommande>" . $order->id . "</NumeroCommande>";
    $commande[] = "<MontantFraisPortHT>" . $order->total_shipping_tax_excl . "</MontantFraisPortHT>";
    $commande[] = "<MontantFraisPortTTC>" . $order->total_shipping_tax_incl . "</MontantFraisPortTTC>";
    $commande[] = "<MontantRemiseHT>" . $order->total_discounts_tax_excl . "</MontantRemiseHT>";
    $commande[] = "<MontantRemiseTTC>" . $order->total_discounts_tax_incl . "</MontantRemiseTTC>";
    if ($discount = $order->getCartRules()) {
        $libremise = $discount[0]['name'];
    } else {
        $libremise = '';
    }
    $commande[] = "<LibelleRemise>" . $libremise . "</LibelleRemise>";
    $commande[] = "<ModulePaiement><![CDATA[" . $order->payment . "]]></ModulePaiement>";
    $commande[] = "<PaiementOK>true</PaiementOK>";
    if (_PS_VERSION_ >= 1.5) {
        $commande[] = "<Reference>" . $order->reference . "</Reference>";
    } else {
        $commande[] = "<Reference></Reference>";
    }

    if ($message and (int) $message[0]['id_customer'] > 0) {
        $commande[] = "<Commentaire><![CDATA[" . $message[0]['message'] . "]]></Commentaire>";
    }
    $commande[] = "<AdresseLivraison>";
    $commande[] = "<IDWeb>" . $order->id_address_delivery . "</IDWeb>";
    $commande[] = "<IDAdresse>" . (empty($ids_erp[0]['id_delivery']) ? 0 : $ids_erp[0]['id_delivery']) . "</IDAdresse>";
    $commande[] = "<Libelle><![CDATA[" . $addressDelivery->company . "]]></Libelle>";
    $commande[] = '<Nom><![CDATA[' . $addressDelivery->lastname . ']]></Nom>';
    $commande[] = '<Prenom><![CDATA[' . $addressDelivery->firstname . ']]></Prenom>';
    $commande[] = "<Adresse1><![CDATA[" . $addressDelivery->address1 . "]]></Adresse1>";
    $commande[] = "<Adresse2><![CDATA[" . $addressDelivery->address2 . "]]></Adresse2>";
    $commande[] = "<CodePostal>" . $addressDelivery->postcode . "</CodePostal>";
    $commande[] = "<Ville><![CDATA[" . $addressDelivery->city . "]]></Ville>";
    $commande[] = "<Pays><![CDATA[" . $ids_erp[0]['payslivr'] . "]]></Pays>";
    $commande[] = "<Telephone1>" . $addressDelivery->phone . "</Telephone1>";
    $commande[] = "<Telephone2>" . $addressDelivery->phone_mobile . "</Telephone2>";
    $commande[] = "<Fax></Fax>";
    $commande[] = "</AdresseLivraison>";
    $commande[] = "<AdresseFacturation>";
    $commande[] = "<IDWeb>" . $order->id_address_invoice . "</IDWeb>";
    $commande[] = "<IDAdresse>" . (empty($ids_erp[0]['id_invoice']) ? 0 : $ids_erp[0]['id_invoice']) . "</IDAdresse>";
    $commande[] = "<Libelle><![CDATA[" . $addressInvoice->company . "]]></Libelle>";
    $commande[] = '<Nom><![CDATA[' . $addressInvoice->lastname . ']]></Nom>';
    $commande[] = '<Prenom><![CDATA[' . $addressInvoice->firstname . ']]></Prenom>';
    $commande[] = "<Adresse1><![CDATA[" . $addressInvoice->address1 . "]]></Adresse1>";
    $commande[] = "<Adresse2><![CDATA[" . $addressInvoice->address2 . "]]></Adresse2>";
    $commande[] = "<CodePostal>" . $addressInvoice->postcode . "</CodePostal>";
    $commande[] = "<Ville><![CDATA[" . $addressInvoice->city . "]]></Ville>";
    $commande[] = "<Pays><![CDATA[" . $ids_erp[0]['pays_fact'] . "]]></Pays>";
    $commande[] = "<Telephone1>" . $addressInvoice->phone . "</Telephone1>";
    $commande[] = "<Telephone2>" . $addressInvoice->phone_mobile . "</Telephone2>";
    $commande[] = "<Fax></Fax>";
    $commande[] = "</AdresseFacturation>";
    $commande[] = "<LignesCommande>";
    $numligne = 1;
    foreach ($products as $product) {
        if (_PS_VERSION_ > 1.5) {
            $order_details = new OrderDetail((int) $product['id_order_detail']);
            $tax = $order_details->getTaxCalculator();
        }
        $commande[] = "<LigneCommande>";
        $commande[] = "<NumLigne>" . $numligne . "</NumLigne>";
        $commande[] = "<CodeArticle>" . $product['product_reference'] . "</CodeArticle>";
        $commande[] = "<Libelle><![CDATA[" . $product['product_name'] . "]]></Libelle>";
        $commande[] = "<Quantite>" . $product['product_quantity'] . "</Quantite>";
        if (_PS_VERSION_ > 1.5) {
            $commande[] = "<PrixUnitaireHT>" . $product['original_product_price'] . "</PrixUnitaireHT>";
        } else {
            $commande[] = "<PrixUnitaireHT>" . $product['product_price'] . "</PrixUnitaireHT>";
        }
        $commande[] = "<RemiseLigne>" . $product['reduction_percent'] . "</RemiseLigne>";
        $commande[] = "<EcoTaxe>" . $product['ecotax'] . "</EcoTaxe>";
        $commande[] = "<TauxTaxe>" . $product['tax_rate'] . "</TauxTaxe>";
        if (_PS_VERSION_ > 1.5) {
            $commande[] = "<PrixUnitaireTTC>" . $tax->addTaxes($product['original_product_price']) . "</PrixUnitaireTTC>";
        } else {
            $commande[] = "<PrixUnitaireTTC>" . $product['product_price_wt'] . "</PrixUnitaireTTC>";
        }
        $commande[] = "</LigneCommande>";
        $numligne++;
    }
    $commande[] = "</LignesCommande>";
    $commande[] = "</Commande>";
}

$commande[] = "</ArrayOfCommande>";
//fin xml
//envoie du xml
header("Content-type: text/xml");
ob_clean();
foreach ($commande as $ligne) {
    echo $ligne;
}
}
catch (Exception $exc)
{
echo $exc->getMessage();
echo $exc->getTraceAsString();
}