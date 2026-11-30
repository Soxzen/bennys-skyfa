# Guide d'installation — Site du Benny's

Ce guide explique comment mettre le site en ligne gratuitement sur **Vercel** (le site) avec une base de données **Supabase**, étape par étape. Compte environ 30 minutes.

À la fin, le site sera accessible à une adresse du type `https://bennys.vercel.app`, et seuls les membres du serveur Discord du Benny's pourront s'y connecter.

---

## Ce qu'il te faut

- Le **dossier du site** (celui qui contient `index.php`, `vercel.json`, `app`, `api`, `install`…).
- Un **compte GitHub** (gratuit) : Vercel récupère le site depuis un dépôt GitHub **privé**.
- Un **compte Discord** qui est sur le serveur du Benny's. Le premier compte qui se connecte au site devient super-administrateur : fais l'installation avec le compte du patron (ou de la personne qui gérera le site).
- Un bloc-notes pour garder les informations au fur et à mesure.

| À noter | Exemple | Où on le trouve |
| --- | --- | --- |
| Chaîne de connexion Supabase | `postgresql://postgres.abcd…:MOTDEPASSE@aws-0-eu-west-3.pooler.supabase.com:5432/postgres` | Étape 1 |
| Adresse du site | `https://bennys.vercel.app` | Étape 3 |
| Discord : ID client, secret client | `1573…`, `zcCg…` | Étape 4 |
| Discord : ID du serveur du Benny's | `1573…` | Étape 4 |

> **Le mot de passe de la base et le secret client Discord sont des secrets.** Ne les poste jamais sur Discord, dans une capture d'écran, ni dans le dépôt GitHub.

---

## Étape 1 — Créer la base Supabase

1. Va sur **supabase.com**, crée un compte (gratuit), puis **New project**.
   - *Name* : `bennys` ;
   - *Database Password* : clique sur **Generate a password** et **note-le** (il ne sera plus affiché) ;
   - *Region* : **West EU (Paris)** si elle est proposée, sinon la plus proche (Francfort, Londres…).
2. Attends que le projet soit prêt (1 à 2 minutes).
3. Clique sur **Connect** (en haut de la page du projet). Dans la liste, prends la chaîne du **Session pooler** (format *URI*). Elle ressemble à :

   ```
   postgresql://postgres.abcdefgh:[YOUR-PASSWORD]@aws-0-eu-west-3.pooler.supabase.com:5432/postgres
   ```

   Remplace `[YOUR-PASSWORD]` (crochets compris) par le mot de passe de l'étape 1.1, et note la chaîne complète.

   > Prends bien le **pooler** et pas la *Direct connection* : Vercel ne sait pas joindre l'adresse directe de Supabase.
   > Si le mot de passe contient des caractères spéciaux (`@`, `:`, `/`, `#`, `%`…), génère-en un autre sans ces caractères (Project Settings → Database → Reset database password).

Pas besoin de créer les tables : le site s'en charge à l'étape 5.

**Conseil de sécurité** : le site n'utilise pas l'API web de Supabase. Tu peux la couper dans **Project Settings → Data API** (désactive *Enable Data API*). Les tables sont de toute façon protégées (sécurité par ligne activée sans aucune règle).

## Étape 2 — Mettre le site sur GitHub

1. Sur **github.com**, crée un **nouveau dépôt privé** (*New repository*, coche **Private**), par exemple `site-bennys`.
2. Envoie le contenu du dossier du site dans ce dépôt. Le plus simple sans ligne de commande : **GitHub Desktop** (gratuit), *Add an existing repository* → choisis le dossier du site → *Publish repository* (en gardant **Keep this code private** coché).

Le fichier `.gitignore` du site empêche d'envoyer `config.php` (la configuration de ton PC). Vérifie quand même qu'il n'apparaît pas dans la liste des fichiers envoyés.

## Étape 3 — Créer le projet Vercel

