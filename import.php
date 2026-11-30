<?php

declare(strict_types=1);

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

// ⚠ Idéalement : lire le token depuis une variable d'environnement / un fichier hors webroot.
const TOKEN = '68fVkzFqb0aYyIkbUJRtBA==';
const UNFRIENDLY_ERROR = false; // Utilisé par validateFields

// --- DIAGNOSTIC : consigne toute erreur fatale / exception dans log/xylog.txt ---
// (à retirer une fois le problème résolu)
register_shutdown_function(static function (): void {
    $e = error_get_last();
    if ($e !== null && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
        @file_put_contents(
            __DIR__ . '/log/xylog.txt',
            "\n" . date('Y-m-d H:i:s') . ' FATAL: ' . $e['message'] . ' in ' . $e['file'] . ':' . $e['line'],
            FILE_APPEND
        );
    }
});
set_exception_handler(static function (Throwable $t): void {
    @file_put_contents(
        __DIR__ . '/log/xylog.txt',
        "\n" . date('Y-m-d H:i:s') . ' EXCEPTION: ' . $t::class . ' ' . $t->getMessage() . ' in ' . $t->getFile() . ':' . $t->getLine(),
        FILE_APPEND
    );
    http_response_code(500);
    echo 'Erreur : ' . $t->getMessage();
});

/**
 * Permet de savoir si le script se trouve dans le module xyconnect ou à la racine du site.
 * @return bool true = dans le module, false = à la racine
 */
function isXYModule(): bool
{
    return basename(__DIR__) === 'scripts';
}

define('XY_MODULE', isXYModule());

if (XY_MODULE) {
    require_once __DIR__ . '/../../../config/config.inc.php';
} else {
    require_once __DIR__ . '/config/config.inc.php';
    include_once __DIR__ . '/images.inc.php';
}

// Vérification de la validité du token (comparaison à temps constant)
if (!hash_equals(TOKEN, (string) Tools::getValue('token'))) {
    http_response_code(403);
    echo 'token incorrect';
    exit;
}

/* -------------------------------------------------------------------------
 * Helpers
 * ---------------------------------------------------------------------- */

function gestionDesErreurs(int $type, string $message, string $fichier, int $ligne): void
{
    $texte = sprintf('Erreur de type %d : %s<br/> Dans "%s" ligne %d', $type, $message, $fichier, $ligne);

    file_put_contents(__DIR__ . '/log/xylog.txt', "\n" . $texte, FILE_APPEND);

    if ($type !== E_WARNING) { // 2
        echo '<p>' . $texte . '.</p>';
    }
}

/** @return array<int, string> */
function createMultiLangField(string $field): array
{
    $res = [];
    foreach (Language::getLanguages(false) as $lang) {
        $res[(int) $lang['id_lang']] = $field;
    }
    return $res;
}

function generateLinkRewrite(string $name): string
{
    $link = Tools::link_rewrite(Tools::str2url($name));
    return $link === '' ? 'friendly-url-autogeneration-failed' : $link;
}

function getActiveTaxRuleGroupIdByName(string $name): int
{
    return (int) Db::getInstance()->getValue(
        'SELECT `id_tax_rules_group`
         FROM `' . _DB_PREFIX_ . 'tax_rules_group`
         WHERE `name` = \'' . pSQL($name) . '\'
           AND `deleted` = 0
           AND `active` = 1'
    );
}

/** @param array<int, int|string> $idsAttribute */
function setAttributes(array $idsAttribute, int $idProductAttribute): bool
{
    $db = Db::getInstance(_PS_USE_SQL_SLAVE_);
    $result = $db->delete('product_attribute_combination', '`id_product_attribute` = ' . $idProductAttribute);

    if ($result && $idsAttribute !== []) {
        $values = array_map(
            static fn($id): string => '(' . (int) $id . ', ' . $idProductAttribute . ')',
            $idsAttribute
        );
        $result = $db->execute(
            'INSERT INTO `' . _DB_PREFIX_ . 'product_attribute_combination` (`id_attribute`, `id_product_attribute`)
             VALUES ' . implode(',', $values)
        );
    }
    return (bool) $result;
}

function isOpenAndVisible(SimpleXMLElement $xml): bool
{
    return (string) $xml->Ferme === 'false' && (string) $xml->VisibleWeb === 'true';
}

