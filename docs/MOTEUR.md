# Moteur de la stratégie

Le moteur applique la stratégie (`docs/STRATEGIE.md`) aux séances importées : il enregistre les achats et les ventes, et indique
les ordres à saisir chez le courtier. **Il ne passe aucun ordre lui-même.**

## En bref

| Action | Commande |
|---|---|
| Importer les nouveaux cours, puis appliquer la stratégie | `php bin/console app:quotes:import && php bin/console app:strategy:run` |
| Appliquer la stratégie seulement | `php bin/console app:strategy:run` |
| Tester le moteur | `bin/phpunit tests/Integration/Engine` |

À lancer chaque soir de bourse **après 18 h 30**, heure à partir de laquelle la séance du jour est importée.

La commande écrit dans la base de développement. Elle peut être relancée sans risque : une séance n'est traitée qu'une fois.
En revanche, **une séance traitée ne peut pas être annulée**.

## Utilisation

La commande affiche les séances traitées et ce qui a changé :

```
Plan 1 (LVC.PA) : 1 séance traitée (08/12/2026)
  08/12/2026  Achat de 39 LVC.PA à 19,36 €
  08/12/2026  Ordre d'achat à saisir : 44 LVC.PA à 17,12 €
```

| Message | À faire chez le courtier, pour la séance suivante |
|---|---|
| `Ordre d'achat à saisir` | Saisir l'ordre |
| `Ordre d'achat à modifier` | Modifier l'ordre existant |
| `Ordre d'achat à annuler` | Annuler l'ordre |
| `Achat` | Saisir l'ordre de vente à la cible, sauf pour une ligne CORE |
| `Achat impossible` | Rien : la trésorerie est insuffisante, l'ordre reste en attente |

- **Séances manquées :** elles sont toutes traitées au lancement suivant, dans l'ordre.
- **Plusieurs plans :** si l'un échoue, les suivants sont quand même traités. La commande renvoie alors un code d'erreur.

## Déroulement d'une séance

| Étape | Classe (`src/Engine/`) |
|---|---|
| 1. Vendre les lignes qui ont atteint leur cible | `SaleProcessor` |
| 2. Acheter les lignes qui ont atteint leur limite, et ouvrir le cycle suivant | `PurchaseProcessor`, `CycleOpener` |
| 3. Clôturer les cycles terminés | `CycleCloser` |
| 4. Remonter les seuils si le CAC atteint un nouveau plus haut | `TrailingProcessor` |
| 5. Recalculer les ordres en attente | `LimitRefresher` |
| 6. Enregistrer la valeur du plan et du portefeuille | `SnapshotRecorder` (dans `src/Service/`) |

Chaque séance est traitée en une seule transaction par `DailyStrategyEngine` : en cas d'erreur, rien n'est enregistré, et elle
sera reprise au lancement suivant.

## En cas de problème

| Message | Cause probable | Solution |
|---|---|---|
| `Aucun plan actif` | Portefeuille non configuré | Remplir la page Configuration |
| `aucune nouvelle séance` | Cours non importés, ou séance non terminée | Lancer `app:quotes:import`, après 18 h 30 |
| `Le plan n'a pas de date de départ` | Plan créé sans passer par la page Configuration | Enregistrer la configuration |
| `Une ligne de … € ne permet pas d'acheter une part` | Montant d'une ligne trop faible pour le cours du LVC | Augmenter le montant dans la configuration, si aucun achat n'a eu lieu |
| `Les lignes du plan détiennent … parts, mais ses achats et ses ventes en donnent …` | Données modifiées à la main en base | Corriger les lignes ou les opérations |

Consulter le journal :

```bash
php bin/console dbal:run-sql "SELECT market_date, action, message FROM log_entry ORDER BY id DESC LIMIT 20"
```