1. Va sur **vercel.com**, crée un compte avec **Continue with GitHub**.
2. **Add New… → Project**, puis **Import** le dépôt `site-bennys` (autorise Vercel à voir ce dépôt si c'est demandé).
3. Sur l'écran de configuration :
   - *Framework Preset* : **Other** ;
   - ne touche ni à *Build Command* ni à *Output Directory* (le fichier `vercel.json` du site s'occupe de tout).
4. Ouvre **Environment Variables** et ajoute les variables du tableau ci-dessous. Tu peux le faire maintenant ou après l'étape 4 (il faudra alors redéployer).
5. Clique sur **Deploy**. Au bout d'une minute, Vercel affiche l'adresse du site (ex. `https://site-bennys.vercel.app`). Note-la : c'est l'**adresse du site**. Tu peux la changer dans **Settings → Domains** (ex. `bennys.vercel.app` si le nom est libre).

| Variable | Obligatoire | Valeur |
| --- | --- | --- |
| `DATABASE_URL` | oui | La chaîne de connexion Supabase de l'étape 1.3, mot de passe compris |
| `DISCORD_CLIENT_ID` | oui | ID client de l'application Discord (étape 4) |
| `DISCORD_CLIENT_SECRET` | oui | Secret client de l'application Discord (étape 4) |
| `DISCORD_GUILD_ID` | oui | ID du serveur Discord du Benny's (étape 4) |
| `SITE_URL` | conseillé | L'adresse du site, **sans `/` à la fin** (ex. `https://bennys.vercel.app`). Par défaut : l'adresse de production Vercel |
| `APP_TIMEZONE` | non | Fuseau horaire. Par défaut `Europe/Paris` |
| `APP_KEY` | non | Une longue suite de caractères au hasard (64 conseillés) |
| `APP_DEBUG` | non | `1` pour afficher le détail des erreurs. À laisser vide en temps normal |

> **Après chaque changement de variable, il faut redéployer** : onglet **Deployments**, menu `…` du dernier déploiement → **Redeploy**.

Le fichier `vercel.json` place le site dans la région **Paris** (`cdg1`). Si ta base Supabase est ailleurs (ex. Francfort), mets la région Vercel la plus proche dans `vercel.json` (`fra1` pour Francfort, `lhr1` pour Londres) : le site sera plus rapide.

## Étape 4 — Créer l'application Discord

Le site se connecte avec Discord. Il faut une simple « application » Discord, **sans bot** et sans aucun droit sur le serveur.

1. Va sur **discord.com/developers/applications** (connecté avec ton compte Discord) et clique sur **New Application**. Nom : `Site Benny's` (c'est ce nom que les employés verront au moment de se connecter). Accepte les conditions.
2. Dans le menu de gauche, ouvre **OAuth2** :
   - copie l'**ID client** (*Client ID*) ;
   - clique sur **Reset Secret** pour afficher le **secret client** (*Client Secret*), puis copie-le. Il ne s'affiche qu'une fois : si tu le perds, refais **Reset Secret** (l'ancien ne marchera plus et il faudra mettre le nouveau dans Vercel).
3. Toujours dans **OAuth2**, rubrique **Redirects**, clique sur **Add Redirect** et colle **exactement** l'adresse du site suivie de `/auth/callback.php` :

   ```
   https://bennys.vercel.app/auth/callback.php
   ```

   Clique sur **Save Changes**. Une seule lettre de différence (http au lieu de https, un `/` en trop, un autre domaine) et la connexion sera refusée.
4. **ID du serveur du Benny's** : dans l'application Discord, **Paramètres utilisateur → Avancés → Mode développeur** (active-le). Puis clic droit sur l'icône du serveur du Benny's → **Copier l'identifiant du serveur**.

Reporte ces trois valeurs dans les variables Vercel (`DISCORD_CLIENT_ID`, `DISCORD_CLIENT_SECRET`, `DISCORD_GUILD_ID`), puis **redéploie**.

> Pour le développement en local (Laragon), ajoute une deuxième adresse de redirection dans la même application : `http://bennys.test/auth/callback.php` (ou l'adresse locale que tu utilises).

## Étape 5 — Lancer l'assistant d'installation

Ouvre l'adresse du site. Tant que l'installation n'est pas terminée, tu arrives sur l'**assistant**.

1. **Variables d'environnement** : l'assistant affiche la liste des variables, avec une coche verte pour chacune. S'il en manque une, ajoute-la dans Vercel et redéploie, puis clique sur **Vérifier à nouveau**. L'assistant rappelle aussi l'adresse de redirection Discord exacte à utiliser.
2. **Création des tables** : un clic. Le site crée les tables et les réglages de départ (grades, pôles, créneaux, zones…). Si une erreur survient, rien n'est créé à moitié : corrige et recommence.
3. **Premier administrateur** : clique sur **Se connecter avec Discord** avec le compte qui doit gérer le site. Il devient **super-administrateur** (il a tous les droits, sans dossier d'inscription) et l'assistant **se verrouille** : plus personne ne peut le relancer depuis le navigateur.

## Étape 6 — Premiers réglages

Une fois connecté :

1. **Réglages → Grades, Pôles, Créneaux, Garage et pointeuse** : vérifie les valeurs de départ (elles suivent le cahier des charges) et ajoute les photos des stands.
2. **Réglages → Permissions** : ajuste ce que chaque grade peut faire. Patron et Co-Patron ont tout par défaut.
3. **Réglages → Import Notion** : importe la table des employés depuis l'export CSV de Notion (voir le guide d'utilisation).
4. **Compta → Démarrer la compta** : indique le début de la première semaine et le **solde du compte en jeu** à ce moment-là. Les anciennes semaines du Google Sheet ne sont pas reprises.
5. Si tu as essayé les **données de test**, supprime-les : **Réglages → Données de test → Supprimer les données de test**.
6. Donne l'adresse du site aux employés. À leur première connexion, ils remplissent leur dossier, qu'un gradé valide.

Aucune tâche planifiée (cron) n'est nécessaire.

---

## Mettre à jour le site plus tard

Envoie la nouvelle version sur GitHub (GitHub Desktop : *Commit* puis *Push*). **Vercel redéploie tout seul** en une minute. Les données restent dans Supabase. Si la nouvelle version ajoute des colonnes, le site met la base à jour tout seul au premier chargement : aucune requête SQL à lancer.

**Sauvegardes** : l'offre gratuite de Supabase ne garde pas de sauvegarde téléchargeable. Pense à exporter la compta en PDF à chaque clôture. Pour une copie complète de la base, utilise `pg_dump` avec la chaîne de connexion (ou passe à une offre payante de Supabase, qui fait des sauvegardes quotidiennes).

## Limites des offres gratuites

- **Supabase** met en pause un projet gratuit resté **7 jours sans aucune visite**. Il suffit alors de le relancer depuis le tableau de bord Supabase (*Restore project*). Un site utilisé tous les jours n'est pas concerné.
- **Vercel** (offre Hobby) limite le nombre d'appels au site par mois. La page Garage interroge le serveur toutes les quelques secondes **tant qu'elle est affichée à l'écran** (elle s'arrête quand l'onglet est caché). Si Vercel signale une consommation trop forte, augmente l'intervalle dans **Réglages → Garage et pointeuse**.

## Problèmes fréquents

| Ce que tu vois | Cause probable | Solution |
| --- | --- | --- |
| Discord affiche « Invalid OAuth2 redirect_uri » | L'adresse de redirection ne correspond pas exactement | Étape 4.3 : elle doit être l'adresse du site + `/auth/callback.php`, en `https`. Vérifie aussi `SITE_URL` dans Vercel (sans `/` à la fin). |
| « Ce site est réservé aux membres du serveur Discord du Benny's » | Mauvais ID de serveur, ou la personne n'est pas sur le serveur | Vérifie `DISCORD_GUILD_ID` (étape 4.4), puis redéploie. |
| « Base de données injoignable » | Mauvaise chaîne de connexion | Reprends la chaîne du **Session pooler** (étape 1.3), avec le bon mot de passe et sans crochets. Vérifie que le projet Supabase n'est pas en pause. |
| Une variable modifiée ne change rien | Vercel n'applique les variables qu'au déploiement suivant | **Deployments → … → Redeploy**. |
| Erreur 500 ou « FUNCTION_INVOCATION_FAILED » | Erreur du site ou base injoignable | Vercel → **Logs** donne le détail. Pour l'afficher à l'écran le temps de comprendre, mets `APP_DEBUG` à `1` et redéploie (puis enlève-le). |
| La connexion Discord a marché mais le site dit « Erreur Discord » | Secret client changé ou mal copié | Refais **Reset Secret** sur Discord et mets le nouveau secret dans `DISCORD_CLIENT_SECRET`, puis redéploie. |
| Page « Configuration Discord incorrecte », ou bandeau rouge « Connexion Discord à vérifier » | ID client, secret ou ID du serveur mal recopié | Le message dit lequel. L'ID client et l'ID du serveur font 17 à 20 chiffres. Le super-administrateur peut toujours se connecter pour voir le bandeau. |
| Le premier administrateur n'est pas la bonne personne | Quelqu'un d'autre s'est connecté en premier | Le super-administrateur peut donner les droits à quelqu'un d'autre (Réglages → Grades externes / Permissions). Pour tout recommencer : dans Supabase, **SQL Editor**, lance `DROP SCHEMA public CASCADE; CREATE SCHEMA public;` puis rouvre le site. **Toutes les données sont alors effacées.** |

---

## Développer en local (Laragon)

Le site tourne aussi sur ton PC, avec Apache (Laragon) et une base **PostgreSQL**.

1. Active l'extension PHP **pdo_pgsql** : **Laragon → Menu → PHP → Extensions → pdo_pgsql**, puis redémarre Laragon.
2. Choisis une base :
   - **le plus simple** : un **second projet Supabase** gratuit (ex. `bennys-dev`), pour ne jamais toucher aux vraies données ;
   - ou un **PostgreSQL installé sur le PC** (version 15 ou plus).
3. Ouvre le site local (ex. `http://bennys.test`) : l'assistant affiche le formulaire de configuration.
   - Supabase : serveur et utilisateur se lisent dans la chaîne du *Session pooler* (`postgres.abcdefgh` @ `aws-0-….pooler.supabase.com`, port `5432`, base `postgres`), connexion chiffrée **Obligatoire** ;
   - PostgreSQL local : `localhost`, port `5432`, l'utilisateur et le mot de passe choisis à l'installation de PostgreSQL. La base est créée si elle n'existe pas.

   L'assistant écrit alors `config.php` sur ton PC. Ce fichier n'est jamais envoyé sur GitHub ni sur Vercel.
4. Si des variables d'environnement `DATABASE_URL` et `DISCORD_*` existent sur la machine, elles passent avant `config.php`.

## Installer ailleurs que sur Vercel

Le site fonctionne aussi sur un hébergement PHP classique. Il faut :

- **PHP 8.1 ou plus**, avec les extensions **PDO PostgreSQL (pdo_pgsql)**, **JSON**, **mbstring** et **cURL** (ou `allow_url_fopen` + OpenSSL) ;
- une base **PostgreSQL 15 ou plus** (Supabase convient) ;
- un serveur **Apache** qui lit les fichiers `.htaccess` (ils interdisent l'accès à `config.php`, `app`, `sql`). Avec **Nginx**, il faut reproduire ces interdictions dans la configuration du serveur ;
- le **HTTPS** (fortement recommandé : la connexion Discord passe par là) ;
- soit le dossier du site **accessible en écriture** pendant l'installation (pour créer `config.php`), soit les **variables d'environnement** décrites à l'étape 3.
