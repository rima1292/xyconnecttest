<?php

declare(strict_types=1);

namespace SageConnector\Tests\Fixtures;

use PDO;

/**
 * Fausse base Sage 100 en SQLite mémoire : mêmes noms de tables/colonnes que SQL Server.
 * Données inspirées de vos captures (articles NORD, YAMAHA…, dépôts Principal / REBUT / BACKLINE).
 */
final class SageFixture
{
    public static function create(): PDO
    {
        $pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_CASE => PDO::CASE_UPPER,
        ]);

        $pdo->exec('CREATE TABLE P_COMMUNICATION (N_CatCompta INTEGER)');
        $pdo->exec('CREATE TABLE F_DEPOT (DE_No INTEGER, DE_Intitule TEXT)');
        $pdo->exec('CREATE TABLE F_TAXE (TA_Code TEXT, TA_Intitule TEXT, TA_Taux REAL, TA_TTaux INTEGER)');
        $pdo->exec('CREATE TABLE F_ARTICLE (AR_Ref TEXT, AR_Design TEXT, FA_CodeFamille TEXT, AR_Type INTEGER,
            AR_PrixVen REAL, AR_PrixAch REAL, AR_PrixTTC INTEGER, AR_Publie INTEGER, AR_Sommeil INTEGER,
            AR_SuiviStock INTEGER, AR_Contremarque INTEGER)');
        $pdo->exec('CREATE TABLE F_ARTCOMPTA (AR_Ref TEXT, ACP_Type INTEGER, ACP_Champ INTEGER, ACP_ComptaCPT_Taxe1 TEXT)');
        $pdo->exec('CREATE TABLE F_FAMCOMPTA (FA_CodeFamille TEXT, FCP_Type INTEGER, FCP_Champ INTEGER, FCP_ComptaCPT_Taxe1 TEXT)');
        $pdo->exec('CREATE TABLE F_ARTCLIENT (AR_Ref TEXT, AC_Categorie INTEGER, AC_PrixVen REAL, AC_PrixTTC INTEGER)');
        $pdo->exec('CREATE TABLE F_ARTSTOCK (AR_Ref TEXT, DE_No INTEGER, AS_QteSto REAL, AS_QteRes REAL, AS_QtePrepa REAL, AS_QteCom REAL)');
        $pdo->exec('CREATE TABLE F_ARTENUMREF (AR_Ref TEXT, AE_Ref TEXT, AG_No1 INTEGER, AG_No2 INTEGER, AE_Sommeil INTEGER)');
        $pdo->exec('CREATE TABLE F_GAMSTOCK (AR_Ref TEXT, AG_No1 INTEGER, AG_No2 INTEGER, DE_No INTEGER,
            GS_QteSto REAL, GS_QteRes REAL, GS_QtePrepa REAL, GS_QteCom REAL)');

        $pdo->exec('INSERT INTO P_COMMUNICATION VALUES (1)');
        $pdo->exec("INSERT INTO F_DEPOT VALUES (1, 'Depot Principal'), (2, 'REBUT'), (3, 'BACKLINE')");
        $pdo->exec("INSERT INTO F_TAXE VALUES ('C19', 'TVA 19%', 19, 0), ('C07', 'TVA 7%', 7, 0), ('EXO', 'Exonéré', 0, 0), ('TF', 'Timbre', 1, 1)");

        // Familles comptables : la famille ne sert QU'À trouver la TVA
        $pdo->exec("INSERT INTO F_FAMCOMPTA VALUES ('005', 0, 1, 'C19'), ('011', 0, 1, 'C19'), ('009', 0, 1, 'C07')");

        $articles = [
            // ref, désignation, famille, type, prixVen, prixAch, TTC, publié, sommeil, suiviStock, contremarque
            ['10531', 'NORD STAGE 2 HA88 + PUPITRE +SOFT CASE', '005', 0, 9000.0, 6500.0, 0, 1, 0, 2, 0],
            ['10541', 'NORD PIANO2 HP+ PUPITRE+PEDALE SUTAIN+SOFT CASE', '005', 0, 7500.0, 5000.0, 0, 1, 0, 2, 0],
            ['12001', 'SUPPORT POUR CLAVIER NORD', '005', 0, 238.0, 150.0, 1, 1, 0, 2, 0],      // prix TTC
            ['116-15', 'ETUI POUR CYMBALES', '011', 0, 100.0, 60.0, 0, 1, 0, 2, 0],
            ['LIVRE1', 'METHODE DE PIANO', '009', 0, 50.0, 30.0, 0, 1, 0, 2, 0],                  // TVA 7 %
            ['EXO1', 'INSTRUMENT EXONERE', 'XXX', 0, 1000.0, 800.0, 0, 1, 0, 2, 0],               // TVA article EXO
            ['NOSTOCK', 'PRESTATION INSTALLATION', '005', 0, 200.0, 0.0, 0, 1, 0, 0, 0],          // pas de suivi de stock
            ['SOMMEIL1', 'ANCIEN ARTICLE', '005', 0, 10.0, 5.0, 0, 1, 1, 2, 0],
            ['NONPUB', 'ARTICLE NON PUBLIE', '005', 0, 10.0, 5.0, 0, 0, 0, 2, 0],
            ['GAMME', 'ARTICLE TYPE 1', '005', 1, 10.0, 5.0, 0, 1, 0, 2, 0],                      // AR_Type 1 exclu
            ['NOPRICE', 'ARTICLE SANS PRIX', '005', 0, 0.0, 0.0, 0, 1, 0, 2, 0],
            ['NOTAX', 'ARTICLE SANS TVA', 'ZZZ', 0, 100.0, 50.0, 0, 1, 0, 2, 0],
            ['BIGJUMP', 'PRIX QUI DOUBLE', '005', 0, 500.0, 100.0, 0, 1, 0, 2, 0],
            ['CTRM', 'ARTICLE CONTREMARQUE', '005', 0, 300.0, 100.0, 0, 1, 0, 2, 1],
            ['PUBNOTSHOP', 'PUBLIE MAIS ABSENT DE SHOPIFY', '005', 0, 99.0, 10.0, 0, 1, 0, 2, 0],
            ['ACCENT', 'GUITARE ÉLECTRIQUE', '005', 0, 1000.0, 600.0, 0, 1, 0, 2, 0],
        ];
        $stmt = $pdo->prepare('INSERT INTO F_ARTICLE VALUES (?,?,?,?,?,?,?,?,?,?,?)');
        foreach ($articles as $a) {
            $stmt->execute($a);
        }
        $pdo->exec("INSERT INTO F_ARTCOMPTA VALUES ('EXO1', 0, 1, 'EXO')");
        $pdo->exec("INSERT INTO F_ARTCLIENT VALUES ('10531', 2, 8500.0, 0)"); // catégorie tarifaire 2

        $stocks = [
            // ref, dépôt, sto, res, prepa, com
            ['10531', 1, 5, 1, 0, 2],
            ['10531', 2, 3, 0, 0, 0],   // REBUT : ne doit pas compter
            ['10531', 3, 4, 0, 0, 0],   // BACKLINE : ne doit pas compter
            ['10541', 1, 2, 0, 1, 0],
            ['12001', 1, 10, 0, 0, 0],
            ['116-15', 1, 0, 0, 0, 0],
            ['LIVRE1', 1, 7, 0, 0, 0],
            ['EXO1', 1, 1, 0, 0, 0],
            ['NOTAX', 1, 4, 0, 0, 0],
            ['BIGJUMP', 1, 3, 0, 0, 0],
            ['CTRM', 1, 0, 0, 0, 0],
            ['PUBNOTSHOP', 1, 6, 0, 0, 0],
            ['ACCENT', 1, 2, 3, 0, 0],  // disponible négatif -> 0
        ];
        $stmt = $pdo->prepare('INSERT INTO F_ARTSTOCK VALUES (?,?,?,?,?,?)');
        foreach ($stocks as $s) {
            $stmt->execute($s);
        }
        return $pdo;
    }
}
