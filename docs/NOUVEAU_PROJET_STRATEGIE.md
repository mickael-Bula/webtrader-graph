# Base de spécification — Nouveau projet de trading « Achats sur repli »

> **Analyse initiale de l'ancien projet, `webtrader_assetmapper`** : les chemins de code cités sont les siens. En cas d'écart,
> `STRATEGIE.md`, `PLAN_MIGRATION.md` et `ENTITES_NOUVEAU_PROJET.md` font foi.
>
> Document de référence pour démarrer un nouveau projet appliquant la stratégie décrite dans `STRATEGIE.md`.
> Il formalise les règles métier, propose une architecture, décrit l'intégration des cotations Yahoo Finance
> **dans le schéma principal** et évalue la réutilisabilité du code existant (`src/Service/Strategy/` et classes associées).
>
> Sources analysées : `STRATEGIE.md`, `src/Service/Strategy/*`, `src/Service/PositionManager.php`,
> `src/Service/StrategyManager.php`, `src/Service/PortfolioService.php`, `src/Entity/*`,
> `src/Repository/MarketData/*`, `src/EventSubscriber/MarketSyncSubscriber.php`.

---

## 1. Résumé de la stratégie

Stratégie d'**accumulation sur repli** (grille descendante) appliquée à un ETF levier x2 (LVC) suivant le CAC 40 :

