# Description de la stratégie

Le principe est d'effectuer des achats sur repli.
L'entrée sur le marché se fait en définissant une première limite d'achat.
Trois ordres, espacés de 2 % par défaut, sont saisis à l'avance chez le courtier à partir de cette limite.
Dès l'instant où le premier est exécuté, le niveau d'achat de la première des trois positions devient le plus haut local 
et une nouvelle limite d'achat est fixée à -6 % de ce niveau par défaut (en fait 3 x -2 % qui est le palier par défaut).
L'utilisateur peut configurer le palier. Les choix possibiles sont 1, 2 ou 3 %. La limite d'achat s'adapte automatiquement.
Dès que ce niveau est lui-même touché, le même processus est relancé.

## Opération lors d'une première connexion

Quand un utilisateur s'enregistre, il est redirigé vers la page décrivant la stratégie.
Pour utiliser l'application, il lui est indiqué qu'il doit se rendre sur la page de configuration.

Sur celle-ci, il pourra renseigner le plus haut local de son compte, 
le montant alloué à son portefeuille et la taille de ses positions.
Il peut également choisir de configurer un palier.

La taille d'une position est au choix :
- un pourcentage du portefeuille (5 % proposé par défaut), recalculé à chaque nouvel ordre : les lignes grandissent avec
  le portefeuille et rétrécissent dans un repli, ce qui ménage la trésorerie lors d'un krach ;
- un montant fixe en euros.

Elle doit permettre d'acheter au moins un LVC. Au-delà de 10 % du portefeuille, elle est déconseillée, mais reste possible.
Contrairement aux autres réglages, elle reste modifiable après le premier achat (voir `docs/MOTEUR.md`, § Taille des lignes).

## Définition du WORKFLOW

Il s'agit de l'ensemble des niveaux calculés de manière automatique, par exemple :
- entrypoint
- upper range
- buy limit
- buy target
- sell target

## Définition de l'entrypoint

Il s'agit du point d'entrée d'un trade, correspondant à la buy limit de la première ligne d'un cycle d'achat.
Il constitue la référence pour toutes les lignes d'un même cycle d'achat.

Le principe de la stratégie consistant à encadrer constamment le dernier cours du CAC,
l'**entrypoint** se trouve nécessairement sous ce dernier cours, 
la borne haute étant représentée par l'**upper range**.

### Cas particulier d'une position ouverte hors workflow

L'application permet de lancer un trade en cliquant sur le bouton **Ajouter une position**.
L'**entrypoint** de cette position est égale au prix d'achat saisi.

Cet **entrypoint** pouvant se situer hors des bornes encadrant le dernier cours du CAC, 
il n'est pas considéré comme dernier **entrypoint** *actif*.

Seuls les **entrypoint** calculés par le **workflow** sont déclarés *actif* par défaut.
Pour ceux déclarés manuellement, une case dans le formulaire de création pourra être cochée.

## Définition d'une position

On entend par *position* l'ouverture d'un cycle d'achat de trois lignes, prises à chaque variation de -2 %.

Le cycle de vie d'une position a trois états :

- isWaiting : sa buyLimit n'a pas été touchée
- isRunning : sa buyLimit a été touchée, mais pas encore sa SellTarget
- isSold : sa buyTarget a été touchée

## Définition d'une ligne

 On entend par *ligne* l'achat de LVC pour un montant de 750 €.

## Seuil d'achat

On fixe le niveau d'achat de la première ligne d'une nouvelle position à une baisse de 6 % depuis le dernier plus haut local.

Les écarts entre les trois lignes d'achat étant de 2%, ce seuil permet d'avoir des écarts homogènes entre les différents niveaux.

Lorsque le seuil d'achat est touché, donc à l'achat de la première ligne, ce seuil devient le nouveau plus haut.
À partir de ce plus haut, une nouvelle limite d'achat est calculée 6% plus bas, 
avec des achats sur trois niveaux séparés de 2%.