/** Marque une commande comme exportée (hors mode test). */
function markOrderExported(int $idOrder): void
{
    if (Tools::getValue('mode') === 'test') {
        return;
    }
    $table = _DB_PREFIX_ . 'zorders';
    $db = Db::getInstance();

    if ($db->getValue('SELECT id_order FROM `' . $table . '` WHERE `id_order` = ' . $idOrder)) {
        $db->execute('UPDATE `' . $table . '` SET `flag_export` = 1 WHERE id_order = ' . $idOrder);
    } else {
        $db->execute('INSERT INTO `' . $table . '` SET `flag_export` = 1, id_order = ' . $idOrder);
    }
}

/** Met à jour (ou crée) le code ERP d'une adresse. */
function upsertAddressErp(int $idAddress, string $codeErp, int $idCustomer, string $extraWhere = ''): void
{
    $table = _DB_PREFIX_ . 'zaddress';
    $db = Db::getInstance();

    if ($db->getValue('SELECT id_address FROM `' . $table . '` WHERE `id_address` = ' . $idAddress)) {
        $db->execute(
            'UPDATE `' . $table . '` SET `code_ERP` = \'' . pSQL($codeErp) . '\'
             WHERE id_address = ' . $idAddress . $extraWhere
        );
    } else {
        $db->execute(
            'INSERT INTO `' . $table . '` SET `code_ERP` = \'' . pSQL($codeErp) . '\',
             id_address = ' . $idAddress . ', id_customer = ' . $idCustomer
        );
    }
}

/* -------------------------------------------------------------------------
 * Traitements métier
 * ---------------------------------------------------------------------- */

