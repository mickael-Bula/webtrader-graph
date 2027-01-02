# Mise en production

Points à traiter avant de rendre l'application accessible en dehors du poste de développement.

| Point | État |
|---|---|
| Fermer l'inscription | Fait |
| Créer un compte sans l'inscription | Fait |
| Remplacer un mot de passe trop court | Commande disponible, à lancer sur chaque compte concerné |
| Limiter les tentatives de connexion | Fait |
| Mettre à jour l'application | À chaque déploiement : voir la [procédure](#mettre-à-jour-lapplication) |
| Exposer l'application par Cloudflare | À faire sur le serveur : suivre la [liste de contrôle](#liste-de-contrôle-avant-louverture) |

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

## Limiter les tentatives de connexion

Réglage : `login_throttling`, dans `config/packages/security.yaml`. Par quart d'heure, 5 échecs pour un même email depuis une même adresse IP, et 25 par adresse IP, tous comptes confondus.
Pour débloquer un compte sans attendre :

```bash
php bin/console cache:pool:clear cache.rate_limiter
```

Derrière Cloudflare, cette limite n'est juste que si le [proxy de confiance](#variables-de-production) est réglé. Sinon, tous les visiteurs ont l'adresse de cloudflared, et n'importe qui peut bloquer la connexion des autres.

## Mettre à jour l'application

Après la mise à jour du code, à la racine du projet et dans cet ordre :

```bash
composer install --no-dev --optimize-autoloader    # vide aussi le cache et construit le CSS
php bin/console asset-map:compile
php bin/console doctrine:migrations:migrate --no-interaction
php bin/console app:instruments:init
php bin/console app:calendar:init
php bin/console app:quotes:import
```

