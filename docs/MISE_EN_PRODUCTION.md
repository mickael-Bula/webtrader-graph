# Mise en production

Points à traiter avant de rendre l'application accessible en dehors du poste de développement.

| Point | État |
|---|---|
| Restreindre l'inscription | À faire |

## Restreindre l'inscription

**Limitation actuelle :** toute personne ayant accès à l'application peut créer un compte sur `/inscription`.
L'adresse email n'est pas vérifiée : on peut s'inscrire avec celle de quelqu'un d'autre. C'est sans conséquence en local.

### Solutions possibles

| Solution | Principe | Convient si |
|---|---|---|
| **Fermer l'inscription (conseillé)** | Désactiver `/inscription` par une variable d'environnement et créer les comptes avec une commande | Un seul utilisateur, ou quelques-uns |
| Liste d'emails autorisés | N'accepter que les adresses déclarées dans la configuration, en vérifiant l'email | Quelques utilisateurs qui s'inscrivent eux-mêmes |
| Vérification de l'email | Activer le compte par un lien reçu par email | Inscription ouverte à tous |
| Accès réseau restreint | Placer l'application derrière un VPN ou une authentification du serveur web | Usage privé, sans modifier le code |

### Mettre en place la solution conseillée

1. Ajouter une variable `REGISTRATION_ENABLED` : `1` dans `.env.dev` et `.env.test`, `0` par défaut dans `.env`.
2. Dans `RegistrationController`, renvoyer une erreur 404 si elle vaut `0`.
3. Dans `templates/security/login.html.twig`, masquer le lien « S'inscrire » dans ce cas.
4. Créer une commande `app:user:create`, qui demande l'email et le mot de passe.
5. Tester les deux cas : inscription ouverte et fermée.

Fermer l'inscription ne supprime pas les comptes déjà créés : vérifier la table `app_user` avant la mise en ligne.