function creerArticle(SimpleXMLElement $xml, int $defaultLanguageId): void
{
    $db = Db::getInstance();
    $dbSlave = Db::getInstance(_PS_USE_SQL_SLAVE_);

    $isVariant = isset($xml->Declinaison->CodeArticlePere, $xml->Declinaison->Dimensions->Dimension)
        && (string) $xml->Declinaison->CodeArticlePere !== ''
        && (string) $xml->Declinaison->CodeArticlePere !== (string) $xml->CodeArticle;

    $idCategDefault = (int) $db->getValue(
        'SELECT id_category FROM `' . _DB_PREFIX_ . 'zcategory` WHERE code_ERP = \'-1\''
    );
    if ($idCategDefault === 0) {
        $idCategDefault = (int) Category::getRootCategory()->id;
    }

    $parentReference = (string) ($isVariant ? $xml->Declinaison->CodeArticlePere : $xml->CodeArticle);
    $info = $dbSlave->executeS(
        'SELECT * FROM `' . _DB_PREFIX_ . 'product` WHERE reference = \'' . pSQL($parentReference) . '\''
    );

    if ($info) {
        $product = new Product((int) $info[0]['id_product']);
        $newProduct = false;

        Cache::clean('Product::getProductCategories_' . (int) $product->id);
        foreach (Product::getProductCategories((int) $product->id) as $idCateg) {
            $product->id_category[] = $idCateg;
        }

        if (!$isVariant && $product->price === null) {
            $product->price = 0;
        }

        // Déclinaison fermée / non visible : on supprime la combinaison
        if ($isVariant && ((string) $xml->Ferme === 'true' || (string) $xml->VisibleWeb === 'false')) {
            $idProductAttribute = (int) $dbSlave->getValue(
                'SELECT id_product_attribute FROM `' . _DB_PREFIX_ . 'product_attribute`
                 WHERE reference = \'' . pSQL((string) $xml->CodeArticle) . '\''
            );
            $product->deleteAttributeCombination($idProductAttribute);
            return;
        }
    } else {
        if (!isOpenAndVisible($xml)) {
            return;
        }
        if ($isVariant
            && !((string) $xml->Declinaison->FermePere === 'false'
                && (string) $xml->Declinaison->VisibleWebPere === 'true')
        ) {
            return;
        }

        $product = new Product();
        $newProduct = true;
    }

    // Groupe de taxes
    $familleTaxe = (string) $xml->FamilleTaxe;
    $idTaxGroup = 0;
    if ($familleTaxe !== '') {
        $idTaxGroup = getActiveTaxRuleGroupIdByName($familleTaxe);
        if ($idTaxGroup === 0) {
            $taxRuleGroup = new TaxRulesGroup();
            $taxRuleGroup->name = $familleTaxe;
            $taxRuleGroup->active = true;
            $taxRuleGroup->add();
            $idTaxGroup = (int) $taxRuleGroup->id;
        }
    }
    $product->id_tax_rules_group = $idTaxGroup;

    // Prix : 0 pour une déclinaison ou un parent ayant déjà des déclinaisons
    if ($isVariant || (!$isVariant && (int) $product->cache_default_attribute !== 0)) {
        $product->price = 0;
    } elseif (isset($xml->Prix) && (string) $xml->Prix !== '') {
        $product->price = (float) $xml->Prix;
    }

    if (isset($xml->PrixAchat) && (string) $xml->PrixAchat !== '') {
        $product->wholesale_price = (float) $xml->PrixAchat;
    }

    $productName = trim((string) $xml->Libelle);
    if ($productName === '') {
        gestionDesErreurs(
            E_USER_ERROR,
            'Le nom du produit doit être renseigné : Reference ' . $parentReference,
            __FILE__,
            __LINE__
        );
        return;
    }

    $name = $isVariant ? (string) $xml->Declinaison->LibelleArticlePere : $productName;
    if ($newProduct) {
        $product->name = createMultiLangField($name);
    } else {
        $product->name[$defaultLanguageId] = $name;
    }

    if (!$isVariant && isset($xml->Poids) && (string) $xml->Poids !== '') {
        $product->weight = (float) $xml->Poids;
    }

    $errors = [];
    $codebarre = null;
    if (!$isVariant && isset($xml->CodeBarre) && (string) $xml->CodeBarre !== '') {
        if (Validate::isEan13((string) $xml->CodeBarre)) {
            $codebarre = (string) $xml->CodeBarre;
            $product->ean13 = $codebarre;
        } else {
            $errors[] = 'code ean faux';
        }
    }

    $product->reference = $parentReference;

    $gereStock = (string) $xml->GereStock !== 'false';
    $legacyPs = version_compare(_PS_VERSION_, '1.5', '<');

    if (!$gereStock && $legacyPs) {
        $product->out_of_stock = 1;
    }

    $product->active = isOpenAndVisible($xml) ? 1 : 0;

    // Catégorie la plus profonde renseignée
    $categ = (string) $xml->Categorie1;
    foreach (['Categorie4', 'Categorie3', 'Categorie2'] as $tag) {
        $value = (string) $xml->{$tag};
        if ($value !== '' && $value !== '0') {
            $categ = $value;
            break;
        }
    }

    $idCategory = (int) $db->getValue(
        'SELECT id_category FROM `' . _DB_PREFIX_ . 'zcategory` WHERE code_ERP = \'' . pSQL($categ) . '\''
    ) ?: $idCategDefault;

    $product->id_category[] = $idCategory;
    if ($newProduct) {
        $product->id_category_default = $idCategory;
    }

    // link_rewrite
    $linkRewrite = (is_array($product->link_rewrite) && $product->link_rewrite !== [])
        ? (string) ($product->link_rewrite[$defaultLanguageId] ?? '')
        : '';

    if ($linkRewrite === '' || !Validate::isLinkRewrite($linkRewrite)) {
        $linkRewrite = generateLinkRewrite((string) $product->name[$defaultLanguageId]);
    }
    $product->link_rewrite = createMultiLangField($linkRewrite);

    $validation = $product->validateFields(false, true);
    if ($validation !== true) {
        echo 'Produit ' . (string) $xml->CodeArticle . ' non validé - ' . $validation;
        return;
    }
    $product->save();

    if ($isVariant) {
        $codeArticle = (string) $xml->CodeArticle;

        $idProductAttributes = $dbSlave->executeS(
            'SELECT id_product_attribute, id_product FROM `' . _DB_PREFIX_ . 'product_attribute`
             WHERE reference = \'' . pSQL($codeArticle) . '\''
        );
        if (!$idProductAttributes && $codebarre !== null) {
            $idProductAttributes = $dbSlave->executeS(
                'SELECT id_product_attribute, id_product FROM `' . _DB_PREFIX_ . 'product_attribute`
                 WHERE ean13 = \'' . pSQL($codebarre) . '\''
            );
        }

        // Suppression de la déclinaison si elle n'est pas rattachée au bon parent
        if ($idProductAttributes && (int) $product->id !== (int) $idProductAttributes[0]['id_product']) {
            $product->deleteAttributeCombination((int) $idProductAttributes[0]['id_product_attribute']);
            $idProductAttributes = false;
        }

        $attributeCombination = [];
        foreach ($xml->Declinaison->Dimensions->Dimension as $dimension) {
            $attributName = (string) $dimension->Attribut;
            $valeur = (string) $dimension->Valeur;

            $idGroupAttribute = (int) $dbSlave->getValue(
                'SELECT id_attribute_group FROM `' . _DB_PREFIX_ . 'attribute_group_lang`
                 WHERE id_lang = ' . $defaultLanguageId . ' AND name = \'' . pSQL($attributName) . '\''
            );
            if ($idGroupAttribute === 0) {
                Shop::setContext(Shop::CONTEXT_ALL);
                $groupAttribute = new AttributeGroup();
                $groupAttribute->name = createMultiLangField($attributName);
                $groupAttribute->public_name = createMultiLangField($attributName);
                $groupAttribute->group_type = 'select';
                $groupAttribute->save();
                $idGroupAttribute = (int) $groupAttribute->id;
            }

            $idAttribute = (int) $dbSlave->getValue(
                'SELECT a.id_attribute FROM `' . _DB_PREFIX_ . 'attribute_lang` al
                 LEFT JOIN `' . _DB_PREFIX_ . 'attribute` a ON a.id_attribute = al.id_attribute
                 WHERE id_attribute_group = ' . $idGroupAttribute . '
                   AND al.id_lang = ' . $defaultLanguageId . '
                   AND al.name = \'' . pSQL($valeur) . '\''
            );
            if ($idAttribute === 0) {
                Shop::setContext(Shop::CONTEXT_ALL);
                $attribute = new Attribute();
                $attribute->id_attribute_group = $idGroupAttribute;
                $attribute->name = createMultiLangField($valeur);
                $attribute->add();
                $idAttribute = (int) $attribute->id;
            }
            $attributeCombination[] = $idAttribute;
        }

        if ($idProductAttributes) {
            $idProductAttribute = (int) $idProductAttributes[0]['id_product_attribute'];
            $product->updateAttribute(
                $idProductAttribute, 0, (float) $xml->Prix, (float) $xml->Poids, 0, 0, null,
                $codeArticle, $codebarre, null, null, null, null, null, false
            );
        } else {
            $idProductAttribute = (int) $product->addCombinationEntity(
                0, (float) $xml->Prix, (float) $xml->Poids, 0, 0, (int) $xml->Stock, null,
                $codeArticle, null, $codebarre, null, null, null
            );
        }

        setAttributes($attributeCombination, $idProductAttribute);

        $product->checkDefaultAttributes();
        $product->save(); // Met à jour cache_default_attribute

        if ((string) $xml->Contremarque === 'true') {
            StockAvailable::setQuantity((int) $product->id, $idProductAttribute, 9999);
        } elseif (isset($xml->Stock) && (string) $xml->Stock !== '') {
            StockAvailable::setQuantity((int) $product->id, $idProductAttribute, (int) $xml->Stock);
        }
    }

    if (!$gereStock && !$legacyPs) {
        StockAvailable::setProductOutOfStock((int) $product->id, 1);
    }

    $categories = array_map('intval', $product->id_category);
    if (!$product->updateCategories($categories)) {
        $product->addToCategories($categories);
    }

    Search::indexation(false, (int) $product->id);

    if ($errors !== []) {
        var_dump($errors);
    }
}