Redémarrer ensuite le service d'automatisation, pour qu'il prenne en compte le nouveau code et les nouveaux horaires (voir [Installer le service](MOTEUR.md#installer-le-service)).

- **Toutes ces commandes peuvent être relancées sans risque** : elles ne créent que ce qui manque, et peuvent donc figurer dans un playbook Ansible.
- **Ne pas sauter les instruments ni l'import.** S'il manque un seul actif, ou ses cours, le dashboard affiche une erreur à la place du graphique, pour tous les actifs.
- **Le premier import d'un instrument remonte à 2015.** Des avertissements sur des séances écartées sont normaux, surtout pour l'EUR/USD (voir [Cotations](COTATIONS.md#or-brent-et-eurusd)).
- **Les cours antérieurs à 2015 s'importent à part**, une seule fois : voir [Historique antérieur à 2015](COTATIONS.md#historique-antérieur-à-2015). Inutile de les ajouter au playbook.
- **Si l'import échoue**, parce que Yahoo ne répond pas, le relancer : les instruments déjà importés ne sont pas perdus.

## Exposer l'application par Cloudflare

```
Navigateur ──HTTPS──> Cloudflare Access ──tunnel──> LXC cloudflared ──HTTP──> LXC WebTrader
                      (emails autorisés)            (vérifie le jeton)        (nginx, PHP-FPM, /connexion)
```

- **Le tunnel seul ne protège pas** : il évite d'ouvrir un port sur la box, mais laisse passer tous les visiteurs. C'est Access qui les filtre.
- **Deux LXC séparés** : si WebTrader est compromis, les identifiants du tunnel ne le sont pas.
- Cloudflare déchiffre le trafic : il peut lire les données échangées. Pour l'éviter, l'alternative est un VPN (WireGuard, Tailscale), sans rien de public.

Valeurs d'exemple, à remplacer : `webtrader.example.com` (nom public), `192.168.1.20` (LXC cloudflared), `192.168.1.30` (LXC WebTrader), `mon-equipe` (nom d'équipe Zero Trust).

### Variables de production

À définir dans `.env.local` sur le serveur, jamais dans un fichier commité :

```dotenv
APP_ENV=prod
APP_SECRET=<valeur propre à la production>
DATABASE_URL=<connexion à la base de production>
DEFAULT_URI=https://webtrader.example.com

# Seul cloudflared peut annoncer l'adresse IP du visiteur et l'usage de HTTPS
SYMFONY_TRUSTED_PROXIES=192.168.1.20
SYMFONY_TRUSTED_HEADERS=x-forwarded-for,x-forwarded-proto
SYMFONY_TRUSTED_HOSTS='^webtrader\.example\.com$'
```

- `APP_SECRET` : le générer avec `php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'`.
- `SYMFONY_TRUSTED_PROXIES` : l'adresse exacte de cloudflared, qui doit donc être fixe. Ne pas mettre tout le réseau local : chaque machine pourrait se faire passer pour n'importe quelle adresse IP.
- Sans ces réglages, Symfony se croit en HTTP : le cookie de session n'est pas marqué `Secure`, et certaines redirections partent en `http://`.
- `SYMFONY_TRUSTED_HOSTS` : une requête adressée à un autre nom, ou à l'adresse IP, reçoit une erreur 400.

Après une modification : `php bin/console cache:clear`.

### Serveur web

Configuration nginx, avec PHP-FPM dans le même LXC. Seul le dossier `public/` est servi.

```nginx
# Refuse les requêtes qui n'utilisent pas le nom public
server {
    listen 80 default_server;
    return 444;
}

server {
    listen 80;
    server_name webtrader.example.com;
    root /var/www/webtrader/public;

    location / {
        try_files $uri /index.php$is_args$args;
    }

    location ~ ^/index\.php(/|$) {
        fastcgi_pass unix:/run/php/php8.4-fpm.sock;
        fastcgi_split_path_info ^(.+\.php)(/.*)$;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        fastcgi_param DOCUMENT_ROOT $realpath_root;
        internal;
    }

    location ~ \.php$ {
        return 404;
    }
}
```

Adapter le chemin du projet et la version de PHP dans le nom du socket.

### Cloudflare Access

À faire **avant** de publier le nom dans le tunnel : sans application Access, le site publié est ouvert à tout Internet.

1. **Méthode de connexion** : dans Zero Trust, *Integrations* > *Identity providers* > *Add new identity provider* > *One-time PIN*. Un code valable 10 minutes est envoyé par email. La boîte email devient alors la clé d'entrée : la protéger par une double authentification.
2. **Application** : *Access controls* > *Applications* > *Create new application* > *Self-hosted and private* > *Add public hostname*, avec `webtrader.example.com`, sans chemin, pour couvrir tout le site.
3. **Règle** : une seule règle *Allow*, avec *Emails* et les adresses autorisées. Pas de règle *Bypass*, ni *Everyone*.
4. **Étiquette AUD** de l'application : la noter pour l'étape suivante.

Quand la session Access expire, l'enregistrement d'un tracé peut échouer : recharger la page pour se reconnecter.

### Tunnel

Service à publier : `http://192.168.1.30:80`. Ne pas modifier l'en-tête `Host` (*HTTP Host Header*), que nginx et Symfony contrôlent.

*Protect with Access* fait vérifier le jeton Access par cloudflared : une requête sans jeton valide est rejetée, même si l'application Access est supprimée ou mal réglée.

**Tunnel géré depuis le tableau de bord :** *Networking* > *Tunnels* > le tunnel > *Routes* > *Edit route* > *Additional application settings* > *Protect with Access*.

**Tunnel géré par `config.yml` :**

```yaml
ingress:
  - hostname: webtrader.example.com
    service: http://192.168.1.30:80
    originRequest:
      access:
        required: true
        teamName: mon-equipe
        audTag:
          - <étiquette AUD de l'application>
  - service: http_status:404
```

### Pare-feu Proxmox

| LXC | Sens | Autoriser |
|---|---|---|
| WebTrader | Entrée | Port 80 depuis `192.168.1.20` seulement ; SSH depuis le poste d'administration |
| WebTrader | Sortie | DNS et HTTPS (cotations, mises à jour) |
| cloudflared | Entrée | SSH depuis le poste d'administration |
| cloudflared | Sortie | DNS ; port 7844 en TCP et UDP, et HTTPS vers Internet ; port 80 vers `192.168.1.30` |

Refuser le reste, en particulier l'accès de cloudflared aux autres machines du réseau local. Si le tunnel publie déjà d'autres services, garder leurs autorisations.
PostgreSQL (5432) n'est jamais publié : ni dans le tunnel, ni sur le réseau local.

### Liste de contrôle avant l'ouverture

Sur le serveur :

- [ ] `php bin/console about` affiche l'environnement `prod` et le mode debug à `false`.
- [ ] `composer audit` ne signale aucune alerte.
- [ ] La table `app_user` ne contient que les comptes attendus, tous avec un mot de passe de 12 caractères au moins.
- [ ] Depuis une autre machine du réseau local, les ports 80 et 5432 de WebTrader ne répondent pas.

Depuis l'extérieur (téléphone en 4G, navigation privée) :

- [ ] `https://webtrader.example.com` affiche la page de Cloudflare Access, pas celle de WebTrader.
- [ ] Une adresse email non autorisée ne reçoit pas de code.
- [ ] Après Access, `/connexion` s'affiche, tandis que `/inscription` et `/_profiler` renvoient une erreur 404.
- [ ] Après la connexion, l'adresse reste en `https://` et le cookie de session est marqué `Secure` (outils du navigateur).
- [ ] Après 5 échecs depuis le téléphone en 4G, la connexion reste possible depuis un autre réseau. Sinon, le proxy de confiance est mal réglé.

Ensuite, relancer `composer audit` régulièrement et installer les correctifs.

### Documentation de Cloudflare

- [Publier une application](https://developers.cloudflare.com/cloudflare-one/access-controls/applications/http-apps/self-hosted-public-app/)
- [Code reçu par email](https://developers.cloudflare.com/cloudflare-one/integrations/identity-providers/one-time-pin/)
- [Paramètres du tunnel, dont *Protect with Access*](https://developers.cloudflare.com/cloudflare-one/networks/connectors/cloudflare-tunnel/configure-tunnels/cloudflared-parameters/origin-parameters/)
- [Vérification du jeton et étiquette AUD](https://developers.cloudflare.com/cloudflare-one/access-controls/applications/http-apps/authorization-cookie/validating-json/)
- [Ports à ouvrir](https://developers.cloudflare.com/cloudflare-one/networks/connectors/cloudflare-tunnel/configure-tunnels/tunnel-with-firewall/)