1. On mémorise un **plus haut local** (*upper range*) du CAC.
2. Une **limite d'achat** (*buy limit*) est placée à `3 × palier` sous ce plus haut (palier par défaut 2 % ⇒ −6 %).
3. Quand la limite est touchée, un **cycle d'achat** démarre : 3 lignes espacées d'un palier (−6 %, −8 %, −10 % du plus haut).
4. Le prix de la 1ʳᵉ ligne devient le **nouveau plus haut** ; une nouvelle limite est fixée `3 × palier` plus bas, etc.
5. Si le marché monte au-dessus de l'*upper range* sans déclencher d'achat, la grille en attente **suit** le marché (*trailing*).
6. Chaque ligne a un **objectif de revente** (+10 % × levier sur le prix d'achat du véhicule), exécuté selon une **phase** déterminée par
   l'exposition du portefeuille (4 phases, voir § 4).

---

## 2. Glossaire et modèle de domaine

| Terme (spec) | Concept du domaine | Entité actuelle | Remarque |
|---|---|---|---|
| Plus haut local / upper range | Borne haute encadrant le dernier cours | `User::upperRange` | À sortir de `User` → `StrategyState` / `Portfolio` |
| Buy limit | Seuil de déclenchement du cycle suivant | `User::buyLimit` | idem |
| Entrypoint | Référence d'un cycle (= buy limit de la ligne 1) | `Entrypoint` | Statut WAITING / RUNNING / CLOSED, flag `isActive` |
| Position (spec) = cycle de 3 lignes | **Cycle** / Trade | `Entrypoint` + ses `Position` | ⚠ Le code appelle *Position* ce que la spec appelle *ligne* |
| Ligne | Ordre unitaire (rang 1, 2 ou 3) | `Position` | `rank`, `buyPrice` (CAC), `lvcBuyPrice`, `targetPrice`, `lvcTargetPrice`, `quantity`… |
| Trade | Ensemble des lignes liées à un plus haut | `Entrypoint` | Clôturé à la vente de sa dernière ligne |
| Ligne CORE | Ligne conservée long terme, jamais revendue sauf phase 4 | `Position::isCore = true` | |
| Palier (spread) | Écart entre deux lignes : 1, 2 ou 3 % | `User::spread` | |
| Taille de ligne | Montant € par ligne (≥ 1 LVC, ~1/10 du PF conseillé) | `User::positionSize` | La spec mentionne aussi « 750 € » : c'est une valeur d'exemple |
| Exposition | `(equity − cash) / equity` | `PortfolioService::calculateCurrentSnapshot()` | |

**Recommandation de nommage pour le nouveau projet** (lever l'ambiguïté spec/code) :
`Cycle` (ex-Entrypoint), `Order`/`Line` (ex-Position), `StrategySettings` (spread, positionSize, capital), `MarketState` (upperRange, buyLimit).

### Cycle de vie d'une ligne

```
WAITING ──(low du jour ≤ buyPrice)──► RUNNING ──(high LVC ≥ lvcTargetPrice ET phase ≥ 2)──► CLOSED
   │                                     │
   └─(nouveau cycle / reset config)──► supprimée        └─(phase 2 : reliquat)──► nouvelle ligne CORE RUNNING
```

> ⚠ Spec §« Définition d'une position » : `isSold : sa buyTarget a été touchée` → il faut lire **sellTarget**.

---

## 3. Règles de calcul (formules)

Notations : `s` = palier (0,01 / 0,02 / 0,03), `H` = plus haut CAC, `Hl` = plus haut LVC, `r` = rang (1..3), levier `L = 2`.

| Grandeur | Formule | Exemple (s = 2 %, H = 8 000) | Code actuel |
|---|---|---|---|
| Gap stratégique | `g = 3·s` | 6 % | `StrategyManager::getGapStrategy()` |
| Buy limit | `H·(1 − g)` | 7 520 | `calculateBuyLimit()` |
| Upper range depuis un entrypoint | `E·(1 + g)` | — | `calculateUpperRange()` |
| Prix d'achat CAC ligne r (trailing) | `H·(1 − g − (r−1)·s)` | 7 520 / 7 360 / 7 200 | `calculateCacTargetForPosition()` |
| Prix d'achat LVC ligne r (trailing) | `Hl·(1 − L·(g + (r−1)·s))` | −12 % / −16 % / −20 % | `calculateLvcTargetForPosition()` |
| Objectif de vente CAC | `buyPrice · 1,10` | | `PositionManager` (en dur) |
| Objectif de vente LVC | `lvcBuyPrice · (1 + L·0,10)` = `·1,20` | | `PositionManager` (en dur) |
| Quantité d'une ligne | `round(positionSize / prix LVC)` | | ⚠ voir anomalie A1 |
| PRU fiscal global | `Σ(qty·lvcBuyPrice) / Σ qty` (lignes RUNNING, CORE incluses) | | `PositionManager::calculateGlobalPru()` |
| Equity | `capital + PV latentes` | | `PortfolioService` |
| Exposition % | `(equity − cash) / equity · 100` | | `PortfolioService` |

**Seuils paramétrables à externaliser** (aujourd'hui codés en dur) : palier (2 %), nombre de lignes par cycle (3),
objectif de vente (+10 %), levier (2), bornes de phases (25 / 50 / 75 %), cible de ratio CORE (25 %), cible de
réduction phase 4 (74,9 %), validité des ordres manuels (3 mois).

---

## 4. Phases de revente

L'exposition est calculée une fois par jour de cotation, **avant** les ventes.

| Phase | Exposition | Règle | Classe actuelle |
|---|---|---|---|
| 1 | `< 25 %` | Aucune vente (constitution du CORE) | *(court-circuit dans `processDailySales`)* + test `PhaseOneSellingStrategyTest` |
| 2 | `25 % ≤ e < 50 %` | Vendre `round(qty · lvcBuy / lvcSell)` LVC (≈ capital engagé) ; le reliquat (≥ 1 LVC) devient une **ligne CORE** au prix d'achat historique. Si reliquat < 1, clôture totale | `PhaseTwoSellingStrategy` |
| 3 | `50 % ≤ e < 75 %` | Vente intégrale de la ligne | `PhaseThreeSellingStrategy` |
| 4 | `e ≥ 75 %` | Vente intégrale de la ligne + vente de lignes CORE (de la plus ancienne à la plus récente par date d'achat, décidé le 11/12/2026 ; LIFO dans l'ancienne application) pour ramener l'exposition sous 75 % | `PhaseFourSellingStrategy` |

Exemple phase 2 : 10 LVC achetés à 20 €, objectif 24 € ⇒ vente de `round(200/24) = 8` LVC, 2 LVC deviennent CORE.

La plus-value fiscale est calculée avec le **PRU global** (règle du PRU unique d'un compte-titres/PEA), et non avec le prix d'achat de la ligne.

---

## 5. Algorithme de traitement journalier

> Cette section décrit l'**ancien** moteur. Dans webtrader-graph, les achats se déclenchent sur le cours du véhicule, avec des
> limites fixées à la clôture précédente : voir `docs/STRATEGIE.md` et le § 8.5 de `docs/ENTITES_NOUVEAU_PROJET.md`.

Pour chaque cotation journalière non encore traitée (ordre chronologique, rattrapage des jours manqués) :

```
pour chaque jour J (CAC open/high/low/close + LVC high/close) :
    1. valoriser les lignes RUNNING au close LVC de J
    2. TRAILING   si high_CAC(J) > upperRange :
                     upperRange ← high_CAC(J) ; buyLimit ← upperRange·(1−g)
                     recalculer les 3 lignes WAITING de l'entrypoint en attente (prix CAC/LVC + objectifs)
    3. VENTES     exposition ← snapshot(J)
                  si exposition ≥ 25 % : pour chaque ligne de trading RUNNING (LIFO)
                     si high_LVC(J) ≥ lvcTargetPrice : appliquer la stratégie de la phase
    4. ACHATS     pour chaque ligne WAITING (prix décroissant) :
                     si low_CAC(J) ≤ buyPrice : ligne → RUNNING
                        si rang 1 : entrypoint → RUNNING ; supprimer les WAITING des autres cycles ;
                                    créer l'entrypoint suivant à buyPrice·(1−g) et ses 3 lignes ;
                                    upperRange ← entrypoint courant ; recommencer l'étape 4 pour J
    5. mémoriser J comme dernier jour traité
```

Le moteur est **déterministe** et rejouable : c'est la base d'un backtest. Dans le nouveau projet, il doit être
déclenché par une **commande / un worker planifié** (après import des cotations) et non par un `kernel.request`
comme `MarketSyncSubscriber` (latence sur requête HTTP, erreurs masquées en flash message, calcul par utilisateur connecté uniquement).

> Biais connu d'une simulation en données journalières : on ne connaît pas l'ordre intra-day high/low. L'ordre
> « ventes puis achats » est une convention à documenter (et à rendre paramétrable pour le backtest).

---

## 6. Écarts et anomalies relevés (à trancher avant le nouveau projet)

### Anomalies de code

| # | Constat | Emplacement | Impact |
|---|---|---|---|
| A1 | La quantité est calculée avec le **prix CAC** : `positionSize / cacTarget` (750 / 7 520 ⇒ 0 LVC) | `StrategyManager::calculatePositionQuantity()` | Lignes à quantité nulle ou fausse ; il faut diviser par le **prix LVC** |
| A2 | En phase 4, la quantité CORE à vendre vient de `Position::adjustedTargetSellQuantity`, propriété **non persistée** renseignée uniquement par `HomeController` (affichage). Le moteur, lancé par `MarketSyncSubscriber` **avant** le contrôleur, lit `null` ⇒ repli sur `quantity` ⇒ **aucune ligne CORE n'est jamais vendue** | `PhaseFourSellingStrategy`, `Position`, `HomeController:116` | La phase 4 se comporte comme la phase 3 |
| A3 | Calcul phase 4 : `qtyCore = ceil(excès / prix)` couvre déjà **tout** l'excès, puis on vend en plus la ligne de trading ⇒ sur-liquidation. Correct : `max(0, ceil(excès/prix) − qtyTrading)` | `PortfolioService::calculateCoreQuantityToReduceExposure()` + `HomeController` | Exposition ramenée trop bas |
| A4 | Les plus-values réalisées ne sont jamais ajoutées au capital : `equity = totalPortfolio + PV latentes`. Après une vente gagnante, l'equity **baisse** | `PortfolioService::calculateCurrentSnapshot()` | Exposition et phases faussées dans la durée |
| A5 | Incohérence des grilles : à la création, les lignes sont à `E·(1 − (r−1)·s)` (7 520 / 7 369,6 / 7 218,4) ; après trailing, à `H·(1 − g − (r−1)·s)` (7 520 / 7 360 / 7 200) | `calculateInitialCacTargetForPosition()` vs `calculateCacTargetForPosition()` | Une seule formule à retenir |
| A6 | Phase 2 laisse `quantity = qtyVendue` sur la ligne CLOSED, alors que les phases 3/4 mettent `quantity = 0` | `PhaseTwoSellingStrategy` | Incohérence des agrégats sur les lignes clôturées |
| A7 | La ligne CORE créée en phase 2 a `createdAt = now()` au lieu de la date de la cotation | `PositionManager::createCorePositionFromTrading()` | Historique faux en rattrapage/backtest |
| A8 | Si exposition ≥ 25 % et `hasGain = false`, aucune stratégie ne supporte ⇒ `LogicException`, qui interrompt tout le traitement | `PositionManager::executeStrategySell()` | Prévoir une stratégie « pas de vente » ou ignorer la ligne |
| A9 | Dépendance circulaire `PositionManager` → stratégies → `PhaseTwoSellingStrategy` → `PositionManager` (résolue par l'itérateur paresseux Symfony) | `PhaseTwoSellingStrategy` | Extraire une `PositionFactory` |
| A10 | L'exposition n'est pas recalculée après chaque vente d'une même journée | `processDailySales()` | Changement de phase intra-journée ignoré (choix à documenter) |

### Écarts spec ↔ code

| # | Spec | Code | Décision à prendre |
|---|---|---|---|
| S1 | Cible sur le véhicule : prix d'achat **réel** × (1 + 10 % × levier), fixée à l'achat (la spec la plaçait initialement sur le sous-jacent) | Vente déclenchée par `high LVC ≥ lvcBuy·1,20`, `lvcBuy` étant un prix **estimé** | **Tranché** : calculer la cible à partir du prix d'achat réel et du levier de l'instrument |
| S2 | « Lorsque la SellTarget d'une position est touchée, les positions isWaiting du même cycle sont supprimées » | Non implémenté (nettoyage uniquement au déclenchement d'un rang 1) | Implémenter ou retirer de la spec |
| S3 | Phase 3 : « la revente concerne la quantité de LVC achetés » | Vente intégrale | Cohérent, à reformuler |
| S4 | « Ligne = 750 € » | `positionSize` configurable | Valeur par défaut seulement |
| S5 | Seul l'entrypoint du workflow est *actif* ; les saisies manuelles le sont via une case à cocher | `Entrypoint::isActive` + `updatePreviousEntrypoints()` ; TODO dans `deleteFormerWaitingPositions()` | Unifier statut + `isActive` |

---

## 7. Architecture proposée

Symfony 7.4 / PHP ≥ 8.2 / Doctrine ORM 3 / PostgreSQL (identique à l'existant, ce qui facilite la reprise du code).

```
src/
├── Domain/                      ← PHP pur, aucune dépendance Doctrine/Symfony, 100 % testable unitairement
│   ├── Model/                   Quote (OHLC), GridSettings, PhaseThresholds, Money/Price (VO)
│   ├── Grid/GridCalculator      ← ex-StrategyManager (formules § 3)
│   ├── Phase/Phase (enum), PhaseResolver (exposition → phase)
│   ├── Sale/SalesStrategyInterface, PhaseOne…FourSellingStrategy  → retournent un SaleDecision
│   ├── Portfolio/ExposureCalculator, PruCalculator
│   └── Engine/DailyStrategyEngine (algorithme § 5, travaille sur des objets du domaine)
├── Application/
│   ├── ProcessMarketDayHandler  (charge l'état, applique l'engine, persiste, journalise)
│   └── ImportQuotesHandler
├── Infrastructure/
│   ├── Doctrine/Entity          Cycle, Line, Portfolio, LogEntry, PortfolioSnapshot, Quote
│   ├── Doctrine/Repository
│   ├── MarketData/YahooFinanceClient (HttpClient)
│   └── Console/ app:quotes:import, app:strategy:run, app:backtest
└── UI/ (Controllers, Twig Components, Forms)
```

### Contrat des stratégies de vente (proposé)

Les stratégies actuelles **mutent** directement les entités et **journalisent** elles-mêmes. Pour le nouveau projet,
les rendre pures : elles reçoivent un contexte et renvoient une décision, appliquée ensuite par la couche Application.

```php
interface SalesStrategyInterface
{
    public function supports(SaleContext $ctx): bool;
    public function decide(SaleContext $ctx): SaleDecision;
}

final readonly class SaleContext
{
    public function __construct(
        public float $exposurePercent,
        public LineSnapshot $line,            // qty, lvcBuyPrice, lvcSellPrice, isCore
        public float $globalPru,
        public float $equity,
        public float $exposureValue,
        /** @var list<LineSnapshot> */ public array $coreLinesLifo,
        public \DateTimeImmutable $date,
    ) {}
}

final readonly class SaleDecision
{
    public function __construct(
        public int $tradingQtySold,
        public int $coreQtyToCreate,          // phase 2
        /** @var array<int,int> lineId => qty */ public array $coreQtySold, // phase 4
        public float $realizedPnl,
        public string $logMessage,
    ) {}
}
```

Avantages : testables sans base ni mocks Doctrine, réutilisables pour le backtest, suppression de la dépendance
circulaire (A9) et de la propriété transitoire `adjustedTargetSellQuantity` (A2) — la quantité CORE à vendre est
calculée **dans** la stratégie phase 4 à partir du contexte (corrige A3).

---

## 8. Cotations Yahoo Finance intégrées au schéma principal

### Situation actuelle

- Les tables `cac_daily` et `lvc_daily` résident dans un **schéma séparé `market_data`**, alimenté hors de l'application.
- Doctrine les ignore (`schema_filter: '~^(?!market_data)~'` dans `config/packages/doctrine.yaml`) ;
  `CacDaily`/`LvcDaily` sont des `MappedSuperclass` et `CacDailyRepository` mélange SQL natif (`market_data.cac_daily`) et DQL.
- La jointure CAC/LVC se fait sur la date (`LEFT JOIN … ON l.date = c.date`), et le dernier jour traité est mémorisé par **ID** (`User::lastCacUpdatedId`).

### Cible

Une seule entité générique, gérée par les migrations Doctrine :

```php
#[ORM\Entity(repositoryClass: QuoteRepository::class)]
#[ORM\Table(name: 'quote')]
#[ORM\UniqueConstraint(columns: ['instrument_id', 'trading_date'])]
class Quote
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column] private ?int $id = null;
    #[ORM\ManyToOne] #[ORM\JoinColumn(nullable: false)] private Instrument $instrument; // ^FCHI, LVC.PA…
    #[ORM\Column(type: 'date_immutable')] private \DateTimeImmutable $tradingDate;
    #[ORM\Column(type: 'decimal', precision: 12, scale: 4)] private string $open;
    #[ORM\Column(type: 'decimal', precision: 12, scale: 4)] private string $high;
    #[ORM\Column(type: 'decimal', precision: 12, scale: 4)] private string $low;
    #[ORM\Column(type: 'decimal', precision: 12, scale: 4)] private string $close;
    #[ORM\Column(type: 'bigint', nullable: true)] private ?string $volume = null;
}
```

- `Instrument` (symbole Yahoo, libellé, rôle `UNDERLYING` / `VEHICLE`, levier) ouvre la voie au multi-véhicules
  décrit dans la spec (§ « Utilisation de plusieurs véhicules »).
- Type **`date`** et non `datetime` (évite les décalages de fuseau sur la jointure CAC/LVC).
- Le curseur de traitement devient une **date** (`lastProcessedDate`) et non un ID : robuste aux réimports.
- Supprimer le `schema_filter` et le SQL natif ; le DTO `CacDailyDto` (CAC + high/close LVC) reste pertinent
  comme projection DQL `NEW …` d'une jointure `quote` × `quote` sur `trading_date`.

### Import

Commande `app:quotes:import [--symbol=^FCHI] [--from=YYYY-MM-DD]`, planifiée après la clôture (Symfony Scheduler
ou cron, ex. 18 h 30 Europe/Paris en semaine), puis enchaînement de `app:strategy:run`.

- Endpoint : `GET https://query1.finance.yahoo.com/v8/finance/chart/{symbol}?interval=1d&period1=…&period2=…`
  (API non officielle : prévoir `User-Agent`, retries avec backoff, tolérance aux changements de format).
- Symboles : `^FCHI` (CAC 40), `LVC.PA` (Amundi CAC 40 Daily x2 Leveraged).
- *Upsert* sur `(instrument, trading_date)` ; ignorer les bougies incomplètes du jour en cours et les valeurs `null` (jours fériés).
- Contrôle de cohérence : alerter si une date existe pour le CAC mais pas pour le LVC (sinon le jour est exclu par la jointure).
- Isoler l'appel derrière une interface `MarketDataProviderInterface` pour pouvoir changer de fournisseur et injecter des fixtures en test
  (les jeux `tests/Fixtures/data/cac_daily.json` / `lvc_daily.json` et `database/market_data.sql` peuvent servir de jeu initial).

---

## 9. Réutilisabilité du code existant

Légende : ✅ réutilisable tel quel · 🔧 réutilisable après adaptation · ♻️ logique à reprendre, code à réécrire · ❌ à abandonner

### `src/Service/Strategy/`

| Classe | Verdict | Justification |
|---|---|---|
| `SalesStrategyInterface` | 🔧 | Le **pattern Strategy** (`supports()` + exécution, collecte par tag `app.sales_strategy` via `_instanceof` + `!tagged_iterator`) est sain et se reprend directement. Signature à changer : dépend de `User`, `Position` (entités) et `CacDailyDto` (jamais utilisé dans les implémentations) ⇒ passer à `SaleContext` → `SaleDecision` (§ 7). |
| `PhaseThreeSellingStrategy` | ✅/🔧 | Logique la plus simple et correcte. Réutilisable presque telle quelle ; ne dépend que de `LogManager`. Adapter à la nouvelle signature. |
| `PhaseTwoSellingStrategy` | 🔧 | Règle métier correcte (arrondi au LVC entier, garde-fou `min`, repli si reliquat < 1). À corriger : A6, A7, A9 (remplacer `PositionManager` par une `PositionFactory`), ne plus faire de `persist` dans la stratégie. |
| `PhaseFourSellingStrategy` | ♻️ | Structure réutilisable (LIFO sur CORE, clôture des lignes vidées, PnL au PRU global), mais la règle est actuellement **inopérante** (A2) et **surdimensionnée** (A3). Le calcul de la quantité CORE doit être internalisé dans la stratégie. |
| *(PhaseOne)* | 🔧 | Il existe un test mais pas de classe : créer une `PhaseOneSellingStrategy` « no-op » rend le résolveur exhaustif et supprime le `if ($exposure < 25.0)` dupliqué dans `PositionManager` (et l'exception A8). |

Tests associés (`tests/Unit/Service/Strategy/*Test.php`) : 🔧 à porter comme spécification exécutable ; ils
deviendront plus simples une fois les stratégies pures (plus de mocks `EntityManager`/`LogManager`).

### Classes complémentaires à reprendre

| Classe | Verdict | Ce qu'on garde / ce qu'on change |
|---|---|---|
| `StrategyManager` | 🔧 → `Domain\Grid\GridCalculator` | Cœur des formules (§ 3), quasi sans dépendance : **à reprendre en priorité**. Corriger A1 et A5 ; remplacer `User`/`Entrypoint` par un `GridSettings` (spread, levier, nb de lignes) ; retourner des `float`/VO et laisser le formatage `number_format` à la persistance ; `calculateBuyLimitGap()` est de la présentation (→ Twig). |
| `PositionManager` | ♻️ → `DailyStrategyEngine` + handlers | L'algorithme (`checkAndUpdatePositions` → `processSingleDay` → trailing / ventes / achats récursifs sur rang 1) est **la meilleure description exécutable** de la stratégie et doit servir de modèle. Mais la classe fait tout (calculs, persistance, logs, formulaire, nettoyage) : à découper. `calculateGlobalPru()`, `shouldNewPositionBeCore()`, `createCorePositionFromTrading()`, `getLogMetadata()` sont réutilisables après extraction. `createPositionFromForm()` et `deleteFormerWaitingPositions()` → couche Application. |
| `PortfolioService` | 🔧 (scindé) | `calculateCurrentSnapshot()`, `getEngagedCapital()`, `getCoreStats()`, `calculateCoreQuantityToReduceExposure()` → `Domain\Portfolio` (corriger A3, A4). Les méthodes couleur/label/description de phase → enum `Phase` (`label()`, `color()`, `description()`). Les graphiques Chart.js → couche UI. |
| `Dto\MarketData\CacDailyDto` | ✅ | Projection immuable CAC + LVC adaptée au moteur. Renommer éventuellement en `MarketDay`. |
| `Dto\MarketData\CacLvcQuoteDto`, `LvcDailyDto` | ✅ | Projections d'affichage. |
| `Repository\MarketData\*RepositoryInterface` | 🔧 | Les **interfaces** sont la bonne abstraction et se gardent ; les implémentations (SQL natif sur `market_data.*`) sont à réécrire en DQL sur `quote`. |
| `Entity\CacDaily`, `LvcDaily` | ❌ | Remplacées par `Instrument` + `Quote` (§ 8). |
| `Entity\Position`, `Entrypoint` | 🔧 | Champs pertinents à conserver. Retirer `adjustedTargetSellQuantity` (transitoire), rendre `isCore` non nullable, ajouter `closedAt`, `sellPrice`, `realizedPnl` (traçabilité fiscale). |
| `Entity\User` | 🔧 | Sortir `upperRange`, `buyLimit`, `lastCacUpdatedId`, `spread`, `positionSize`, `totalPortfolio` vers une entité `Portfolio` (1 utilisateur → n portefeuilles / véhicules). |
| `Enum\PositionStatus`, `LogAction`, `LogContext`, `LogOrigin` | ✅ | Réutilisables tels quels. |
| `Service\LogManager`, `Entity\LogEntry` | ✅ | Journal métier des opérations ; à appeler depuis la couche Application plutôt que depuis le domaine. |
| `Entity\PortfolioSnapshot`, `Command\PortfolioSnapshotCommand` | ✅/🔧 | Le snapshot contient déjà `realizedPnl` : l'alimenter réellement (A4). |
| `EventSubscriber\MarketSyncSubscriber` | ❌ | Remplacé par la commande planifiée `app:strategy:run` (§ 5). |
| `Twig\Components\*`, `Form\*`, `Controller\*` | 🔧 | Réutilisables pour l'UI ; `HomeController` ne doit plus calculer de logique de vente (A2). |
| `DataFixtures\*`, `tests/Fixtures/data/*.json` | 🔧 | Jeu de cotations réel utile pour les tests de non-régression du moteur et le backtest. |

### Bilan

- **Réutilisable directement** : les DTO de marché, les enums, `LogManager`, l'interface et le mécanisme de tag
  des stratégies, `PhaseThreeSellingStrategy`.
- **À reprendre en priorité après correction** : `StrategyManager` (formules) et la logique de `PositionManager`
  (algorithme journalier) — ensemble, ils constituent le vrai moteur ; les classes `Strategy/` seules n'en sont qu'une partie (l'étape « ventes »).
- **À réécrire** : l'accès aux cotations (schéma intégré + import Yahoo), la phase 4, le déclenchement du moteur.

---

## 10. Plan de démarrage suggéré

1. Trancher les points S1–S5 et A5 (formule de grille), mettre à jour `STRATEGIE.md`.
2. Créer le domaine pur : `GridCalculator`, `PhaseResolver`, 4 stratégies, `ExposureCalculator`, `PruCalculator` + tests unitaires (reprendre les cas des tests existants).
3. Écrire `DailyStrategyEngine` et un test de scénario sur les fixtures JSON (résultat attendu figé = *golden master*).
4. Entités `Instrument`/`Quote`, migration, `YahooFinanceClient`, commande d'import.
5. Couche Application (persistance, logs) + commande `app:strategy:run` planifiée.
6. UI (reprise des Twig Components), puis commande `app:backtest` réutilisant le moteur.