function creerCategorie(SimpleXMLElement $xml, int $defaultLanguageId): void
{
    $db = Db::getInstance();
    $table = _DB_PREFIX_ . 'zcategory';

    $idParent = (int) $db->getValue(
        'SELECT id_category FROM `' . $table . '` WHERE code_ERP = \'' . pSQL((string) $xml->Parent) . '\''
    );
    $idCategory = (int) $db->getValue(
        'SELECT id_category FROM `' . $table . '` WHERE code_ERP = \'' . pSQL((string) $xml->Numero) . '\''
    );
    $idParentFinal = $idParent !== 0 ? $idParent : (int) Category::getRootCategory()->id;
    $nom = (string) $xml->Nom;

    if ($idCategory !== 0) {
        $categ = new Category($idCategory);
        $categ->name = createMultiLangField($nom);

        if (empty($categ->link_rewrite[$defaultLanguageId])) {
            $categ->link_rewrite = createMultiLangField(generateLinkRewrite($categ->name[$defaultLanguageId]));
        }
        $categ->id_parent = $idParentFinal;

        $groups = $categ->getGroups();
        $validation = $categ->validateFields(false, true);
        if ($validation !== true) {
            echo 'Catégorie ' . (string) $xml->Numero . ' non validé - ' . $validation;
            return;
        }
        $categ->save();
        $categ->updateGroup($groups);
    } else {
        $categ = new Category();
        $categ->name = createMultiLangField($nom);
        $categ->active = 1;
        $categ->id_parent = $idParentFinal;
        $categ->link_rewrite = createMultiLangField(generateLinkRewrite($categ->name[$defaultLanguageId]));

        if ($categ->validateFields(UNFRIENDLY_ERROR, true) === true
            && $categ->validateFieldsLang(UNFRIENDLY_ERROR, true) === true
            && $categ->add()
        ) {
            $idCategory = (int) $categ->id;
        }

        if ($idCategory === 0) {
            return; // création échouée : on n'enregistre pas de code ERP orphelin
        }

        $groups = array_column(Group::getGroups($defaultLanguageId), 'id_group');
        $categ->cleanGroups();
        $categ->addGroups($groups);
    }

    $codeErp = pSQL((string) $xml->Numero);
    if ($db->getValue('SELECT id_category FROM `' . $table . '` WHERE `id_category` = ' . $idCategory)) {
        $db->execute('UPDATE `' . $table . '` SET `code_ERP` = \'' . $codeErp . '\' WHERE id_category = ' . $idCategory);
    } else {
        $db->execute('INSERT INTO `' . $table . '` SET `code_ERP` = \'' . $codeErp . '\', id_category = ' . $idCategory);
    }
}

