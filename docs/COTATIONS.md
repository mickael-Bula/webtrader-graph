# Cotations Yahoo Finance

Constats faits le 7 décembre 2026 sur le CAC (`^FCHI`), le LVC (`LVC.PA`) et le LQQ (`LQQ.PA`), et règles à respecter dans
l'import. **L'API de Yahoo n'est pas officielle : elle peut changer sans préavis.**

## En bref

| Action | Commande |
|---|---|
| Créer les instruments CAC et LVC | `php bin/console app:instruments:init` |
| Interroger Yahoo à la main (cours du CAC sur 5 jours) | `curl -A "Mozilla/5.0" "https://query1.finance.yahoo.com/v8/finance/chart/%5EFCHI?interval=1d&range=5d"` |

La commande de création écrit dans la base de développement. Elle ne modifie pas un instrument déjà présent.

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

## En cas de problème

| Réponse de Yahoo | Cause probable | Solution |
|---|---|---|
| Erreur 429 | `User-Agent` absent, ou trop de requêtes | Vérifier l'en-tête, espacer les appels |
| Erreur 400, `Data doesn't exist for startDate` | Période future | Vérifier les dates demandées |
| Erreur 404, `No data found, symbol may be delisted` | Symbole inconnu | Vérifier le symbole sur Yahoo Finance |
