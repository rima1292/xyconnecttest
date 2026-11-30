<?php

declare(strict_types=1);

/**
 * Lanceur de tests minimal (aucune dépendance) : php tests/run.php
 * Base Sage simulée en SQLite + faux serveur Shopify : aucun accès réel.
 */

use SageConnector\Cli\Application;
use SageConnector\Sage\SageArticle;
use SageConnector\Sage\SageReader;
use SageConnector\Sage\SageStock;
use SageConnector\Shopify\AccessTokenProvider;
use SageConnector\Shopify\GraphqlClient;
use SageConnector\Shopify\ShopifyException;
use SageConnector\Shopify\ShopifyGateway;
use SageConnector\Support\Config;
use SageConnector\Support\Lock;
use SageConnector\Support\Logger;
use SageConnector\Support\Text;
use SageConnector\Sync\PriceCalculator;
use SageConnector\Sync\SyncEngine;
use SageConnector\Sync\SyncOptions;
use SageConnector\Tests\Fixtures\FakeShopify;
use SageConnector\Tests\Fixtures\SageFixture;

require dirname(__DIR__) . '/src/autoload.php';
require __DIR__ . '/Fixtures/SageFixture.php';
require __DIR__ . '/Fixtures/FakeShopify.php';

date_default_timezone_set('Africa/Tunis');

$tests = [];
$failures = 0;
$assertions = 0;

function test(string $name, callable $fn): void
{
    global $tests;
    $tests[$name] = $fn;
}

function eq(mixed $expected, mixed $actual, string $message = ''): void
{
    global $assertions;
    $assertions++;
    if ($expected !== $actual) {
        throw new RuntimeException(sprintf(
            "%sattendu %s, obtenu %s",
            $message !== '' ? $message . ' : ' : '',
            var_export($expected, true),
            var_export($actual, true)
        ));
    }
}

