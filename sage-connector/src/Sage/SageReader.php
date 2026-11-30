<?php

declare(strict_types=1);

namespace SageConnector\Sage;

use PDO;
use SageConnector\Support\Text;

/**
 * Lecture des données Sage 100cloud (SQL Server) — SELECT uniquement, jamais d'écriture.
 *
 * Volontairement, AUCUNE famille ni catalogue Sage n'est envoyé au site. La famille est seulement
 * utilisée en interne pour retrouver le taux de TVA (F_FAMCOMPTA), comme le fait Sage lui-même.
 *
 * Les colonnes sont lues en MAJUSCULES (PDO::CASE_UPPER) et le SQL reste compatible SQL Server
 * ET SQLite (base de test) : pas de TOP / ISNULL / CONVERT.
 */
final class SageReader
{
    private ?int $comptaCategory;

    /**
     * @param list<int>  $depots         Dépôts (DE_No) cumulés pour le stock
     * @param list<int>  $excludedTypes  AR_Type exclus (XYConnect excluait 1 = articles de type « gamme/nomenclature »)
     * @param int|null   $priceCategory  Catégorie tarifaire (F_ARTCLIENT.AC_Categorie) ; null = prix de la fiche article
     * @param int|null   $comptaCategory Catégorie comptable pour la TVA ; null = celle du site marchand (P_COMMUNICATION)
     */
    public function __construct(
        private PDO $pdo,
        private array $depots = [1],
        private array $excludedTypes = [1],
        private ?int $priceCategory = null,
        ?int $comptaCategory = null,
        private bool $includeVariants = false,
        private string $encoding = 'auto',
    ) {
        $this->depots = array_values(array_unique(array_map('intval', $this->depots)));
        if ($this->depots === []) {
            throw new \InvalidArgumentException('Aucun dépôt Sage configuré (stock.depots).');
        }
        $this->comptaCategory = $comptaCategory;
    }

    /* ------------------------------------------------------------------ */
    /* Articles                                                            */
    /* ------------------------------------------------------------------ */

    /**
     * Tous les articles (et énumérés de gamme si activé), indexés par Text::refKey(référence).
     * @param list<string> $references filtre optionnel
     * @return array<string, SageArticle>
     */
    public function articles(array $references = []): array
    {
        $cat = $this->comptaCategory();
        $params = [':cat1' => $cat, ':cat2' => $cat];

        $priceCols = '';
        $priceJoin = '';
        if ($this->priceCategory !== null) {
            $priceCols = ', tc.AC_PrixVen AS PRIX_CAT, tc.AC_PrixTTC AS TTC_CAT';
            $priceJoin = ' LEFT JOIN F_ARTCLIENT tc ON tc.AR_Ref = a.AR_Ref AND tc.AC_Categorie = :pcat';
            $params[':pcat'] = $this->priceCategory;
        }

        $sql = 'SELECT a.AR_Ref, a.AR_Design, a.AR_PrixVen, a.AR_PrixAch, a.AR_PrixTTC,
                       a.AR_Publie, a.AR_Sommeil, a.AR_SuiviStock, a.AR_Contremarque,
                       ta.TA_Taux AS TAUX_ART, ta.TA_TTaux AS TTAUX_ART,
                       tf.TA_Taux AS TAUX_FAM, tf.TA_TTaux AS TTAUX_FAM' . $priceCols . '
                FROM F_ARTICLE a
                LEFT JOIN F_ARTCOMPTA ac ON ac.AR_Ref = a.AR_Ref AND ac.ACP_Type = 0 AND ac.ACP_Champ = :cat1
                LEFT JOIN F_TAXE ta ON ta.TA_Code = ac.ACP_ComptaCPT_Taxe1
                LEFT JOIN F_FAMCOMPTA fc ON fc.FA_CodeFamille = a.FA_CodeFamille AND fc.FCP_Type = 0 AND fc.FCP_Champ = :cat2
                LEFT JOIN F_TAXE tf ON tf.TA_Code = fc.FCP_ComptaCPT_Taxe1' . $priceJoin . '
                WHERE 1 = 1';
        if ($this->excludedTypes !== []) {
            $sql .= ' AND a.AR_Type NOT IN (' . implode(',', array_map('intval', $this->excludedTypes)) . ')';
        }
        // Le filtre par référence est appliqué après coup (les énumérés de gamme ont leur propre référence)
        $sql .= ' ORDER BY a.AR_Ref';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        $articles = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $article = $this->mapArticle($row);
            if ($article->reference !== '') {
                $articles[Text::refKey($article->reference)] = $article;
            }
        }
        $stmt->closeCursor();

