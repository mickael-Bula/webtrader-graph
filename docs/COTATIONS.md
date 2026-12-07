# Cotations Yahoo Finance

Constats faits le 7 décembre 2026 sur le CAC (`^FCHI`), le LVC (`LVC.PA`) et le LQQ (`LQQ.PA`), et règles à respecter dans
l'import. **L'API de Yahoo n'est pas officielle : elle peut changer sans préavis.**

## En bref

| Action | Commande |
|---|---|
| Créer les instruments CAC et LVC | `php bin/console app:instruments:init` |
| Importer les nouveaux cours de tous les instruments actifs | `php bin/console app:quotes:import` |
| Importer un seul instrument | `php bin/console app:quotes:import LVC.PA` |
| Réimporter depuis une date | `php bin/console app:quotes:import --from=2026-01-01` |
| Interroger Yahoo à la main (cours du CAC sur 5 jours) | `curl -A "Mozilla/5.0" "https://query1.finance.yahoo.com/v8/finance/chart/%5EFCHI?interval=1d&range=5d"` |

Les commandes `app:…` écrivent dans la base de développement et peuvent être relancées sans risque. Créer les instruments avant le premier import.

## Utilisation

Remplir la base la première fois :

```bash
php bin/console app:instruments:init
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

Un split du véhicule fausserait aussi les lignes en cours (quantité, prix d'achat, cible) : elles seraient à corriger.

**Qualité de l'historique :** depuis le 2 janvier 2015, 3 055 séances par instrument, sans doublon ni cours incohérent.
Aucun split du LVC sur cette période.

## Importer les cours : `QuoteImporter`

`QuoteImporter` télécharge les cours d'un instrument, écarte ceux qui sont incohérents et enregistre les autres.
La période dépend de la situation :

| Situation | Cours téléchargés |
|---|---|
| Premier import | Tout l'historique, depuis la date `firstQuoteDate` de l'instrument (2015 pour le CAC et le LVC) |
| Imports suivants | Depuis 7 jours avant la dernière séance connue, pour récupérer d'éventuelles corrections de Yahoo |
| Date imposée (`--from`) | Depuis cette date |
| Split détecté sur la période | Tout l'historique |

Chaque import laisse une trace dans la table `quote_import` :

| Statut | Signification |
|---|---|
| `success` | Tous les cours reçus sont valides et à jour en base |
| `partial` | Des cours incohérents ont été écartés : leurs dates sont dans la colonne `error` |
| `failed` | Yahoo ou la base a renvoyé une erreur, notée dans la colonne `error` |
| `running` | Import en cours, ou interrompu brutalement |

La commande `app:quotes:import` renvoie un code d'erreur si au moins un import a échoué.

## Enregistrer les cours : l'upsert

`QuoteRepository::upsert()` ajoute un cours s'il est absent et le met à jour s'il a changé.

- **On peut réimporter sans risque :** pas de doublon, et les cours inchangés ne sont pas réécrits. Le nombre renvoyé correspond donc aux vrais changements.
- **C'est tout ou rien :** si la base refuse un seul cours, rien n'est enregistré. Les cours incohérents sont donc à écarter avant l'envoi.
- **Les cours sont envoyés par lots de 500 :** l'historique complet depuis 2015 demande 7 requêtes par instrument.

La requête est écrite en SQL, car Doctrine ne gère pas l'upsert. Elle utilise une syntaxe propre à PostgreSQL (`ON CONFLICT`).

## Lire les cours : les séances communes

`QuoteRepository::findMarketDays()` associe, jour par jour, les cours d'un véhicule et de son sous-jacent (LVC et CAC).

- **Seules les séances cotées pour les deux sont retournées**, de la plus ancienne à la plus récente. Le 25/12/2019 est donc écarté.
- **Une date de début peut être précisée**, pour ne lire que les séances à traiter.
- **Chaque séance est un `MarketDay`**, indépendant de la base de données : les calculs de la stratégie se testent sans elle.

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