function ok(bool $condition, string $message): void
{
    global $assertions;
    $assertions++;
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function tmpDir(): string
{
    $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sagecon-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    return $dir;
}

/** Config de test (équivalente à config.dist.php avec des valeurs de test). */
function testConfig(array $overrides = []): Config
{
    $base = require dirname(__DIR__) . '/config/config.dist.php';
    $base['sage']['dsn'] = 'sqlite::memory:';
    $base['shopify']['shop'] = 'sono-test';
    $base['shopify']['client_id'] = 'client';
    $base['shopify']['client_secret'] = 'secret';
    $base['shopify']['location'] = 'Dépôt Principal';
    // Base neutre pour les tests génériques ; les tests de remise surchargent explicitement
    $base['prices']['web_discount_percent'] = 0;
    $base['prices']['compare_at_price'] = false;
    $base['prices']['default_tax_rate'] = null;
    $config = new Config($base);
    foreach ($overrides as $key => $value) {
        $config = $config->with($key, $value);
    }
    return $config;
}

function quietLogger(): Logger
{
    return new Logger(null, Logger::ERROR, Logger::DEBUG, 0, false);
}

function gateway(FakeShopify $fake, ?string $cache = null): ShopifyGateway
{
    $tokens = new AccessTokenProvider($fake, 'sono-test.myshopify.com', 'client', 'secret', null, $cache);
    $client = new GraphqlClient($fake, $tokens, 'sono-test.myshopify.com', '2026-10', quietLogger(), static function (float $s): void {
    });
    return new ShopifyGateway($client, 3); // petite page pour tester la pagination
}

function reader(PDO $pdo, array $depots = [1], string $mode = 'available', ?int $priceCategory = null): SageReader
{
    return new SageReader($pdo, $depots, [1], $priceCategory);
}

/** Boutique Shopify de test reprenant le catalogue Sage. */
function standardShop(): FakeShopify
{
    $fake = new FakeShopify();
    $fake->taxesIncluded = true; // prix affichés TTC
    $fake->addVariant('10531', 10000.000, 0, title: 'Nord Stage 2 HA88');      // prix 9000 HT -> 10710 TTC, stock 5-1 = 4
    $fake->addVariant('10541', 8925.000, 1);                                     // 7500*1.19 = 8925 identique ; stock 2-1 = 1 identique
    $fake->addVariant('12001', 238.000, 3);                                      // Sage TTC 238 -> identique ; stock 10
    $fake->addVariant('116-15', 119.000, 2);                                     // 100*1.19 = 119 ; stock 0 (passe à 0)
    $fake->addVariant('livre1', 50.000, 7);                                      // casse différente ; 50*1.07 = 53.5
    $fake->addVariant('EXO1', 1000.000, 1);                                      // exonéré : 1000 identique
    $fake->addVariant('NOSTOCK', 238.000, null, tracked: false);                 // service : pas de stock
    $fake->addVariant('NOPRICE', 10.000, 0);                                     // prix Sage nul -> ignoré
    $fake->addVariant('NOTAX', 100.000, 4);                                      // pas de TVA -> ignoré
    $fake->addVariant('BIGJUMP', 200.000, 3);                                    // 595 TTC = +197 % -> bloqué
    $fake->addVariant('PROMO', 50.000, 1, tags: ['prix-manuel']);                // absent de Sage
    $fake->addVariant('10531-PROMO-ONLY', 1.0, 1);                               // absent de Sage
    $fake->addVariant('', 10.0, 1, title: 'Produit sans SKU');
    $fake->addVariant('ACCENT', 1190.000, 5, committed: 1);                      // dispo Sage négatif -> 0
    $fake->addVariant('CTRM', 357.000, 0);                                       // contremarque
    return $fake;
}

/* ======================================================================== */
/* Tests unitaires                                                           */
/* ======================================================================== */

test('Text : refKey, décimales, encodage Windows-1252, UUID', function (): void {
    eq('ABC-1', Text::refKey('  abc-1 '));
    eq('10710.000', Text::decimal(10710, 3));
    eq('GUITARE ÉLECTRIQUE', Text::toUtf8("GUITARE \xC9LECTRIQUE"));
    eq('déjà UTF-8', Text::toUtf8('déjà UTF-8'));
    ok((bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', Text::uuid()), 'UUID v4 invalide');
});

test('SageStock : modes réel / disponible / à terme', function (): void {
    $s = new SageStock('X', 10, 2, 1, 5);
    eq(10.0, $s->quantity('real'));
    eq(7.0, $s->quantity('available'));
    eq(12.0, $s->quantity('forecast'));
});

test('PriceCalculator : HT->TTC, TTC->HT, arrondi, TVA manquante', function (): void {
    $art = fn (float $p, bool $ttc, ?float $rate) => new SageArticle('R', 'D', $p, $ttc, 0, $rate, true, false, true, false);
    $ttcShop = new PriceCalculator(true);
    eq([10710.0, null], $ttcShop->target($art(9000, false, 19)));
    eq([238.0, null], $ttcShop->target($art(238, true, 19)));
    eq([53.5, null], $ttcShop->target($art(50, false, 7)));
    eq(null, $ttcShop->target($art(100, false, null))[0]);
    eq(null, $ttcShop->target($art(0, false, 19))[0]);
    eq([119.0, null], (new PriceCalculator(true, 19.0))->target($art(100, false, null)), 'taux par défaut');
    eq([200.0, null], (new PriceCalculator(false))->target($art(238, true, 19)));
    eq([10710.0, null], (new PriceCalculator(true, null, 3, 1.0))->target($art(9000.3, false, 19)));
    ok($ttcShop->equals(10.0004, 10.0), 'égalité à 3 décimales');
    ok(!$ttcShop->equals(10.001, 10.0), 'différence de 1 millime');
});

test('PriceCalculator : remise web 10 % sur prix fiche TTC', function (): void {
    $art = fn (float $p, bool $ttc, ?float $rate) => new SageArticle('R', 'D', $p, $ttc, 0, $rate, true, false, true, false);
    $calc = new PriceCalculator(true, 19.0, 3, 0.0, 10.0);
    eq([214.2, null], $calc->target($art(238, true, 19)), '238 TTC - 10 %');
    eq([238.0, null], $calc->regular($art(238, true, 19)), 'prix normal sans remise');
    eq([9639.0, null], $calc->target($art(10710, true, 19)));
    eq([180.0, null], (new PriceCalculator(false, 19.0, 3, 0.0, 10.0))->target($art(238, true, 19)), 'boutique HT : 238/1.19*0.9');
    eq([214.0, null], (new PriceCalculator(true, 19.0, 3, 1.0, 10.0))->target($art(238, true, 19)), 'arrondi au dinar');
    try {
        new PriceCalculator(true, null, 3, 0.0, 100.0);
        ok(false, 'remise de 100 % acceptée');
    } catch (InvalidArgumentException) {
        ok(true, '');
    }
});

test('Config : notation pointée et surcharge', function (): void {
    $c = new Config(['a' => ['b' => 1]]);
    eq(1, $c->get('a.b'));
    eq('x', $c->get('a.c', 'x'));
    eq(2, $c->with('a.b', 2)->get('a.b'));
    eq(1, $c->get('a.b'), 'immutabilité');
});

test('Lock : deux processus ne peuvent pas tourner en même temps', function (): void {
    $path = tmpDir() . '/sync.lock';
    $a = new Lock($path);
    $b = new Lock($path);
    ok($a->acquire(), 'premier verrou');
    ok(!$b->acquire(), 'second verrou refusé');
    $a->release();
    ok($b->acquire(), 'verrou repris après libération');
    $b->release();
});

test('AccessTokenProvider : normalisation du domaine', function (): void {
    eq('sono.myshopify.com', AccessTokenProvider::normalizeShopDomain('sono'));
    eq('sono.myshopify.com', AccessTokenProvider::normalizeShopDomain('https://Sono.myshopify.com/admin'));
    try {
        AccessTokenProvider::normalizeShopDomain('store.sonomusic.tn');
        ok(false, 'domaine public accepté à tort');
    } catch (ShopifyException) {
        ok(true, '');
    }
});

/* ======================================================================== */
/* Lecture Sage                                                              */
/* ======================================================================== */

test('Sage : articles, TVA article/famille, prix TTC, exclusion AR_Type 1', function (): void {
    $articles = reader(SageFixture::create())->articles();
    ok(!isset($articles['GAMME']), 'AR_Type 1 exclu');
    eq(19.0, $articles['10531']->taxRate, 'TVA famille 005');
    eq(7.0, $articles['LIVRE1']->taxRate, 'TVA famille 009');
    eq(0.0, $articles['EXO1']->taxRate, 'TVA article EXO prioritaire');
    eq(null, $articles['NOTAX']->taxRate, 'sans TVA');
    ok($articles['12001']->salePriceIncludesTax, 'prix TTC');
    ok(!$articles['NOSTOCK']->stockManaged, 'sans suivi de stock');
    ok(!$articles['SOMMEIL1']->isSellable(), 'en sommeil');
    ok(!$articles['NONPUB']->isSellable(), 'non publié');
    eq('GUITARE ÉLECTRIQUE', $articles['ACCENT']->designation);
});

test('Sage : catégorie tarifaire', function (): void {
    $articles = reader(SageFixture::create(), [1], 'available', 2)->articles();
    eq(8500.0, $articles['10531']->salePrice, 'prix de la catégorie 2');
    eq(7500.0, $articles['10541']->salePrice, 'repli sur le prix fiche');
});

test('Sage : stock limité aux dépôts configurés (REBUT/BACKLINE exclus)', function (): void {
    $pdo = SageFixture::create();
    eq(4.0, reader($pdo, [1])->stocks()['10531']->quantity('available'), 'Dépôt Principal seul');
    eq(12.0, reader($pdo, [1, 2, 3])->stocks()['10531']->quantity('real'), '3 dépôts (comportement XYConnect)');
    eq(['10531'], array_map('strval', array_keys(reader($pdo)->stocks(['10531']))), 'filtre par référence');
});

test('Sage : liste des dépôts et des taux', function (): void {
    $r = reader(SageFixture::create());
    eq([1 => 'Depot Principal', 2 => 'REBUT', 3 => 'BACKLINE'], $r->depots());
    eq(19.0, $r->taxRates()['C19 - TVA 19%']);
    ok(!isset($r->taxRates()['TF - Timbre']), 'taxe forfaitaire ignorée');
    eq(['total' => 16, 'published' => 15, 'asleep' => 1], $r->articleCounts());
});

/* ======================================================================== */
/* Client Shopify                                                            */
/* ======================================================================== */

test('Shopify : jeton client credentials mis en cache et renouvelé sur 401', function (): void {
    $fake = new FakeShopify();
    $cache = tmpDir() . '/token.json';
    $gw = gateway($fake, $cache);
    $gw->shop();
    $gw->shop();
    eq(1, $fake->tokenRequests, 'un seul jeton demandé');
    ok(is_file($cache), 'jeton mis en cache');
    gateway($fake, $cache)->shop();
    eq(1, $fake->tokenRequests, 'jeton relu depuis le cache');
    $fake->unauthorizedNext = 1;
    gateway($fake, $cache)->shop();
    eq(2, $fake->tokenRequests, 'nouveau jeton après 401');
});

test('Shopify : secret invalide = message clair', function (): void {
    $fake = new FakeShopify();
    $tokens = new AccessTokenProvider($fake, 'sono-test.myshopify.com', 'client', 'mauvais');
    try {
        $tokens->token();
        ok(false, 'exception attendue');
    } catch (ShopifyException $e) {
        ok(str_contains($e->getMessage(), 'Client secret invalide'), $e->getMessage());
    }
});

test('Shopify : reprise après limitation THROTTLED', function (): void {
    $fake = new FakeShopify();
    $fake->throttleNext = 2;
    eq('Sono Music Test', gateway($fake)->shop()['name']);
});

test('Shopify : pagination des variantes et emplacement', function (): void {
    $fake = standardShop();
    $gw = gateway($fake);
    $variants = $gw->variants('gid://shopify/Location/1');
    eq(15, count($variants), 'toutes les pages lues');
    eq('gid://shopify/Location/1', $gw->resolveLocation('dépôt principal')['id']);
    try {
        $gw->resolveLocation('Ancien entrepôt');
        ok(false, 'emplacement inactif accepté');
    } catch (ShopifyException) {
        ok(true, '');
    }
    eq('gid://shopify/Location/1', $gw->resolveLocation('')['id'], 'unique emplacement actif');
});

/* ======================================================================== */
/* Moteur de synchronisation                                                 */
/* ======================================================================== */

function engine(FakeShopify $fake, ?Config $config = null, ?string $reports = null): SyncEngine
{
    return new SyncEngine(reader(SageFixture::create()), gateway($fake), $config ?? testConfig(), quietLogger(), $reports);
}

test('Simulation : calcule tout, n\'écrit rien, produit les CSV', function (): void {
    $fake = standardShop();
    $before = $fake->variants;
    $dir = tmpDir();
    $report = engine($fake, null, $dir)->run(new SyncOptions(dryRun: true));

    eq($before, $fake->variants, 'aucune variante modifiée');
    foreach ($fake->calls as $call) {
        ok(!str_contains($call['query'], 'mutation'), 'aucune mutation envoyée en simulation');
    }
    $runDir = glob($dir . '/*-simulation')[0] ?? '';
    ok(is_file($runDir . '/modifications.csv'), 'rapport modifications.csv');
    ok(is_file($runDir . '/shopify_sans_article_sage.csv'), 'rapport sans article Sage');
    $missing = (string) file_get_contents($runDir . '/sage_publie_absent_de_shopify.csv');
    ok(str_contains($missing, 'PUBNOTSHOP'), 'article publié absent de Shopify listé');
    ok(!str_contains($missing, 'SOMMEIL1'), 'article en sommeil non listé');
    ok(str_starts_with((string) file_get_contents($runDir . '/modifications.csv'), "\xEF\xBB\xBF"), 'BOM UTF-8 pour Excel');
    eq(2, $report->get('prix_modifies'), '10531 et LIVRE1 (116-15, ACCENT, CTRM déjà au bon prix TTC)');
});

test('Synchro réelle : prix et stock exacts, aucune catégorie/collection touchée', function (): void {
    $fake = standardShop();
    $report = engine($fake)->run(new SyncOptions());

    // Prix (boutique TTC)
    eq('10710.000', $fake->variantBySku('10531')['price'], '9000 HT * 1.19');
    eq('8925.000', $fake->variantBySku('10541')['price'], 'inchangé');
    eq('238.000', $fake->variantBySku('12001')['price'], 'Sage déjà TTC');
    eq('119.000', $fake->variantBySku('116-15')['price']);
    eq('53.500', $fake->variantBySku('livre1')['price'], 'TVA 7 % + SKU en minuscules');
    eq('1000.000', $fake->variantBySku('EXO1')['price'], 'exonéré');
    eq('10.000', $fake->variantBySku('NOPRICE')['price'], 'prix Sage nul : ignoré');
    eq('100.000', $fake->variantBySku('NOTAX')['price'], 'TVA manquante : ignoré');
    eq('200.000', $fake->variantBySku('BIGJUMP')['price'], 'garde-fou +197 %');
    eq('1190.000', $fake->variantBySku('ACCENT')['price']);

    // Stock (on_hand, dépôt 1, disponible = sto - res - prepa)
    eq(4, $fake->variantBySku('10531')['level']['on_hand'], 'REBUT/BACKLINE exclus, réservé déduit');
    eq(1, $fake->variantBySku('10541')['level']['on_hand']);
    eq(10, $fake->variantBySku('12001')['level']['on_hand']);
    eq(0, $fake->variantBySku('116-15')['level']['on_hand']);
    eq(0, $fake->variantBySku('ACCENT')['level']['on_hand'], 'disponible négatif => 0');
    eq(-1, $fake->variantBySku('ACCENT')['level']['available'], 'Shopify garde sa commande non expédiée');
    eq(null, $fake->variantBySku('NOSTOCK')['level'], 'article sans suivi de stock non touché');
    ok(!$fake->variantBySku('NOSTOCK')['inventoryItem']['tracked'], 'suivi non activé sur un service');
    eq(1, $fake->variantBySku('PROMO')['level']['on_hand'], 'produit absent de Sage non touché');

    // Compteurs
    eq(2, $report->get('prix_modifies'));
    eq(1, $report->get('prix_bloques'));
    eq(2, $report->get('prix_ignores'));
    eq(2, $report->get('sans_correspondance'));
    eq(1, $report->get('sans_sku'));
    ok(!$report->hasErrors(), 'aucune erreur');

    // Aucune mutation autre que prix / stock
    foreach ($fake->calls as $call) {
        if (str_contains($call['query'], 'mutation')) {
            ok(
                str_contains($call['query'], 'productVariantsBulkUpdate') || str_contains($call['query'], 'inventorySetQuantities'),
                'mutation inattendue : ' . substr($call['query'], 0, 60)
            );
            ok(!preg_match('/collection|productUpdate|productCreate|productDelete|title/i', $call['query']), 'collections/titres jamais modifiés');
        }
    }
    // Idempotence + compare-and-swap envoyés
    ok(count(array_unique($fake->idempotencyKeys)) === count($fake->idempotencyKeys) && $fake->idempotencyKeys !== [], 'clé @idempotent unique par appel');
});

test('Deuxième passage : plus rien à modifier (idempotent)', function (): void {
    $fake = standardShop();
    engine($fake)->run(new SyncOptions());
    $callsBefore = count($fake->calls);
    $report = engine($fake)->run(new SyncOptions());
    eq(0, $report->get('prix_modifies'));
    eq(0, $report->get('stocks_modifies'));
    $mutations = array_filter(array_slice($fake->calls, $callsBefore), static fn ($c) => str_contains($c['query'], 'mutation'));
    eq(0, count($mutations), 'aucune écriture au second passage');
});

test('Boutique en HT : prix envoyé HT, conversion TTC->HT', function (): void {
    $fake = new FakeShopify();
    $fake->taxesIncluded = false;
    $fake->addVariant('10531', 1.0, 0);
    $fake->addVariant('12001', 1.0, 0);
    engine($fake, testConfig(['prices.max_change_percent' => 0]))->run(new SyncOptions(stock: false));
    eq('9000.000', $fake->variantBySku('10531')['price']);
    eq('200.000', $fake->variantBySku('12001')['price'], '238 TTC / 1.19');
});

test('--force : passe outre le garde-fou de prix', function (): void {
    $fake = standardShop();
    engine($fake)->run(new SyncOptions(force: true, stock: false));
    eq('595.000', $fake->variantBySku('BIGJUMP')['price']);
});

test('Tags : prix-manuel et sage-ignore respectés', function (): void {
    $fake = new FakeShopify();
    $fake->addVariant('10531', 100.0, 0, tags: ['prix-manuel']);
    $fake->addVariant('10541', 100.0, 0, tags: ['Sage-Ignore']);
    engine($fake, testConfig(['prices.max_change_percent' => 0]))->run(new SyncOptions());
    eq('100.000', $fake->variantBySku('10531')['price'], 'prix manuel conservé');
    eq(4, $fake->variantBySku('10531')['level']['on_hand'], 'stock quand même synchronisé');
    eq('100.000', $fake->variantBySku('10541')['price'], 'produit ignoré');
    eq(0, $fake->variantBySku('10541')['level']['on_hand'], 'stock non touché');
});

test('Doublon de SKU : ignoré et signalé', function (): void {
    $fake = new FakeShopify();
    $fake->addVariant('10531', 1.0, 0);
    $fake->addVariant('10531', 1.0, 0);
    $report = engine($fake)->run(new SyncOptions());
    eq(1, $report->get('doublons_sku'));
    eq(0, $report->get('correspondances'));
    eq(2, count($report->duplicates));
});

test('Suivi de stock activé automatiquement + article non stocké à l\'emplacement', function (): void {
    $fake = new FakeShopify();
    $fake->addVariant('12001', 238.0, null, tracked: false);
    $report = engine($fake)->run(new SyncOptions());
    ok($fake->variantBySku('12001')['inventoryItem']['tracked'], 'suivi activé');
    eq(10, $fake->variantBySku('12001')['level']['on_hand'], 'stock créé à l\'emplacement');
    eq(1, $report->get('suivi_active'));
});

test('Vente concurrente : conflit détecté, stock non écrasé, repris au passage suivant', function (): void {
    $fake = new FakeShopify();
    $fake->addVariant('10531', 10710.0, 7);
    $fake->addVariant('12001', 238.0, 3);
    // Entre la lecture et l'écriture, une vente fait passer 10531 de 7 à 6
    $item = $fake->variantBySku('10531')['inventoryItem']['id'];
    $fake->concurrentSale = [$item => 6];
    $report = engine($fake)->run(new SyncOptions());
    eq(1, $report->get('stocks_concurrents'), 'conflit compté');
    eq(6, $fake->variantBySku('10531')['level']['on_hand'], 'la vente n\'est pas écrasée');
    eq(10, $fake->variantBySku('12001')['level']['on_hand'], 'les autres lignes passent quand même');
    ok(!$report->hasErrors(), 'un conflit n\'est pas une erreur');
    engine($fake)->run(new SyncOptions());
    eq(4, $fake->variantBySku('10531')['level']['on_hand'], 'repris au passage suivant');
});

test('Garde-fou : mise à zéro massive bloquée (mauvais dépôt)', function (): void {
    $fake = new FakeShopify();
    $refs = ['10531', '10541', '12001', 'LIVRE1', 'EXO1', 'NOTAX', 'BIGJUMP', 'PUBNOTSHOP', 'ACCENT', '116-15'];
    foreach ($refs as $ref) {
        $fake->addVariant($ref, 1.0, 5);
    }
    $config = testConfig(['stock.depots' => [99], 'stock.mass_zero_guard_min' => 5]);
    $report = (new SyncEngine(new SageReader(SageFixture::create(), [99]), gateway($fake), $config, quietLogger()))->run(new SyncOptions(prices: false));
    ok($report->hasErrors(), 'erreur signalée');
    eq(5, $fake->variantBySku('10531')['level']['on_hand'], 'stock conservé');
});

test('Devise différente : prix non envoyés, stock oui', function (): void {
    $fake = new FakeShopify();
    $fake->currency = 'EUR';
    $fake->addVariant('10531', 1.0, 0);
    engine($fake)->run(new SyncOptions());
    eq('1.000', $fake->variantBySku('10531')['price']);
    eq(4, $fake->variantBySku('10531')['level']['on_hand']);
});

test('--sku : seules les références demandées', function (): void {
    $fake = standardShop();
    engine($fake)->run(new SyncOptions(skus: ['10531']));
    eq('10710.000', $fake->variantBySku('10531')['price']);
    eq('119.000', $fake->variantBySku('116-15')['price'], 'non traité');
    eq(2, $fake->variantBySku('116-15')['level']['on_hand'], 'non traité');
});

test('Remise web 10 % + prix barré (cas Sono Music : fiche TTC, boutique TTC)', function (): void {
    $fake = new FakeShopify();
    $fake->taxesIncluded = true;
    $fake->addVariant('12001', 238.0, 10);   // fiche Sage 238 TTC
    $fake->addVariant('116-15', 119.0, 0);   // fiche Sage 100 HT -> 119 TTC
    $config = testConfig(['prices.web_discount_percent' => 10, 'prices.compare_at_price' => true]);
    $report = engine($fake, $config)->run(new SyncOptions());
    eq('214.200', $fake->variantBySku('12001')['price'], '238 - 10 %');
    eq('238.000', $fake->variantBySku('12001')['compareAtPrice'], 'prix barré = prix fiche');
    eq('107.100', $fake->variantBySku('116-15')['price'], '119 - 10 %');
    eq('119.000', $fake->variantBySku('116-15')['compareAtPrice']);
    ok(!$report->hasErrors(), 'aucune erreur');

    // Second passage : rien à réécrire
    $before = count($fake->calls);
    engine($fake, $config)->run(new SyncOptions());
    $mutations = array_filter(array_slice($fake->calls, $before), static fn ($c) => str_contains($c['query'], 'mutation'));
    eq(0, count($mutations), 'idempotent avec remise');

    // Fin de la remise : prix normal remis et prix barré retiré
    engine($fake, testConfig(['prices.web_discount_percent' => 0, 'prices.compare_at_price' => true]))->run(new SyncOptions());
    eq('238.000', $fake->variantBySku('12001')['price']);
    eq(null, $fake->variantBySku('12001')['compareAtPrice'], 'prix barré retiré');
});

test('Remise web sans prix barré : compareAtPrice jamais touché', function (): void {
    $fake = new FakeShopify();
    $id = $fake->addVariant('12001', 238.0, 10);
    $fake->variants[$id]['compareAtPrice'] = '300.000'; // saisi à la main dans Shopify
    engine($fake, testConfig(['prices.web_discount_percent' => 10]))->run(new SyncOptions());
    eq('214.200', $fake->variantBySku('12001')['price']);
    eq('300.000', $fake->variantBySku('12001')['compareAtPrice'], 'prix barré manuel conservé');
});

test('Configuration livrée (config.dist.php) = réglages Sono Music', function (): void {
    $dist = new Config(require dirname(__DIR__) . '/config/config.dist.php');
    eq(10, $dist->get('prices.web_discount_percent'));
    eq(true, $dist->get('prices.compare_at_price'));
    eq(19, $dist->get('prices.default_tax_rate'));
    eq([1], $dist->get('stock.depots'));
    ok(str_contains((string) $dist->get('sage.dsn'), 'SONOMUSIC-SRV\\SAGE100'), 'serveur SQL');

    // Bout en bout avec ces réglages : fiche 238 TTC -> 214,200 sur le site, 238 barré
    $fake = new FakeShopify();
    $fake->addVariant('12001', 238.0, 10);
    $config = $dist->with('sage.dsn', 'sqlite::memory:')
        ->with('shopify.shop', 'sono-test')->with('shopify.client_id', 'client')->with('shopify.client_secret', 'secret')
        ->with('shopify.location', 'Dépôt Principal');
    engine($fake, $config)->run(new SyncOptions());
    eq('214.200', $fake->variantBySku('12001')['price']);
    eq('238.000', $fake->variantBySku('12001')['compareAtPrice']);
});

test('Coût d\'achat et « taxable » si activés', function (): void {
    $fake = new FakeShopify();
    $fake->addVariant('EXO1', 1000.0, 1, taxable: true);
    engine($fake, testConfig(['prices.sync_cost' => true, 'prices.sync_taxable' => true]))->run(new SyncOptions());
    ok(!$fake->variantBySku('EXO1')['taxable'], 'exonéré => non taxable');
    eq('800.000', $fake->variantBySku('EXO1')['inventoryItem']['unitCost']['amount']);
});

/* ======================================================================== */
/* Ligne de commande                                                         */
/* ======================================================================== */

test('CLI : check, run --dry-run, run, status, codes retour', function (): void {
    $base = tmpDir();
    $fake = standardShop();
    $app = fn () => new Application($base, $fake, SageFixture::create(), testConfig(), static function (float $s): void {
    });
    ob_start();
    eq(0, $app()->run(['sync.php', 'check', '--quiet']), 'check');
    eq(0, $app()->run(['sync.php', 'run', '--dry-run', '--quiet']), 'simulation');
    eq('10000.000', $fake->variantBySku('10531')['price'], 'simulation sans écriture');
    eq(0, $app()->run(['sync.php', 'run', '--quiet']), 'synchro');
    eq('10710.000', $fake->variantBySku('10531')['price']);
    eq(0, $app()->run(['sync.php', 'status', '--quiet']), 'status');
    eq(2, $app()->run(['sync.php', 'inconnue', '--quiet']), 'commande inconnue');
    ob_end_clean();
    $state = json_decode((string) file_get_contents($base . '/var/state.json'), true);
    ok(isset($state['last_run'], $state['last_dry_run']), 'état enregistré');
    ok(glob($base . '/var/log/sync-*.log') !== [], 'journal écrit');

    // Lancement concurrent refusé
    $lock = new Lock($base . '/var/sync.lock');
    $lock->acquire();
    eq(3, $app()->run(['sync.php', 'run', '--quiet']), 'déjà en cours');
    $lock->release();
});

/* ======================================================================== */

$start = microtime(true);
foreach ($tests as $name => $fn) {
    try {
        $fn();
        fwrite(STDOUT, "  \033[32mOK\033[0m   $name\n");
    } catch (Throwable $e) {
        $failures++;
        fwrite(STDOUT, "  \033[31mÉCHEC\033[0m $name\n         " . $e->getMessage() . "\n         " . basename($e->getFile()) . ':' . $e->getLine() . "\n");
    }
}
fwrite(STDOUT, sprintf(
    "\n%d tests, %d assertions, %d échec(s) — %.2f s\n",
    count($tests),
    $assertions,
    $failures,
    microtime(true) - $start
));
exit($failures === 0 ? 0 : 1);