function ARcommande(SimpleXMLElement $xml, int $defaultLanguageId): void
{
    $db = Db::getInstance();
    $idOrder = (int) $xml->NumeroCommandeWeb;

    $order = new Order($idOrder);
    Context::getContext()->customer = new Customer((int) $order->id_customer);

    $statut = (int) $xml->StatutCommandeWeb;
    if (!$order->getHistory($defaultLanguageId, $statut) && $statut !== 0) {
        $order->setCurrentState($statut);
    }

    $idClientWeb = (int) $xml->CodeClientWeb;
    if ($idClientWeb !== 0) {
        $table = _DB_PREFIX_ . 'zcustomer';
        $codeClientErp = pSQL((string) $xml->CodeClientERP);

        if ($db->getValue('SELECT id_customer FROM `' . $table . '` WHERE `id_customer` = ' . $idClientWeb)) {
            $db->execute('UPDATE `' . $table . '` SET `code_ERP` = \'' . $codeClientErp . '\' WHERE id_customer = ' . $idClientWeb);
        } else {
            $db->execute('INSERT INTO `' . $table . '` SET `code_ERP` = \'' . $codeClientErp . '\', id_customer = ' . $idClientWeb);
        }
    }

    $zaddress = _DB_PREFIX_ . 'zaddress';
    $idWebLivraison = (int) $xml->IdWebAdresseLivraison;
    $idWebFacturation = (int) $xml->IdWebAdresseFacturation;
    $idErpLivraison = (string) $xml->IdERPAdresseLivraison;
    $idErpFacturation = (string) $xml->IdERPAdresseFacturation;

    // Existe-t-il une adresse de facturation « -1 » ?
    $idAddressInvoice = $db->getValue('SELECT id_address FROM `' . $zaddress . '` WHERE code_ERP = -1');

    if ($idWebLivraison !== 0 && $idWebFacturation !== 0
        && (string) $xml->IdWebAdresseLivraison === (string) $xml->IdWebAdresseFacturation
        && $idAddressInvoice
    ) {
        // Adresse de facturation = adresse de livraison
        upsertAddressErp($idWebLivraison, $idErpLivraison, $idClientWeb);

        // On duplique l'adresse de livraison puis on lui assigne le code ERP de facturation
        $address = new Address($idWebLivraison);
        $duplicated = $address->duplicateObject();

        if ($duplicated->id) {
            $db->execute('UPDATE `' . $zaddress . '` SET `code_ERP` = null WHERE `code_ERP` = -1 AND id_customer = ' . $idClientWeb);
            $db->execute(
                'INSERT INTO `' . $zaddress . '` SET `code_ERP` = \'' . pSQL($idErpFacturation) . '\',
                 id_address = ' . (int) $duplicated->id . ', id_customer = ' . $idClientWeb
            );
        }
    } else {
        if ($idWebLivraison !== 0) {
            upsertAddressErp(
                $idWebLivraison,
                $idErpLivraison,
                $idClientWeb,
                $idWebFacturation !== 0 ? '' : ' AND `code_ERP` != -1'
            );
        }
        if ($idWebFacturation !== 0) {
            $db->execute('UPDATE `' . $zaddress . '` SET `code_ERP` = null WHERE `code_ERP` = -1 AND id_customer = ' . $idClientWeb);
            upsertAddressErp($idWebFacturation, $idErpFacturation, $idClientWeb);
        }
    }

    markOrderExported($idOrder);
}

