# Moteur de la stratégie

Le moteur applique la stratégie (`docs/STRATEGIE.md`) aux séances importées : il enregistre les achats et les ventes, et indique
les ordres à saisir chez le courtier. **Il ne passe aucun ordre lui-même.**

## En bref

| Action | Commande |
|---|---|
| Importer les nouveaux cours, puis appliquer la stratégie | `php bin/console app:quotes:import && php bin/console app:strategy:run` |
| Appliquer la stratégie seulement | `php bin/console app:strategy:run` |
| Lancer l'automatisation dans un terminal | `php bin/console messenger:consume scheduler_default -v` |
| Voir les prochains lancements automatiques | `php bin/console debug:scheduler` |
| Tester le moteur | `bin/phpunit tests/Integration/Engine` |
| Calculer les simulations de la page Performance | `php bin/console app:simulation:refresh` |

À lancer chaque soir de bourse, ou à [automatiser](#automatisation), **après 18 h 30**, heure à partir de laquelle la séance du jour est importée.

La commande écrit dans la base de développement. Elle peut être relancée sans risque : une séance n'est traitée qu'une fois.
En revanche, **une séance traitée ne peut pas être annulée**.

## Utilisation

La commande affiche les séances traitées et ce qui a changé :

```
Plan 1 (LVC.PA) : 1 séance traitée (08/12/2026)
  08/12/2026  Achat de 39 LVC.PA à 19,36 €, frais 1,90 €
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

### Séance manquante : le moteur s'arrête

Le moteur ne revient jamais sur une séance passée. Si le cours d'une séance manque pour le véhicule ou son sous-jacent
(registre `quote_gap`, voir `docs/COTATIONS.md`), il traite les séances précédentes et s'arrête avant celle-ci :

```
Plan 1 (LVC.PA) : 1 séance traitée (07/12/2026)
 [WARNING] Plan 1 (LVC.PA) : séances suspendues à partir du 08/12/2026, cours manquant pour LVC.PA. Elles seront
           traitées dès que ce cours sera connu, ou après « app:quotes:gaps --ignore ».
```

- **La commande réussit quand même** : c'est un état prévu, qui se résout seul.
- **Il reprend tout seul** dès que l'import reçoit le cours, de Yahoo ou d'Euronext : les séances suspendues sont
  alors traitées dans l'ordre, comme des séances manquées.
- **Si aucune source ne fournira le cours**, écarter la séance (`app:quotes:gaps SYMBOLE --ignore=… --note=…`) : le
  moteur la saute et traite les suivantes.
- Une séance manquante **antérieure** à la dernière séance traitée ne bloque rien : elle ne pourra plus être traitée.

## Automatisation

`src/Schedule.php` planifie l'import à 18 h 40 et la stratégie à 18 h 45, du lundi au vendredi, à l'heure de Paris. Un second
passage, à 21 h 40 et 21 h 45, rattrape un éventuel échec de Yahoo.

Un import seul a aussi lieu à 7 h 15, du mardi au samedi : la séance de l'or, du Brent et de l'EUR/USD n'est définitive que
dans la nuit.

Un processus doit tourner en permanence. S'il était arrêté à l'heure prévue, le dernier passage manqué a lieu à son redémarrage.

### Installer le service

Sous WSL, systemd peut le démarrer à l'ouverture d'une session. Créer `~/.config/systemd/user/webtrader.service` :

```ini
[Unit]
Description=Automatisation de WebTrader

[Service]
WorkingDirectory=%h/projects/webtrader-graph
Environment=XDEBUG_MODE=off
ExecStart=/usr/bin/php bin/console messenger:consume scheduler_default --time-limit=3600 -v
Restart=always
RestartSec=30

[Install]
WantedBy=default.target
```

Puis l'activer :

```bash
systemctl --user daemon-reload
systemctl --user enable --now webtrader
```

Le service redémarre toutes les heures, pour libérer la mémoire et prendre en compte les modifications du code.

| Action | Commande |
|---|---|
| Vérifier qu'il tourne | `systemctl --user status webtrader` |
| Consulter ses messages | `journalctl --user -u webtrader -n 50` |
| Le redémarrer, après une modification du code | `systemctl --user restart webtrader` |
| L'arrêter et le désactiver | `systemctl --user disable --now webtrader` |

**Windows arrête WSL quand plus rien ne l'utilise**, par exemple une fois tous les terminaux fermés. Le rattrapage a lieu à la
prochaine ouverture.

## Déroulement d'une séance

| Étape | Classe (`src/Engine/`) |
|---|---|
| 1. Vendre les lignes qui ont atteint leur cible | `SaleProcessor` |
| 2. Acheter les lignes qui ont atteint leur limite, et ouvrir le cycle suivant | `PurchaseProcessor`, `CycleOpener` |
| 3. Clôturer les cycles terminés | `CycleCloser` |
| 4. Remonter les seuils si le CAC atteint un nouveau plus haut | `TrailingProcessor` |
| 5. Recalculer les ordres en attente | `LimitRefresher` |
| 6. Signaler les ordres saisis à renouveler ou expirés | `OrderExpiryWatcher` |
| 7. Enregistrer la valeur du plan et du portefeuille | `SnapshotRecorder` (dans `src/Service/`) |

## Taille des lignes

La page Configuration propose deux modes (`TradingPlan::$positionSizing`) :

| Mode | Montant d'une ligne | Par défaut |
|---|---|---|
| Pourcentage du portefeuille | Ce pourcentage de la base du plan : valeur du portefeuille (espèces et parts au dernier cours, apports et retraits compris) × part allouée au plan | 5 %, proposé pour une nouvelle configuration |
| Montant fixe | Le montant saisi, en euros | Mode des plans créés avant le choix |

`PositionSizer` calcule ce montant, puis `PurchaseOrderCalculator` en déduit la quantité, arrondie à la part la plus proche.
Au-delà de 10 % du portefeuille, la page affiche un avertissement, mais la taille reste acceptée.

**Quand le montant est recalculé.** À l'ouverture d'un cycle (`CycleOpener`) et à chaque modification de limite
(`LimitRefresher`), une seule fois par séance. Une variation du portefeuille seule ne change pas un ordre en attente :
sinon, chaque séance le ferait modifier chez le courtier. Un ordre garde donc la quantité de son dernier calcul.

**Une part au moins.** En mode pourcentage, une ligne trop petite pour acheter une part en achète une quand même : un repli
du portefeuille ne bloque pas la séance. En mode fixe, le montant doit permettre d'acheter une part, sinon la séance s'arrête
(voir [En cas de problème](#en-cas-de-problème)).

**Changer de taille après le premier achat.** C'est le seul réglage qui reste modifiable (`PortfolioSetup::resize()`). La
nouvelle taille doit permettre d'acheter une part, sur la valeur actuelle du portefeuille. Les ordres en attente gardent leur
cycle et leur limite ; leur quantité est recalculée tout de suite (`LimitRefresher::requantify()`), et chacun est signalé
« à saisir » ou « à modifier chez le courtier ». Le changement est journalisé avec l'action `setup` : « Taille des lignes
modifiée : 750,00 € → 5,00 % du portefeuille ». La valeur de l'autre mode est conservée, pour pouvoir y revenir.

## Frais de courtage

`BrokerageFeeCalculator` calcule les frais d'un ordre à partir de son montant et de la grille `app.brokerage_fees`
(`config/services.yaml`), à modifier si les tarifs du courtier changent. Les opérations déjà enregistrées gardent leurs frais.

| Élément | Prise en compte des frais |
|---|---|
| Espèces | Déduits, à l'achat comme à la vente |
| PRU | Comprend les frais d'achat |
| Plus-value réalisée | Diminuée des frais de vente |
| Achat | Refusé si les espèces ne couvrent pas la ligne et ses frais |
| Disponible, et limite d'un retrait | Les frais estimés des ordres en attente ou à annuler s'ajoutent au montant bloqué |
| Cible de revente, quantités, vente de phase 2 | Calculées sur les prix, hors frais |

La ligne de trading et le CORE vendus le même jour en phase 4 sont deux ordres, qui ont chacun leurs frais. Une vente de
CORE qui touche plusieurs lignes est un seul ordre : ses frais sont répartis entre elles, selon les parts vendues.

Pour une position ou une vente saisie à la main, les frais sont facultatifs : sans saisie, la grille les calcule. Saisir 0
si le prix vient du PRU du courtier, qui comprend déjà les frais d'achat. Dans l'onglet des positions, le gain latent de
chaque ligne est hors frais, alors que le total les comprend, par le PRU.

## Suivi des ordres chez le courtier

Le moteur ne passe aucun ordre : l'utilisateur confirme dans l'application ceux qu'il a saisis chez le courtier
(`src/Broker/OrderPlacement.php`). La ligne mémorise alors la limite, la quantité et la date de validité de l'ordre saisi.
`BrokerOrderStateResolver` compare cet ordre à l'ordre calculé :

| État | Condition |
|---|---|
| À saisir | Jamais confirmé |
| À modifier | Confirmé, mais recalculé depuis (trailing) |
| À jour | Confirmé, identique au calcul |
| À renouveler | Confirmé, mais sa validité finit dans moins de `app.order_renewal_notice_months` mois (1) |
| Expiré | Validité dépassée : le courtier l'a supprimé, il est à saisir de nouveau |
| À annuler | Purgé par la stratégie, ou retiré par l'utilisateur, alors qu'il était saisi : la ligne reste `cancelled` jusqu'à la confirmation |

La validité proposée à la saisie est de `app.order_validity_months` mois (3). Un ordre jamais saisi est simplement
supprimé par la purge. Les achats restent déclenchés par le cours, que l'ordre ait été confirmé ou non.

L'utilisateur peut aussi retirer un ordre en attente (bouton « Retirer », `ManualTrade::withdrawOrder()`), avec les mêmes
règles que la purge : supprimé s'il n'a jamais été saisi, à annuler chez le courtier sinon. Le dernier ordre du cycle en
attente ne peut pas être retiré : vide, ce cycle ne serait jamais déclenché, et le moteur n'en ouvrirait pas d'autre. Les
ordres restants d'un cycle déjà déclenché peuvent tous l'être.

Chaque séance est traitée en une seule transaction par `DailyStrategyEngine` : en cas d'erreur, rien n'est enregistré, et elle
sera reprise au lancement suivant.

## Positions ajoutées à la main

`ManualTrade::addPosition()` enregistre une position déjà achetée chez le courtier, par exemple un titre acheté avant
de démarrer la stratégie. Elle reçoit la date d'achat, la quantité, le prix payé, le cours du CAC ce jour-là, et indique
si la position est CORE ; une cible de revente peut être donnée, sinon elle est calculée comme pour un achat du moteur.

| Élément créé | Contenu |
|---|---|
| Cycle | Origine `manual`, jamais actif ; point d'entrée au cours du CAC saisi. Clôturé dès sa création pour une position CORE, en cours sinon. Une position de trading peut rejoindre un cycle manuel en cours du plan au lieu d'en créer un |
| Ligne | Rang choisi, ou premier rang libre du cycle (1 dans un nouveau cycle, et toujours 1 en CORE) ; en cours, avec la cible de revente (aucune en CORE) |
| Exécution | Achat d'origine `user`, à la date saisie |
| Journal | « Position ajoutée à la main : achat de 100 LVC.PA à 18,00 € le 15/06/2026, en CORE » |

L'achat entre dans le PRU, les espèces et l'exposition, donc dans le calcul de la phase. Le moteur traite ensuite la
ligne comme les siennes : revente à la cible selon la phase, CORE vendu seulement en phase 4. Le CORE est vendu du plus
ancien au plus récent selon la date d'achat, et non selon la date de saisie : une position ancienne saisie aujourd'hui
part avant les lignes achetées depuis. Un achat antidaté, saisi avant des ventes déjà enregistrées, fait recalculer le
PRU et la plus-value des ventes qui le suivent (`SaleRecalculator`), comme une correction de prix d'achat ; leur phase et
leurs quantités ne changent pas. À date égale, l'ordre de saisie départage : un achat saisi après une vente du même jour
est rangé après elle. Les instantanés déjà enregistrés ne sont pas recalculés.

La saisie est refusée si la quantité ou un cours ne sont pas positifs, si la date est future, si les espèces ne
suffisent pas, ou si la cible est déjà atteinte par le dernier cours : le moteur vendrait la position dès la séance
suivante. Les espèces tiennent compte de tous les achats enregistrés, même postérieurs à la date saisie : l'argent
investi depuis n'est plus disponible. Les ordres en attente ne se saisissent pas à la main.

### Rang et cycle d'une position de trading

Des achats d'un même cycle (A1 puis A2) se rangent ensemble : la seconde position rejoint le cycle de la première, au
premier rang libre ou au rang choisi. Le cycle commence alors au plus ancien achat de ses lignes, et une ligne au rang 1
fixe son point d'entrée. Le journal le précise : « …, R2 du cycle du 09/09/2026, cible 51,51 € ».

Seul un cycle manuel en cours du plan peut recevoir une position : le cycle en attente du moteur passerait en cours et
la grille serait recalculée, et un cycle clos n'a plus rien à vendre. Un rang déjà pris dans le cycle est refusé, comme
un rang nul ; une position CORE garde son propre cycle, sans rang ni cycle à choisir. Un cycle manuel ne porte aucun
ordre en attente : la revente d'une de ses lignes n'en retire donc aucun.

### Supprimer une position saisie par erreur

`PositionRemover` supprime une position saisie à la main, comme si elle n'avait jamais été achetée. Le bouton est en bas de la
page « Corriger » de la ligne.

| Élément | Effet |
|---|---|
| Ligne et achat | Supprimés |
| Cycle manuel | Supprimé s'il ne contient plus rien ; sinon, il commence au plus ancien achat restant. Son point d'entrée ne change pas |
| Espèces, PRU, exposition, phase du plan | Recalculés |
| Ventes d'autres lignes postérieures à l'achat | PRU et plus-value recalculés ; phase et quantités inchangées |
| Journal | L'entrée de l'ajout est gardée, et la suppression est journalisée (`position_cleanup`, origine `user`) |
| Instantanés déjà enregistrés, capital initial | Inchangés |

La suppression est refusée pour un achat du moteur, et pour une position déjà vendue, même en partie.

## Ventes hors stratégie

`ManualTrade` enregistre aussi une vente passée chez le courtier en dehors de la stratégie. Elle reçoit la date, la
quantité, le prix obtenu et le cours du CAC ce jour-là.

| Méthode | Ce qui est vendu |
|---|---|
| `sellLine()` | Une ligne de trading, en tout ou en partie : le reste garde sa cible |
| `sellCore()` | Une quantité de parts CORE, des lignes les plus anciennes aux plus récentes, comme le moteur en phase 4 |

La vente est enregistrée comme celle du moteur (`SaleRecorder`, partagé avec `SaleProcessor`) : exécution au PRU global
du plan, plus-value réalisée à ce PRU, phase et exposition avant la vente. L'exécution et le journal sont d'origine
`user` : « Vente hors stratégie de 20 LVC.PA à 21,50 € (phase 2) ».

### Vente antidatée

Une vente saisie après coup est calculée comme si elle avait été enregistrée le jour même : `PlanValuator::valuateAt()`
ne retient que les opérations jusqu'à sa date, pour les parts détenues, le PRU, les espèces et donc l'exposition et la
phase. À date égale, les opérations déjà saisies comptent avant la nouvelle, comme pour un achat. Les parts CORE d'un
reliquat de phase 2 comptent dès l'achat de sa ligne d'origine. Sans opération postérieure, le résultat est celui de
`valuate()`.

La vente change les parts détenues aux dates suivantes : le PRU et la plus-value des ventes enregistrées **après** elle
sont recalculés (`SaleRecalculator`, comme pour un achat antidaté). Leur phase et leurs quantités ne changent pas. Le
nombre de ventes touchées est écrit au journal, dans une entrée à part, seulement s'il est supérieur à zéro. La
vérification des espèces à la saisie reste faite à l'état actuel du plan.

Le même calcul à la date s'applique à l'exposition enregistrée avec un achat antidaté (`addPosition()`).

Les règles de phase ne s'appliquent pas : aucune part n'est conservée dans le CORE. Les ordres en attente du cycle sont
gardés, car une vente décidée par l'utilisateur ne signifie pas un rebond du marché ; un cycle qui n'a plus ni ligne de
trading ni ordre en attente est clôturé par le moteur à la séance suivante. Les instantanés déjà enregistrés ne sont pas
recalculés.

La vente est refusée si la quantité est nulle ou dépasse les parts détenues, si un cours n'est pas positif, si la date
est future ou si elle précède l'achat des parts vendues.

## Quantité à revendre

L'onglet des positions en cours et la card « Stratégie active » indiquent les parts à revendre à la cible (`SaleForecaster`),
avec les règles de vente du moteur :

- **Phase :** celle du dernier cours. Le moteur retient celle du moment de la vente : si la hausse jusqu'à la cible change
  la phase et la quantité, celle-ci est ajoutée en ambre, par exemple « 30 en phase 3 ».
- **Prix :** la cible, ou le dernier cours s'il l'a déjà dépassée.
- **Plusieurs lignes :** chacune est calculée séparément. La vente de l'une change l'exposition, donc parfois la quantité
  des suivantes, notamment les parts CORE vendues en complément en phase 4.

Une ligne CORE, ou sans cible, n'a pas de quantité à revendre.

## Prix d'achat réel

Le moteur enregistre un achat à la limite, ou à l'ouverture si elle est plus basse. `ManualTrade::correctPurchasePrice()`
remplace ce prix par celui payé chez le courtier, et corrige ses frais. C'est le prix d'exécution, hors frais, et non le PRU
du courtier. Sans saisie, les frais enregistrés sont gardés, même si le nouveau prix change de tranche dans la grille.
Le lien « Corriger » de l'onglet des positions l'ouvre pour chaque ligne détenue, CORE compris.

| Élément | Effet |
|---|---|
| Espèces, PRU, exposition, phase du plan | Recalculés avec le nouveau prix |
| Cible de revente | Recalculée si la ligne est encore détenue, même en partie. Une cible saisie à la main est gardée, sauf si elle ne dépasse plus le prix payé |
| Ventes postérieures à l'achat | PRU et plus-value recalculés (`SaleRecalculator`) ; la phase et les quantités vendues ne changent pas |
| Limite d'achat | Inchangée pour un ordre du moteur ; égale au prix pour une position ajoutée à la main |
| Instantanés déjà enregistrés | Inchangés |

Un reliquat de phase 2 n'a pas d'achat propre : c'est l'achat de sa ligne d'origine qui est corrigé.

La correction est refusée si la ligne n'a pas été achetée, si le prix n'est pas positif, si ni le prix ni les frais ne changent, ou si le surcoût
dépasse les espèces. Une nouvelle cible déjà atteinte par le dernier cours est acceptée, mais signalée : le moteur peut
vendre la ligne dès la séance suivante.

La correction est journalisée avec l'action `buy` et l'origine `user`, à la date du jour : « Prix d'achat corrigé :
39 LVC.PA du 07/12/2026, 19,36 € → 19,31 €, cible 23,23 € → 23,17 € ».

## Prix de vente réel

Le moteur enregistre une vente à la cible, ou à l'ouverture si elle est plus haute. `SaleCorrector` remplace ce prix par celui
obtenu chez le courtier, hors frais, et corrige les frais ; sans saisie, les frais enregistrés sont gardés. Le lien
« Corriger » du tableau des ventes, sur la page Performance, l'ouvre pour chaque vente.

| Élément | Effet |
|---|---|
| Espèces, plus-value, performance de la vente | Recalculées avec le nouveau prix |
| PRU, phase de la vente, parts vendues et conservées | Inchangés : ce sont des décisions déjà exécutées |
| Instantanés déjà enregistrés | Inchangés |

Un ordre de CORE peut vendre plusieurs lignes : elles sont corrigées ensemble, et les frais de l'ordre sont répartis selon les
parts vendues. L'ordre n'est pas enregistré : ses ventes se reconnaissent à leur date, leur origine, leur prix et leur
exposition avant la vente, qui change dès l'ordre suivant.

La correction est refusée si le prix n'est pas positif, si les frais sont négatifs, si rien ne change, ou si elle retire plus
que les espèces disponibles. Elle est journalisée avec l'action `sell` et l'origine `user`, à la date du jour : « Prix de vente
corrigé : 33 LVC.PA du 04/12/2026, 24,00 € → 24,15 € ».

## Performance des ventes

`SalePerformanceCalculator` compare chaque vente à l'achat de sa propre ligne, et non au PRU du plan. Rien n'est stocké :
une correction de prix ou de frais s'y répercute.

| Catégorie | Vente concernée | Coût retenu |
|---|---|---|
| Trading | Ligne de trading, en tout ou en partie | Parts vendues |
| Récupération du capital | Vente de phase 2 qui laisse des parts | Parts vendues et parts laissées |
| Parts gratuites | Reliquat d'une vente de phase 2 | Nul |
| CORE | Parts achetées pour le CORE | Parts vendues |

- **Gain :** montant vendu, moins le coût, les frais de vente et la part des frais d'achat qui revient à la vente.
- **Performance par part :** prix de vente / prix d'achat − 1, hors frais. Pour des parts gratuites, le prix d'achat est
  celui de leur ligne d'origine.
- **Vente gagnante :** en phase 2, si elle laisse au moins une part gratuite et récupère le capital à moins d'une part près,
  hors frais ; sinon, si son gain est positif.

La somme des gains ne rejoint la plus-value fiscale, calculée au PRU, qu'une fois toutes les parts vendues.

`SaleReport` regroupe les ventes par catégorie, par phase, par année et par mois de vente (`SaleStatistics`) :

| Statistique | Calcul |
|---|---|
| Gain total, frais, parts gratuites | Somme des ventes du groupe |
| Taux de réussite, gain moyen | Par vente. Le gain moyen ne se compare qu'au sein d'une catégorie |
| Performance et durée moyennes | Par part vendue : une petite vente pèse moins qu'une ligne entière |

La page `/performance` (`PerformanceData`) affiche ces statistiques, les ventes et les lots détenus (`HeldLot`). Le gain
latent d'un lot suit les mêmes règles de coût, avant frais de vente : celui de parts gratuites est égal à leur valeur. Le gain
des ventes et le gain latent réunis sont toujours égaux aux plus-values réalisée et latente calculées au PRU.

## Apports et retraits

`CashMovementRecorder` enregistre les apports (`deposit()`) et les retraits (`withdraw()`) d'espèces d'un portefeuille,
avec un montant, une date de valeur et un commentaire facultatif. Les espèces en tiennent compte jusqu'à leur date de
valeur ; une date passée est acceptée, mais les instantanés déjà enregistrés ne sont pas recalculés.

Un apport augmente le compte, donc la base du plan : l'exposition en pourcentage baisse, ce qui peut changer la phase. En
montant fixe, la taille des lignes ne change pas ; en pourcentage, elle suit la base au prochain calcul d'un ordre (voir
[Taille des lignes](#taille-des-lignes)).

Un retrait ne peut pas dépasser le disponible : les espèces moins ce que bloquent les ordres en attente (quantité ×
limite) et les ordres à annuler chez le courtier (quantité × limite saisies), frais estimés compris, pour que ces ordres puissent toujours
s'exécuter. Un mouvement saisi par erreur peut être supprimé (`delete()`) ; supprimer un apport revient à retirer son
montant et suit la même limite. Le montant doit être positif et la date ne peut pas être future.

Chaque mouvement, et chaque suppression, est journalisé avec l'action `cash_movement` et l'origine `user`, sur chaque
plan du portefeuille : « Apport de 1 000,00 € le 10/12/2026 (prime) ».

### Correction du capital initial

`CashMovementRecorder::alignCashWithBroker()` recale les espèces de l'application sur le solde lu chez le courtier (solde
total, ordres en attente compris) : le capital initial est corrigé de l'écart, sans créer d'apport ni de retrait. Elle
sert à réparer une erreur de départ, par exemple après avoir saisi des titres achetés avant la stratégie : les saisir
d'abord, avec le capital d'origine, puis recaler les espèces.

Une baisse suit la limite d'un retrait (le disponible) ; le capital doit rester positif, et un solde déjà égal aux espèces
est refusé. La correction est journalisée avec l'action `setup` et l'origine `user` : « Capital initial corrigé :
17 000,00 € → 15 000,00 € (espèces recalées sur 5 800,00 € chez le courtier) ».

## Simulation de la stratégie

La page Performance montre ce qu'aurait donné la stratégie depuis le 1er janvier de chaque année, de 2018 à l'année en
cours, jusqu'à la dernière séance importée. Chaque simulation est comparée au CAC 40 et au LVC achetés au départ, puis
conservés.

| Réglage | Valeur |
|---|---|
| Capital de départ | 10 000 €, imposé |
| Véhicule | LVC (levier x2), imposé |
| Taille d'une ligne | 5 % du portefeuille, imposée |
| Palier, lignes par cycle, cibles de vente, seuils des phases | Ceux du plan |

Chaque simulation part de la dernière séance de l'année précédente, qui ouvre le premier cycle comme le ferait la page
Configuration.

### Fonctionnement

`StrategySimulator` (`src/Simulation/`) suit chaque séance dans l'ordre de `DailyStrategyEngine` et reprend ses calculs. Il
travaille en mémoire et **n'écrit rien en base**. Il ne reprend pas le journal, ni la validité des ordres chez le courtier, ni
l'ouverture d'un cycle manquant.

Un **test de parité** vérifie que le simulateur et le moteur donnent les mêmes achats, les mêmes ventes et la même valeur du
portefeuille, sur un scénario qui passe par un krach, des refus faute de trésorerie et des ventes de phases 2 et 4. Il dure
environ une minute et appartient au groupe `lent` :

```bash
vendor/bin/phpunit --exclude-group lent   # pendant le développement
vendor/bin/phpunit --group lent           # avant une fusion, et après toute modification du moteur
```

Une modification du moteur qui n'est pas reportée dans le simulateur fait échouer ce test.

### Cache

Les neuf simulations demandent environ 7 secondes. Elles sont gardées dans le pool `cache.simulations` (fichiers, dans
`var/`), sous une clé qui dépend :

- des réglages simulés (le palier, les cibles… mais pas la taille de ligne du plan, imposée) ;
- d'une empreinte des cours du LVC et du CAC : leur nombre et la date du dernier import (`MAX(imported_at)`) ;
- de `CachedSimulations::VERSION`.

L'upsert ne réécrit une cotation, et sa date d'import, que si ses cours changent. L'empreinte change donc avec une nouvelle
séance, une séance passée comblée (par Euronext, par exemple) ou corrigée, et une cotation supprimée ; pas avec l'import du
soir qui retélécharge des cours inchangés.

`src/Schedule.php` les calcule à 18 h 50 et 21 h 50, après l'import et la stratégie. Si les cours n'ont pas changé, la commande
ne fait rien. Si personne ne les a calculées, la première page qui les demande attend le calcul.

| Situation | À faire |
|---|---|
| Un cours a été corrigé à la main en SQL (`UPDATE`) | `php bin/console app:simulation:refresh --force`, ou mettre aussi `imported_at = CURRENT_TIMESTAMP` dans l'`UPDATE` |
| Le calcul de la simulation, ou du moteur qu'elle reprend, a changé | Augmenter `CachedSimulations::VERSION` dans le même commit |

Les anciennes entrées ne sont jamais relues ; elles expirent au bout de 7 jours.

### Cache du navigateur

La page donne au graphique l'adresse `/performance/simulation?v=<version>`, où la version est la clé du cache. Quand `v` est
la version courante, la réponse porte `Cache-Control: private, max-age=604800, immutable` : le navigateur la garde 7 jours, et
un rechargement ou un retour sur la page n'attend plus le JSON (« à partir du cache du disque » dans les outils du
navigateur). Des cours modifiés (nouvelle séance, séance comblée ou corrigée) ou un réglage modifié changent l'adresse.
Sans `v`, ou avec une ancienne version, la réponse porte `no-store`.

La session étant ouverte, Symfony remplacerait cet en-tête par `private, must-revalidate` ; l'en-tête
`AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER` l'en empêche. L'environnement de test ne déclenche pas ce
remplacement : aucun test ne couvre cette précaution.

## En cas de problème

| Message | Cause probable | Solution |
|---|---|---|
| `Aucun plan actif` | Portefeuille non configuré | Remplir la page Configuration |
| `aucune nouvelle séance` | Cours non importés, ou séance non terminée | Lancer `app:quotes:import`, après 18 h 30 |
| `Le plan n'a pas de date de départ` | Plan créé sans passer par la page Configuration | Enregistrer la configuration |
| `Une ligne de … € ne permet pas d'acheter une part` | Montant fixe d'une ligne trop faible pour le cours du LVC | Augmenter le montant dans la configuration, ou passer en pourcentage du portefeuille |
| `Les lignes du plan détiennent … parts, mais ses achats et ses ventes en donnent …` | Données modifiées à la main en base | Corriger les lignes ou les opérations |
| `L'instrument LVC.PA n'existe pas` sur la page Performance | Cours du LVC jamais importés | Lancer `app:quotes:import` |
| Rien ne se lance automatiquement | Service arrêté | `systemctl --user status webtrader` |
| Échec d'un lancement automatique | Yahoo ou la base indisponible | `php bin/console messenger:failed:show`, puis relancer la commande à la main |

Consulter le journal :

```bash
php bin/console dbal:run-sql "SELECT market_date, action, message FROM log_entry ORDER BY id DESC LIMIT 20"
```
