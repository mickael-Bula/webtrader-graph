# Base de données de test

Les tests utilisent une base PostgreSQL 16 locale, lancée par Docker. Ils ne touchent jamais à la base de développement.

## En bref

| Action | Commande |
|---|---|
| Démarrer la base et jouer les migrations | `composer test:db` |
| Lancer tous les tests | `bin/phpunit` |
| Lancer un seul fichier | `bin/phpunit tests/Functional/HomeControllerTest.php` |
| Lancer les tests dont le nom contient un mot | `bin/phpunit --filter accueil` |
| Voir si la base tourne | `docker compose ps database_test` |
| Arrêter la base | `docker compose stop database_test` |
| Arrêter la base et supprimer son conteneur | `docker compose rm --stop --force database_test` |

Toutes ces commandes se lancent à la racine du projet, Docker étant démarré.

## Tests JavaScript

Le calcul des indicateurs (RSI, MACD) est testé avec le lanceur intégré de Node, sans dépendance ni base de données. PHPUnit ne les exécute pas : il faut les lancer à la main.

| Action | Commande |
|---|---|
| Lancer les tests JavaScript | `node --test 'tests/JavaScript/*.test.mjs'` |
| Régénérer la fixture du RSI | `node tests/JavaScript/generate-rsi-reference.mjs` |
| Régénérer la fixture du MACD | `node tests/JavaScript/generate-macd-reference.mjs` |

Les fixtures sont produites par des générateurs écrits indépendamment du code de production. Il ne s'agit pas de valeurs publiées par un tiers.

## Démarrer

```bash
composer test:db
```

Ce script, défini dans `composer.json`, enchaîne deux commandes :

1. `docker compose up --detach --wait database_test` démarre la base et attend qu'elle soit prête ;
2. `php bin/console doctrine:migrations:migrate --env=test --no-interaction` y joue les migrations.

On peut le relancer sans risque : si tout est à jour, il ne fait rien. Il est nécessaire :
- avant la première exécution des tests ;
- après un arrêt de la base, ou un redémarrage de Docker ou de l'ordinateur ;
- après l'ajout d'une migration.

## Arrêter

```bash
docker compose stop database_test
```

La base est stockée en mémoire : **l'arrêter efface son contenu**. C'est sans conséquence, `composer test:db` la recrée.
Elle peut aussi rester allumée entre deux séances de tests.

## Fonctionnement

- **Le service Docker** `database_test` est déclaré dans `compose.override.yaml`.
- **La connexion** est définie dans `.env.test`. Les identifiants ne servent qu'à cette base locale, ils peuvent donc être commités. `.env.local`, qui pointe vers la base de développement, n'est pas lu pendant les tests.
- **Le nom de la base** est `webtrader_graph_test` : Doctrine ajoute le suffixe `_test` (`config/packages/doctrine.yaml`).
- **L'isolation** est assurée par `dama/doctrine-test-bundle` : chaque test s'exécute dans une transaction, annulée à la fin. Aucune donnée n'est conservée d'un test à l'autre.
- **Le schéma** vient des migrations. Ne pas utiliser `doctrine:schema:create`, qui ne crée pas les contraintes `CHECK`.

## Consulter la base

```bash
docker compose exec database_test psql -U test webtrader_graph_test
```

Ou depuis PhpStorm / DataGrip : hôte `127.0.0.1`, port `54329`, base `webtrader_graph_test`, utilisateur et mot de passe `test`.
Les tables sont normalement vides, puisque les tests annulent leurs écritures.

## En cas de problème

| Message | Cause | Solution |
|---|---|---|
| `Connection refused` sur le port 54329 | La base est arrêtée | `composer test:db` |
| `relation "…" does not exist` | Les migrations n'ont pas été jouées | `composer test:db` |
| `Cannot connect to the Docker daemon` | Docker est arrêté | Démarrer Docker, puis `composer test:db` |
| `port is already allocated` | Le port 54329 est déjà pris | Changer le port dans `compose.override.yaml` **et** dans `.env.test` |
| Migration en échec ou schéma incohérent | Une migration a été modifiée après avoir été jouée | `docker compose rm --stop --force database_test`, puis `composer test:db` |