function Statutcommande(SimpleXMLElement $xml, int $defaultLanguageId): void
{
    $idOrder = (int) $xml->NumeroCommandeWeb;
    $statut = (int) $xml->StatutCommandeWeb;

    $order = new Order($idOrder);
    if (!$order->getHistory($defaultLanguageId, $statut)) {
        $order->setCurrentState($statut);
    }

    markOrderExported($idOrder);
}

function majStock(SimpleXMLElement $xml): void
{
    $idProduct = (int) Db::getInstance()->getValue(
        'SELECT id_product FROM `' . _DB_PREFIX_ . 'product`
         WHERE reference = \'' . pSQL((string) $xml->CodeArticle) . '\''
    );

    // Pas de produit pour cette référence
    if ($idProduct === 0) {
        return;
    }

    if (version_compare(_PS_VERSION_, '1.5', '<')) {
        $product = new Product($idProduct);
        $product->quantity = (int) $xml->Stock;
        $product->save();
    } else {
        StockAvailable::setQuantity($idProduct, 0, (int) $xml->Quantite);
    }
}

/* -------------------------------------------------------------------------
 * Point d'entrée
 * ---------------------------------------------------------------------- */

$inputXml = (string) file_get_contents('php://input');

file_put_contents(
    __DIR__ . '/log/Logimport' . date('Ymd') . '.txt',
    "\n\n" . date('Y-m-d H:i:s') . 'inputxml ' . $inputXml,
    FILE_APPEND
);

$db = Db::getInstance();
$db->execute('CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'zcustomer` (id_customer INT(11), `code_ERP` VARCHAR(255) NULL, `encours` decimal(20,2) NULL, PRIMARY KEY (id_customer))');
$db->execute('CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'zaddress` (id_address INT(11), id_customer INT(11), `code_ERP` VARCHAR(255) NULL, PRIMARY KEY (id_address))');
$db->execute('CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'zcategory` (id_category INT(11), `code_ERP` VARCHAR(255) NULL, PRIMARY KEY (id_category))');
$db->execute('CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'zorders` (id_order INT(10), `flag_export` INT(10) NULL, PRIMARY KEY (id_order))');

// Création de la catégorie par défaut XYCONNECT
$idCategDefault = $db->getValue('SELECT id_category FROM `' . _DB_PREFIX_ . 'zcategory` WHERE code_ERP = \'-1\'');
if (!$idCategDefault) {
    $categoryDefault = new Category();
    $categoryDefault->name = createMultiLangField('XYCONNECT');
    $categoryDefault->active = 0;
    $categoryDefault->id_parent = (int) Category::getRootCategory()->id;
    $categoryDefault->link_rewrite = createMultiLangField('XYCONNECT');
    $categoryDefault->add();

    $groups = array_column(Group::getGroups((int) Configuration::get('PS_LANG_DEFAULT')), 'id_group');
    $categoryDefault->updateGroup($groups);

    $db->execute(
        'INSERT INTO `' . _DB_PREFIX_ . 'zcategory` SET `code_ERP` = \'-1\', id_category = ' . (int) $categoryDefault->id
    );
}

// Lecture du XML (sans accès réseau)
libxml_use_internal_errors(true);
try {
    $xmlContent = new SimpleXMLElement($inputXml, LIBXML_NONET);
} catch (Exception $e) {
    http_response_code(400);
    echo 'XML invalide';
    exit;
}

$langId = (int) Configuration::get('PS_LANG_DEFAULT');

match ($xmlContent->getName()) {
    'Article'            => creerArticle($xmlContent, $langId),
    'CategorieCatalogue' => creerCategorie($xmlContent, $langId),
    'ARCommande'         => ARcommande($xmlContent, $langId),
    'StatutCommande'     => Statutcommande($xmlContent, $langId),
    'ArticleStock'       => majStock($xmlContent),
    default              => null,
};