En outre, lorsque la première position d'un cycle d'achat passe en isRunning, 
la buyLimit des autres positions de ce cycle, exprimée sur le sous-jacent, est figée.
Seule sa conversion en prix du véhicule peut encore être actualisée (voir « Ordres d'achat chez le courtier »).

Lorsque la SellTarget d'une position est touchée, toutes les positions isWaiting appartenant au même cycle d'achat sont supprimées.
Les positions isRunning attendront que leur SellTarget soit touchées.

## Ordres d'achat chez le courtier

Le sous-jacent (CAC, Nasdaq...) fixe les seuils d'achat. Chaque seuil est converti en une limite sur le véhicule (LVC, LQQ...),
à saisir à l'avance chez le courtier :

**limite = clôture du véhicule x (1 + levier x écart en % entre la clôture du sous-jacent et le seuil)**

Par exemple, avec un CAC à 8 000, un LVC à 22 € et un seuil à 7 520 (-6 %), la limite est de 22 x (1 - 2 x 6 %) = 19,36 €.

L'achat a lieu quand le véhicule atteint sa limite, à ce prix ou à l'ouverture si elle est plus basse.
Si la trésorerie est insuffisante, l'achat n'a pas lieu et l'ordre reste en attente.

Les limites sont recalculées après chaque clôture. Un ordre en attente est à modifier, pour la séance suivante, dans deux cas :
- le sous-jacent a atteint un nouveau plus haut, ce qui remonte les seuils ;
- la limite recalculée s'écarte d'au moins 1 % de celle de l'ordre, à cause de la dérive du levier quotidien.

Si le sous-jacent atteint environ le double du seuil d'un vieil ordre (avec un levier 2), la formule donne une limite nulle ou
négative. L'ordre reste alors tel quel, et il est de nouveau recalculé si le sous-jacent redescend.

Le prix d'exécution réel peut être saisi après coup : il remplace le prix enregistré et recalcule la cible de revente.

## Trade

On entend par *trade* l'achat d'une ou plusieurs lignes en rapport avec un plus haut. 
Un trade peut donc comporter jusqu'à trois lignes.
Un trade est clôturé à la revente de la dernière de ces lignes.

## Trades multiples

Chaque *trade* étant lié à un plus haut particulier, 
et chaque entrée dans un *trade* se caractérisant par la définition d'un nouveau plus haut avec ses lignes, 
plusieurs *trades* peuvent coexister.

Lorsque la première ligne d'un nouveau cycle est achetée, les ordres encore **en attente** des cycles précédents sont supprimés.
Comme un cycle en attente suit les hausses, ses niveaux peuvent en effet rejoindre ceux de ces ordres : on évite ainsi de cumuler
des achats sur des niveaux équivalents. Les lignes déjà achetées sont conservées jusqu'à leur revente.

## Seuil de revente

Une fois achetée, une ligne suit le cours de son propre véhicule, indépendamment du sous-jacent.

Sa cible de revente est fixée à l'achat et ne change plus : **prix d'achat réel x (1 + 10 % x levier)**, 10 % étant la valeur par défaut.
Par exemple, pour un achat à 20 € :
- LVC (levier 2) : cible à 24 € (+20 %)
- ETF sans levier : cible à 22 € (+10 %)

La ligne est vendue à sa cible, ou à l'ouverture si le cours ouvre au-dessus. La vente reste soumise à la phase en cours.
Les lignes CORE n'ont pas de cible de revente.

## Revente par phase

La cible de revente est fixée à l'achat, mais **la phase est déterminée au moment de la vente**, d'après l'exposition du jour.
Une ligne achetée en phase 2 peut ainsi être vendue selon les règles de la phase 3.
Une ligne de trading dont la cible est atteinte en phase 1 (après un apport, par exemple) est conservée. Elle pourra être vendue plus tard si la cible est atteinte dans une autre phase.

Quatre phases de revente sont possibles en fonction de l'exposition du portefeuille :
- phase 1 (exposition < 25 %) : pas de revente. Il s'agit de la phase d'investissement CORE.
- phase 2 (25 % < exposition < 50 %) : la revente vise à récupérer le capital mobilisé. La plus-value reste investie : les parts non vendues deviennent CORE, quelle que soit la part déjà atteinte par le CORE.
- phase 3 (50 % < exposition < 75 %) : la revente concerne la quantité de LVC achetés. On récupère donc la plus-value.
- phase 4 (75 % < exposition) : La revente d'une ligne est identique à la phase 3, au besoin complétée de positions CORE pour ramener l'exposition sous 75 %. 

## Lignes CORE

Les lignes CORE sont conservées à long terme. Le CORE se constitue de deux façons :
- **à l'achat** : une ligne est CORE si le CORE vaut moins de 25 % du portefeuille. Le choix est fait à l'ouverture du cycle, 
puis revérifié au moment de l'achat : une ligne prévue CORE devient une ligne de trading si les 25 % sont déjà atteints.
- **à la vente en phase 2** : les parts non vendues deviennent toujours CORE, même au-delà de 25 %. 
On ne récupère que le capital, pour continuer à accumuler.

Le CORE n'est vendu qu'en phase 4, ou manuellement.

## Plus haut local

On entend par *plus haut local* la cotation la plus élevée atteinte par le CAC depuis la dernière prise de position si elle existe.

Si cette dernière n'existe pas, on pourra fixer le plus haut local original au plus haut atteint lors de la dernière cotation disponible.

Une autre solution pourra consister à la saisir directement dans un formulaire de l'interface, de manière à la fois plus arbitraire et plus fine.

## Simulation sur le passé

La page Performance applique la stratégie depuis le 1er janvier de chaque année, de 2018 à aujourd'hui, avec 10 000 €, le LVC
et des lignes de 5 % du portefeuille, et la compare au CAC 40 et au LVC conservés. Fonctionnement, test de parité et cache :
`docs/MOTEUR.md`, section « Simulation de la stratégie ».

## Evolutions possibles

On pourra affiner le niveau d'achat initial à l'aide du RSI. On pourra, par exemple, conditionner le LAST_HIGH à un RSI > 65.
Autrement dit, on pourrait attendre un RSI J > 65 pour confirmer un LAST_HIGH et donc lancer les ordres sur la BUY_LIMIT.

## Utilisation de plusieurs véhicules d'investissement

Une évolution possible serait d'utiliser la stratégie sur plusieurs véhicules au sein d'un même portefeuille.
Il faudrait alors simplement calculer les taux des différentes phases sur une fraction du portefeuille global : 
50% pour 2 véhicules, 33% pour trois, et ainsi de suite.
Il faudra simplement veiller à ce que la taille d'une position permette la prise de positions par cycle 
(idéalement 3 positions par trade et a minima 3 trades). Viser 10% du PF par position me semble équilibré.