        if ($this->includeVariants) {
            $articles += $this->variantArticles($articles);
        }

        return $this->filterByReferences($articles, $references);
    }

    /** @param array<string, mixed> $row */
    private function mapArticle(array $row): SageArticle
    {
        $taxRate = null;
        if ($row['TAUX_ART'] !== null && (int) $row['TTAUX_ART'] === 0) {
            $taxRate = (float) $row['TAUX_ART'];
        } elseif ($row['TAUX_FAM'] !== null && (int) $row['TTAUX_FAM'] === 0) {
            $taxRate = (float) $row['TAUX_FAM'];
        }

        $price = (float) $row['AR_PRIXVEN'];
        $priceTtc = (int) $row['AR_PRIXTTC'] === 1;
        if ($this->priceCategory !== null && isset($row['PRIX_CAT']) && (float) $row['PRIX_CAT'] > 0) {
            $price = (float) $row['PRIX_CAT'];
            $priceTtc = (int) $row['TTC_CAT'] === 1;
        }

        return new SageArticle(
            reference: trim(Text::toUtf8((string) $row['AR_REF'], $this->encoding)),
            designation: Text::cleanLabel(Text::toUtf8((string) $row['AR_DESIGN'], $this->encoding)),
            salePrice: $price,
            salePriceIncludesTax: $priceTtc,
            purchasePrice: (float) $row['AR_PRIXACH'],
            taxRate: $taxRate,
            published: (int) $row['AR_PUBLIE'] === 1,
            asleep: (int) $row['AR_SOMMEIL'] === 1,
            stockManaged: (int) $row['AR_SUIVISTOCK'] !== 0,
            backToBack: (int) $row['AR_CONTREMARQUE'] === 1,
        );
    }

    /**
     * Énumérés de gamme (taille, couleur…) : chaque AE_Ref devient une « référence » qui hérite
     * du prix et de la TVA de l'article parent.
     * @param array<string, SageArticle> $parents
     * @return array<string, SageArticle>
     */
    private function variantArticles(array $parents): array
    {
        $out = [];
        $rows = $this->pdo->query(
            "SELECT AR_Ref, AE_Ref, AE_Sommeil FROM F_ARTENUMREF WHERE AE_Ref IS NOT NULL AND AE_Ref <> ''"
        );
        foreach ($rows as $row) {
            $parent = $parents[Text::refKey(Text::toUtf8((string) $row['AR_REF'], $this->encoding))] ?? null;
            $ref = trim(Text::toUtf8((string) $row['AE_REF'], $this->encoding));
            if ($parent === null || $ref === '') {
                continue;
            }
            $out[Text::refKey($ref)] = new SageArticle(
                reference: $ref,
                designation: $parent->designation,
                salePrice: $parent->salePrice,
                salePriceIncludesTax: $parent->salePriceIncludesTax,
                purchasePrice: $parent->purchasePrice,
                taxRate: $parent->taxRate,
                published: $parent->published,
                asleep: $parent->asleep || (int) $row['AE_SOMMEIL'] === 1,
                stockManaged: $parent->stockManaged,
                backToBack: $parent->backToBack,
            );
        }
        return $out;
    }

    /* ------------------------------------------------------------------ */
    /* Stocks                                                              */
    /* ------------------------------------------------------------------ */

    /**
     * Stock cumulé sur les dépôts configurés, indexé par Text::refKey(référence).
     * Un article sans ligne de stock dans ces dépôts est absent du tableau (= stock 0).
     * @param list<string> $references
     * @return array<string, SageStock>
     */
    public function stocks(array $references = []): array
    {
        $depots = implode(',', $this->depots);
        $stocks = [];

        $sql = 'SELECT s.AR_Ref AS REF, SUM(s.AS_QteSto) AS QSTO, SUM(s.AS_QteRes) AS QRES,
                       SUM(s.AS_QtePrepa) AS QPREP, SUM(s.AS_QteCom) AS QCOM
                FROM F_ARTSTOCK s
                WHERE s.DE_No IN (' . $depots . ')
                GROUP BY s.AR_Ref';
        foreach ($this->pdo->query($sql) as $row) {
            $stock = $this->mapStock($row);
            $stocks[Text::refKey($stock->reference)] = $stock;
        }

        if ($this->includeVariants) {
            $sql = 'SELECT e.AE_Ref AS REF, SUM(g.GS_QteSto) AS QSTO, SUM(g.GS_QteRes) AS QRES,
                           SUM(g.GS_QtePrepa) AS QPREP, SUM(g.GS_QteCom) AS QCOM
                    FROM F_ARTENUMREF e
                    INNER JOIN F_GAMSTOCK g ON g.AR_Ref = e.AR_Ref AND g.AG_No1 = e.AG_No1 AND g.AG_No2 = e.AG_No2
                    WHERE e.AE_Ref IS NOT NULL AND e.AE_Ref <> \'\' AND g.DE_No IN (' . $depots . ')
                    GROUP BY e.AE_Ref';
            foreach ($this->pdo->query($sql) as $row) {
                $stock = $this->mapStock($row);
                $stocks[Text::refKey($stock->reference)] = $stock;
            }
        }

        return $this->filterByReferences($stocks, $references);
    }

    /** @param array<string, mixed> $row */
    private function mapStock(array $row): SageStock
    {
        return new SageStock(
            reference: trim(Text::toUtf8((string) $row['REF'], $this->encoding)),
            onHand: (float) $row['QSTO'],
            reserved: (float) $row['QRES'],
            preparing: (float) $row['QPREP'],
            ordered: (float) $row['QCOM'],
        );
    }

    /* ------------------------------------------------------------------ */
    /* Divers                                                              */
    /* ------------------------------------------------------------------ */

    /** @return array<int, string> DE_No => intitulé */
    public function depots(): array
    {
        $out = [];
        foreach ($this->pdo->query('SELECT DE_No, DE_Intitule FROM F_DEPOT ORDER BY DE_No') as $row) {
            $out[(int) $row['DE_NO']] = trim(Text::toUtf8((string) $row['DE_INTITULE'], $this->encoding));
        }
        return $out;
    }

    /** @return array{total:int, published:int, asleep:int} */
    public function articleCounts(): array
    {
        $row = $this->pdo->query(
            'SELECT COUNT(*) AS TOTAL,
                    SUM(CASE WHEN AR_Publie = 1 THEN 1 ELSE 0 END) AS PUB,
                    SUM(CASE WHEN AR_Sommeil = 1 THEN 1 ELSE 0 END) AS SOMMEIL
             FROM F_ARTICLE'
        )->fetch(PDO::FETCH_ASSOC);
        return ['total' => (int) $row['TOTAL'], 'published' => (int) $row['PUB'], 'asleep' => (int) $row['SOMMEIL']];
    }

    /** @return array<string, float> code taxe => taux (%), pour la commande check */
    public function taxRates(): array
    {
        $out = [];
        foreach ($this->pdo->query('SELECT TA_Code, TA_Intitule, TA_Taux, TA_TTaux FROM F_TAXE ORDER BY TA_Code') as $row) {
            if ((int) $row['TA_TTAUX'] === 0) {
                $label = trim(Text::toUtf8((string) $row['TA_CODE'], $this->encoding)) . ' - '
                    . trim(Text::toUtf8((string) $row['TA_INTITULE'], $this->encoding));
                $out[$label] = (float) $row['TA_TAUX'];
            }
        }
        return $out;
    }

    /** Catégorie comptable utilisée pour la TVA : celle du site marchand (P_COMMUNICATION), 1 par défaut. */
    public function comptaCategory(): int
    {
        if ($this->comptaCategory === null) {
            $value = false;
            try {
                $value = $this->pdo->query('SELECT N_CatCompta FROM P_COMMUNICATION')->fetchColumn();
            } catch (\PDOException) {
                // table absente : catégorie 1
            }
            $this->comptaCategory = ($value === false || $value === null || (int) $value === 0) ? 1 : (int) $value;
        }
        return $this->comptaCategory;
    }

    /**
     * @template T
     * @param array<string, T> $items
     * @param list<string>     $references
     * @return array<string, T>
     */
    private function filterByReferences(array $items, array $references): array
    {
        if ($references === []) {
            return $items;
        }
        $keys = array_flip(array_map([Text::class, 'refKey'], $references));
        return array_intersect_key($items, $keys);
    }
}
