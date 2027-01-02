# Cotations Yahoo Finance

Constats faits le 7 décembre 2026 sur le CAC (`^FCHI`), le LVC (`LVC.PA`) et le LQQ (`LQQ.PA`), et règles à respecter dans
l'import. **L'API de Yahoo n'est pas officielle : elle peut changer sans préavis.**

## En bref

| Action | Commande |
|---|---|
| Créer les instruments CAC, LVC, DAX, or, Brent et EUR/USD | `php bin/console app:instruments:init` |
| Enregistrer les jours fériés de Paris et de Francfort, de 2015 à l'année prochaine | `php bin/console app:calendar:init` |
| Importer les nouveaux cours de tous les instruments actifs | `php bin/console app:quotes:import` |
| Importer un seul instrument | `php bin/console app:quotes:import LVC.PA` |
| Réimporter depuis une date | `php bin/console app:quotes:import --from=2026-01-01` |
| Importer les cours antérieurs à 2015 | voir [Historique antérieur à 2015](#historique-antérieur-à-2015) |
| Lister les séances manquantes | `php bin/console app:quotes:gaps` |
| Écarter une séance qu'aucune source ne fournira | `php bin/console app:quotes:gaps ^FCHI --ignore=2015-12-31 --note="motif"` |
| Interroger Yahoo à la main (cours du CAC sur 5 jours) | `curl -A "Mozilla/5.0" "https://query1.finance.yahoo.com/v8/finance/chart/%5EFCHI?interval=1d&range=5d"` |

Les commandes `app:…` écrivent dans la base de développement et peuvent être relancées sans risque. Créer les instruments avant le premier import.

## Utilisation

Remplir la base la première fois :

```bash
php bin/console app:instruments:init
php bin/console app:calendar:init
php bin/console app:quotes:import
```

Ensuite, importer les nouveaux cours :

```bash
php bin/console app:quotes:import                     # tous les instruments actifs
php bin/console app:quotes:import LVC.PA              # un seul instrument
php bin/console app:quotes:import --from=2026-01-01   # depuis une date
```

Si l'import d'un instrument échoue, les suivants sont quand même traités.

## Appeler l'API

```
GET https://query1.finance.yahoo.com/v8/finance/chart/{symbole}?interval=1d&period1={début}&period2={fin}&events=split
```

- **Symbole :** à encoder dans l'URL (`^FCHI` devient `%5EFCHI`).
- **`period1` et `period2` :** horodatages Unix, en secondes.
- **`User-Agent` :** envoyer celui d'un navigateur. La requête faite sans lui a été refusée (erreur 429).

## Lire la réponse

Les données sont dans `chart.result[0]` :

| Champ | Contenu |
|---|---|
| `timestamp` | Une date par séance : l'heure d'ouverture, en temps Unix |
| `indicators.quote[0]` | Listes `open`, `high`, `low`, `close` et `volume`, dans le même ordre que `timestamp` |
| `indicators.adjclose[0].adjclose` | Clôtures ajustées |
| `meta.exchangeTimezoneName` | Fuseau de la place, à utiliser pour convertir `timestamp` en date de séance |
| `meta.currentTradingPeriod.regular.end` | Heure de clôture de la séance, en temps Unix |
| `events.splits` | Splits de la période, absent s'il n'y en a pas |

## Constats et règles d'import

| Constat | Règle |
|---|---|
| La séance du jour est renvoyée, même en cours. Le CAC est encore mis à jour à 18 h 05, alors que Yahoo annonce la clôture à 17 h 30 | L'ignorer jusqu'à une heure après la clôture annoncée (18 h 30) |
| Une période sans séance (week-end) donne une réponse sans `timestamp` | Ne pas la traiter comme une erreur |
| Le 25/12/2019, jour férié, le CAC a des cours vides, et le LVC un cours fixe sans volume | Écarter les cours vides, et ne garder que les jours cotés à la fois pour le sous-jacent et le véhicule |
| Les cours sont imprécis (`42.27000045776367`) | Arrondir à 4 décimales, comme en base |
| Après le split 200:1 du LQQ (09/07/2026), les anciens cours sont déjà ajustés par Yahoo | Réimporter tout l'historique en cas de split : les cours déjà en base ne sont plus à la même échelle |
| Le volume du CAC vaut 0 le jour même | Ne pas s'appuyer dessus |
| Pour une séance sans échange ou dont il n'a pas les cours, Yahoo publie parfois un cours fixe (ouverture = haut = bas = clôture) sans volume : une valeur indicative, pas un prix négociable | Écarter la séance et la signaler (`partial`). Un volume inconnu ne suffit pas à l'écarter |

Un split du véhicule fausserait aussi les lignes en cours (quantité, prix d'achat, cible) : elles seraient à corriger.

**Qualité de l'historique :** depuis le 2 janvier 2015, 3 055 séances par instrument, sans doublon ni cours incohérent.
Aucun split du LVC sur cette période. Mais trois séances du LVC ont un cours fixe sans volume (voir ci-dessous).

### Or, Brent et EUR/USD

Constats du 1er janvier 2027 sur `GC=F`, `BZ=F` et `EURUSD=X`, cotés en dollars.

| Constat | Règle |
|---|---|
| La séance de l'or et du Brent se termine à 5 h 59, heure de Paris, celle de l'EUR/USD à 0 h 59 | Import à 7 h 15, du mardi au samedi : celui du soir s'arrête à la veille |
| L'or et le Brent sont des contrats à terme : Yahoo enchaîne les échéances sans ajuster les cours | Un saut peut venir d'un changement d'échéance, et non du marché |
| Certains cours de l'or et du Brent sont fixes (83 et 39 séances depuis 2015) | Gardés s'ils ont un volume, écartés sinon, comme pour les autres instruments |
| 79 séances de l'EUR/USD depuis 2015 ont une ouverture ou une clôture hors de la fourchette du jour | Séances écartées : une conversion utilise le dernier taux connu |
| Le WTI (`CL=F`) est passé sous zéro en avril 2020 | Suivre le Brent |

Ils n'ont pas de place de cotation, donc pas de calendrier : leurs séances manquantes ne sont pas cherchées.

Ce sont des cours de suivi : aucune stratégie ne s'y applique.

**Affichage en euros.** Sur le dashboard, le choix $ / € convertit l'or et le Brent (`assets/dashboard/currency.js`) :

- **Taux** : clôture de l'EUR/USD de la même séance ou, si elle manque, la dernière connue. Jamais un taux postérieur.
- **Plus haut et plus bas approchés** : le taux a varié pendant la séance.
- **Indicateurs recalculés** sur les cours convertis : le RSI en euros diffère de celui en dollars.
- **Tracés masqués** : ils sont enregistrés en dollars, et un support horizontal en dollars ne l'est plus en euros.

### Historique antérieur à 2015

L'import par défaut commence en 2015. Pour l'analyse de long terme (vue mensuelle du dashboard), ces commandes, à lancer une
seule fois par base, ajoutent les cours plus anciens. Le graphique s'ouvre sur les 15 dernières années ; dézoomer ou le faire
glisser pour voir le reste :

```bash
php bin/console app:quotes:import '^FCHI' --from=1990-03-01
php bin/console app:quotes:import '^GDAXI' --from=1993-12-01
php bin/console app:quotes:import 'EURUSD=X' --from=2003-12-01
php bin/console app:quotes:import 'BZ=F' --from=2007-07-30
php bin/console app:quotes:import 'GC=F' --from=2000-08-30
```

Constats du 2 janvier 2027 :

- **DAX** : avant décembre 1993, Yahoo ne donne que des cours fixes sans volume, écartés à l'import.
- **Or** : de 2000 à 2008, environ 20 à 45 % des séances de chaque année sont écartées (cours incohérents, ou fixes sans volume). Les plus hauts et plus bas mensuels de cette période sont approximatifs.
- **Affichage en euros** : il commence en décembre 2003, avec l'EUR/USD.
- **LVC** : à laisser à 2015. Après un split, l'import ne reprend les cours que depuis la date du premier cours de l'instrument (`first_quote_date`, 2015) : les plus anciens resteraient à la mauvaise échelle.
- **Séances manquantes** : elles ne sont pas cherchées avant `first_quote_date`.
- **Stratégie et simulations** : ces cours n'entrent pas dans leurs calculs.

## Données manquantes ou fausses chez Yahoo

Constats faits le 22 décembre 2026, en comparant l'historique de Yahoo depuis 2015 au calendrier d'Euronext :

| Cas | Réponse de Yahoo | Exemples |
|---|---|---|
| Jour férié, le plus souvent | Aucune ligne, pour les deux instruments | Tous les fériés depuis 2015, sauf un |
| Jour férié, plus rarement | CAC à `null`, LVC à cours fixe sans volume | 25/12/2019 |
| Séance absente | Ligne à `null` dans l'historique journalier, alors que les barres horaires existent | LVC les 18/12 et 21/12/2026 |
| Séance absente | Aucune ligne, pour les deux instruments | 31/12/2015 (séance courte, marché ouvert) |
| Séance sans échange | Cours fixe sans volume, alors que le CAC cote | LVC le 25/05/2015 (lundi de Pentecôte) |
| Cours inventé | Cours fixe sans volume, alors que la séance a eu lieu | LVC le 24/10/2025 : 44,4513 partout, au lieu de 44,715 / 44,75 / 43,82 / 44,425 (ouverture, haut, bas, clôture) |

Yahoo ne permet donc pas, seul, de distinguer un jour férié d'une séance manquante. Autres constats :

- **Une séance absente peut apparaître, puis disparaître.** Le soir même, la barre du jour est construite à partir des cours en temps réel. Le lendemain, elle est lue dans l'historique journalier, qui peut être vide. Le 21/12/2026, importé le soir même, était complet ; le lendemain, il était à `null`.
- **Les barres horaires ne remplacent pas la séance.** Elles n'incluent pas le fixing de clôture : le 18/12/2026, la dernière barre donnait 43,715, contre une clôture officielle de 43,575.

### Autre source : Euronext

Euronext publie l'historique officiel par ISIN, sans clé (API non documentée, elle aussi susceptible de changer) :

```bash
curl -A "Mozilla/5.0" "https://live.euronext.com/en/ajax/AwlHistoricalPrice/getFullDownloadAjax/FR0010592014-XPAR?format=csv&decimal_separator=.&date_form=Y-m-d&op=&adjusted=&base100=&startdate=2026-12-15&enddate=2026-12-22"
```

- **Historique limité à environ 2 ans** (premier cours le 23/12/2024 lors du test) : suffisant pour combler un trou récent, pas pour remplacer Yahoo.
- Cours identiques à ceux de Yahoo les jours où les deux sont complets, volumes compris.
- CSV séparé par `;` : un BOM UTF-8, trois lignes de présentation (titre, période, ISIN), l'en-tête, puis une ligne par séance, de la plus récente à la plus ancienne. Dates en `jj/mm/aaaa` quel que soit `date_form`. Une colonne de plus dans les lignes que dans l'en-tête (prix moyen pondéré, vide pour un indice). Le volume du CAC (`FR0003500008-XPAR`) vaut toujours 0.
- La séance du jour figure dans la réponse dès la clôture.
- **Les cours ne sont pas ajustés des splits**, contrairement à ceux de Yahoo : un cours d'Euronext antérieur à un split n'est pas à la même échelle.
- Stooq (vérification anti-robot) et Boursorama (point d'accès supprimé) ne sont pas utilisables.

`EuronextProvider` sert de source de secours (voir « Séances manquantes ») : il n'est interrogé que pour les séances
manquantes, et seulement pour un instrument qui a un ISIN et une place connue d'Euronext (`PAR`).
Le DAX (`^GDAXI`, place `GER`) n'a donc pas de source de secours : une séance absente attend Yahoo, ou est à écarter.

## Calendrier des jours fériés

Yahoo ne distinguant pas un jour férié d'une séance manquante, les jours de fermeture d'Euronext Paris et de
Francfort (Xetra) sont enregistrés dans la table `market_holiday`. `EuronextCalendar` et `FrankfurtCalendar` les
calculent, sans source externe :

| Place | Fermé | Ouvert |
|---|---|---|
| Paris (`PAR`) | 1er janvier, Vendredi saint, lundi de Pâques, 1er mai, 25 et 26 décembre | Tous les autres fériés français (8 mai, Ascension, lundi de Pentecôte, 14 juillet, 15 août, 1er et 11 novembre) ; 24 et 31 décembre, en séance écourtée |
| Francfort (`GER`) | Comme Paris, plus les 24 et 31 décembre ; jusqu'en 2021, lundi de Pentecôte et 3 octobre ; 31 octobre 2017 | Depuis 2022, lundi de Pentecôte et 3 octobre |

Les règles de Francfort correspondent exactement aux séances du DAX publiées par Yahoo de 2015 à 2026. Elles ne sont pas
vérifiées avant 2015.

```bash
php bin/console app:calendar:init                        # de 2015 à l'année prochaine
php bin/console app:calendar:init --from=2027 --to=2028  # années choisies
```

- **On peut relancer la commande sans risque :** les jours déjà enregistrés ne sont pas modifiés.
- **Une fermeture exceptionnelle s'ajoute à la main**, avec la place `PAR` ou `GER` : la commande ne l'efface pas.
- **À relancer chaque année**, pour enregistrer les fériés de l'année suivante.

## Importer les cours : `QuoteImporter`

`QuoteImporter` télécharge les cours d'un instrument, écarte ceux qui sont incohérents et enregistre les autres.
La période dépend de la situation :

| Situation | Cours téléchargés |
|---|---|
| Premier import | Tout l'historique, depuis la date `firstQuoteDate` de l'instrument (2015 pour le CAC, le LVC et le DAX) |
| Imports suivants | Depuis 7 jours avant la dernière séance connue, pour récupérer d'éventuelles corrections de Yahoo, ou depuis la plus ancienne séance manquante si elle est antérieure |
| Date imposée (`--from`) | Depuis cette date |
| Split détecté sur la période | Tout l'historique |

Chaque import laisse une trace dans la table `quote_import` :

| Statut | Signification |
|---|---|
| `success` | Tous les cours reçus sont valides et à jour en base |
| `partial` | Des cours incohérents ou des séances sans échange ont été écartés, des séances manquent, ou Euronext en a comblé : leurs dates sont dans la colonne `error` |
| `failed` | Yahoo ou la base a renvoyé une erreur, notée dans la colonne `error` |
| `running` | Import en cours, ou interrompu brutalement |

La commande `app:quotes:import` renvoie un code d'erreur si au moins un import a échoué.

## Séances manquantes : le registre `quote_gap`

Après chaque import, `QuoteImporter` compare les cours enregistrés au calendrier de la place, sur la période importée :
chaque jour ouvré qui n'est ni férié ni coté devient une séance manquante pour l'instrument.

| État | Signification |
|---|---|
| `open` | Cours absent : l'import suivant reprend à cette date et le signale, tant qu'il n'est pas reçu |
| `filled` | Cours reçu depuis |
| `ignored` | Écartée à la main, avec un motif : ni retentée ni signalée |

- **La séance du jour n'est contrôlée que le lendemain**, car elle n'est pas disponible avant 18 h 30.
- **Il faut les fériés de chaque année de la période** (`app:calendar:init`). S'ils manquent, rien n'est cherché, et
  l'import passe en `partial` avec le message « fériés de PAR absents ».
- **Un instrument sans place de cotation** (`exchange` vide) n'est pas contrôlé.
- **Une séance manquante ancienne fait retélécharger tout l'historique depuis sa date, à chaque import.** Si aucune
  source ne la fournira, l'écarter.

```bash
php bin/console app:quotes:gaps                     # séances encore manquantes, tous instruments
php bin/console app:quotes:gaps LVC.PA              # un seul instrument
php bin/console app:quotes:gaps ^FCHI --ignore=2015-12-31 --note="Absente chez Yahoo, hors historique d'Euronext"
```

Pour remplir le registre sur tout l'historique, après la mise en place : `php bin/console app:quotes:import --from=2015-01-01`.

### Comblement par Euronext

S'il reste des séances manquantes et que l'instrument a un ISIN, `QuoteImporter` demande à Euronext les cours de la
plus ancienne à la plus récente, et enregistre ceux qu'il fournit **pour ces seules séances**, avec la provenance
`euronext` (colonne `quote.source`).

- **Euronext ne remplace jamais un cours de Yahoo.** Si Yahoo publie plus tard un cours pour la séance, il le remplace
  seulement s'il est différent : un cours identique garde la provenance `euronext`.
- **Un cours d'Euronext incohérent ou sans échange est écarté**, avec les mêmes règles que pour Yahoo : la séance
  reste manquante.
- **Si Euronext ne répond pas, l'import n'échoue pas** : les cours de Yahoo sont déjà enregistrés, l'import passe en
  `partial` (« Euronext indisponible ») et les séances seront redemandées à l'import suivant.
- Les séances comblées sont signalées dans la colonne `error` de l'import (« Séances comblées par Euronext »).

## Enregistrer les cours : l'upsert

`QuoteRepository::upsert()` ajoute un cours s'il est absent et le met à jour s'il a changé.

- **On peut réimporter sans risque :** pas de doublon, et les cours inchangés ne sont pas réécrits. Le nombre renvoyé correspond donc aux vrais changements.
- **Chaque cours garde sa provenance** (`yahoo` ou `euronext`), réécrite seulement si les cours changent.
- **C'est tout ou rien :** si la base refuse un seul cours, rien n'est enregistré. Les cours incohérents sont donc à écarter avant l'envoi.
- **Les cours sont envoyés par lots de 500 :** l'historique complet depuis 2015 demande 7 requêtes par instrument.

La requête est écrite en SQL, car Doctrine ne gère pas l'upsert. Elle utilise une syntaxe propre à PostgreSQL (`ON CONFLICT`).

## Lire les cours : les séances communes

`QuoteRepository::findMarketDays()` associe, jour par jour, les cours d'un véhicule et de son sous-jacent (LVC et CAC).

- **Seules les séances cotées pour les deux sont retournées**, de la plus ancienne à la plus récente. Le 25/12/2019 est donc écarté.
- **Une date de début peut être précisée**, pour ne lire que les séances à traiter.
- **Chaque séance est un `MarketDay`**, indépendant de la base de données : les calculs de la stratégie se testent sans elle.

## Cours en 15 minutes : la page Horizons

La page `/horizons` affiche un indice ou une matière première en 15 min, 1 h et 1 jour. Les cours en 15 minutes ne sont **jamais enregistrés en
base** : ils sont demandés à Yahoo à l'ouverture de la page, par la route `/api/quotes/{symbol}/intraday`.

| Constat | Règle |
|---|---|
| Yahoo limite le 15 minutes à 60 jours environ, et répond par une erreur 422 au-delà | Ne demander que cette période : les graphiques 15 min et 1 h ne remontent pas plus loin |
| Les bougies de 15 minutes regroupées par heure redonnent exactement celles de Yahoo en 1 h | Ne télécharger que le 15 minutes et calculer le 1 h |
| Chaque ouverture de la page interrogerait Yahoo | Garder les cours 5 minutes en cache (`cache.intraday`), mais jamais un échec |
| La séance du jour n'est importée que le soir, ou le lendemain matin pour l'or et le Brent | Le graphique 1 jour la calcule depuis le 15 minutes et l'affiche « Séance provisoire » |
| La séance de l'or et du Brent va de 18 h à 17 h le lendemain, heure de New York | La dater du jour de sa fin (champ `session`) : le dimanche soir appartient à la séance du lundi |
| Le dernier cours en 15 minutes peut différer un peu de la clôture officielle | La stratégie n'utilise jamais la séance provisoire |

- **Seuls les indices et les matières premières actifs sont servis** (CAC, DAX, or et Brent) : la route répond 404 pour les autres instruments.
- **Si Yahoo échoue, la route répond 503** avec le motif ; le graphique 1 jour, lu en base, reste affiché.
- **Les heures sont celles de la place** (Paris ou Francfort), et celles de Paris pour l'or et le Brent, quel que soit le
  fuseau du navigateur.

## En cas de problème

Consulter les derniers imports :

```bash
php bin/console dbal:run-sql "SELECT i.symbol, q.status, q.rows_upserted, q.started_at, q.error FROM quote_import q JOIN instrument i ON i.id = q.instrument_id ORDER BY q.id DESC LIMIT 10"
```

| Réponse de Yahoo | Cause probable | Solution |
|---|---|---|
| Erreur 429 | `User-Agent` absent, ou trop de requêtes | Vérifier l'en-tête, espacer les appels |
| Erreur 400, `Data doesn't exist for startDate` | Période future | Vérifier les dates demandées |
| Erreur 404, `No data found, symbol may be delisted` | Symbole inconnu | Vérifier le symbole sur Yahoo Finance |
