# Mise en production

Points à traiter avant de rendre l'application accessible en dehors du poste de développement.

| Point | État |
|---|---|
| Fermer l'inscription | Fait |
| Créer un compte sans l'inscription | À faire |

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

À faire : une commande `app:user:create`, qui demande l'email et le mot de passe.
