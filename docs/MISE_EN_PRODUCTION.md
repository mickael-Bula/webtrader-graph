# Mise en production

Points à traiter avant de rendre l'application accessible en dehors du poste de développement.

| Point | État |
|---|---|
| Fermer l'inscription | Fait |
| Créer un compte sans l'inscription | Fait |
| Remplacer un mot de passe trop court | Commande disponible, à lancer sur chaque compte concerné |

## Fermer l'inscription

L'inscription est fermée par défaut : `/inscription` renvoie une erreur 404 et la page de connexion ne propose plus le lien « S'inscrire ».
La variable `REGISTRATION_ENABLED` règle ce comportement :

| Environnement | Fichier | Valeur |
|---|---|---|
| Production | `.env` | `0` |
| Développement | `.env.dev` | `1` |
| Tests | `.env.test` | `1` |

En production, il n'y a rien à régler, à condition que `APP_ENV` vaille `prod` : avec `dev`, `.env.dev` rouvre l'inscription.

Pour essayer l'inscription fermée en développement, mettre `REGISTRATION_ENABLED=0` dans `.env.dev.local`.
Dans `.env.local`, la valeur serait ignorée : Symfony charge `.env.dev` après ce fichier.

L'adresse email n'est pas vérifiée à l'inscription : ne pas rouvrir celle-ci sur une application accessible à d'autres.

Fermer l'inscription ne supprime pas les comptes déjà créés : vérifier la table `app_user` avant la mise en ligne.

## Créer un compte sans l'inscription

```bash
php bin/console app:user:create
```

La commande demande l'email, puis le mot de passe deux fois, en saisie masquée. Les règles sont celles du formulaire d'inscription (`src/Validator/AccountPassword.php`) : 12 caractères au moins.
Elle refuse de tourner sans terminal, et n'accepte pas le mot de passe en argument : il resterait dans l'historique du shell.

## Remplacer un mot de passe

```bash
php bin/console app:user:password
```

La commande demande l'email du compte, puis le nouveau mot de passe deux fois, avec les mêmes règles qu'à la création.
Elle ne demande pas l'ancien : elle sert aussi en cas d'oubli, et l'accès au serveur suffit pour la lancer.
Les sessions ouvertes de ce compte sont déconnectées.

Un mot de passe de moins de 12 caractères, créé avant cette règle, reste accepté à la connexion : le remplacer avant la mise en ligne.
