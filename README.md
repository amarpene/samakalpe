# samakalpè

Application de gestion des finances personnelles en français, avec un frontend React/TypeScript, une API Symfony et PostgreSQL.

## Démarrage avec Docker

Prérequis : Docker Desktop avec Docker Compose.

Depuis la racine du projet :

```powershell
docker compose up --build
```

Ouvrir [http://localhost:5173](http://localhost:5173), puis créer un compte. L’API est disponible sur `http://localhost:8000/api/v1/health`.

Les services exposés sont le frontend Vite (`5173`), Symfony (`8000`) et PostgreSQL (`5432`). Les données PostgreSQL persistent dans le volume `finora-postgres`. Les identifiants de base de données du compose sont réservés au développement local : ne pas les réutiliser en production.

Arrêt :

```powershell
docker compose down
```

Pour repartir avec une base vide, supprimer explicitement le volume de développement :

```powershell
docker compose down --volumes
```

## Démarrage local sans conteneur applicatif

Prérequis : PHP 8.4+, Composer, Node.js 22+ et Docker Desktop (pour PostgreSQL).

Terminal 1 — base de données :

```powershell
docker compose up -d database
```

Terminal 2 — API :

```powershell
Set-Location backend
Copy-Item .env.example .env.local
composer install
php bin/console doctrine:migrations:migrate --no-interaction
php -S 127.0.0.1:8000 -t public public/index.php
```

Terminal 3 — interface :

```powershell
Set-Location frontend
npm ci
npm run dev
```

L’application locale est disponible sur `http://localhost:5173`. Le proxy Vite transmet `/api` à Symfony. Le fichier `backend/.env.local` reste local et doit contenir un secret `APP_SECRET` dédié ainsi que `OPEN_EXCHANGE_RATES_APP_ID` avec une clé Open Exchange Rates. Pour Docker Compose, définissez `OPEN_EXCHANGE_RATES_APP_ID` dans l’environnement ou dans le fichier `.env` à la racine du dépôt.

## Fonctionnalités déjà opérationnelles

- Inscription, connexion et déconnexion par session HTTP sécurisée et jeton CSRF.
- Isolation des comptes et données par utilisateur.
- Comptes financiers en euros et calcul des soldes en centimes, avec suppression définitive des données liées.
- Recettes et dépenses avec catégorie, recherche, filtres et suppression logique.
- Synthèse mensuelle, flux des six derniers mois, répartition des dépenses et historique récent.
- Analyse financière intelligente locale : indicateurs avancés, habitudes de dépenses, anomalies, recommandations et prévision de solde à trois mois.
- Assistant conversationnel Claude (Anthropic) utilisant les données financières de l’utilisateur, avec filtrage optionnel par compte.
- Budgets périodiques rattachés à un compte et progression par rapport aux dépenses de ce compte.
- Objectifs d’épargne, versements et retraits transférés entre objectifs et comptes, sans les compter comme des dépenses.
- Catégories personnalisables et thèmes avec synthèse des recettes/dépenses associées.
- Exports CSV, JSON et PDF.
- Réinitialisation de mot de passe et notifications par e-mail via le relais SMTP Brevo.
- Notifications visibles dans l’application lors de la création d’un compte et d’une opération, avec compteur de non-lues et marquage comme lu.
- Interface responsive, thème clair/sombre et formulaires validés.
- Préférences utilisateur de devise et de langue (français, anglais, espagnol), avec conversion des montants affichés depuis l’euro et formats régionaux adaptés.
- Liste des devises et taux de change Open Exchange Rates, utilisés dans les paramètres, le convertisseur et l’affichage des montants.
- Connexion de comptes bancaires via Bridge, avec import et synchronisation des comptes et opérations.
- Migrations PostgreSQL versionnées.

Pour activer Bridge, renseignez `BRIDGE_CLIENT_ID` et `BRIDGE_CLIENT_SECRET` dans `backend/.env.local` (ou dans les variables d’environnement du déploiement), puis appliquez les migrations PostgreSQL. La redirection après connexion utilise l’origine du frontend qui appelle l’API ; `APP_FRONTEND_URL` reste le repli lorsque l’en-tête `Origin` est absent. Bridge revient sur `/?bridge=connected` afin de ne pas dépendre d’une route serveur `/accounts`, puis le frontend effectue une navigation client vers la page des comptes. Après le retour de Bridge, l’application demande à l’utilisateur de choisir un compte parmi ceux dont l’accès est activé ; seules les opérations de ce compte sont synchronisées. Lors de cette synchronisation, l’application récupère aussi la taxonomie de catégories Bridge (`GET /v3/aggregation/categories`) dans la langue du profil, puis associe les catégories fournies avec les opérations. Bridge doit activer cette fonctionnalité pour les identifiants de l’intégration ; si elle ne l’est pas, les opérations restent importées et un avertissement permet à l’utilisateur de les catégoriser manuellement. Les catégories Bridge sont disponibles en plus des catégories que l’utilisateur peut créer lui-même. Une catégorie choisie manuellement sur une opération importée est conservée lors des synchronisations suivantes. Le solde des comptes Bridge part de zéro et évolue selon les opérations et mouvements comptabilisés, sans être recalé sur le solde courant renvoyé par Bridge. Il représente donc le flux de l’historique fourni par Bridge, pas nécessairement le solde bancaire réel si cet historique est incomplet. Les soldes initiaux synthétiques des comptes Bridge existants sont remis à zéro par migration ; les comptes Bridge n’acceptent ensuite plus de solde initial manuel. Les transferts internes sont exclus des indicateurs de revenus et dépenses. Avant une mise en production, configurez des identifiants et un secret dédiés, le HTTPS et une stratégie de sauvegarde PostgreSQL.

## API principale

Préfixe : `/api/v1`

| Méthode | Route | Usage |
|---|---|---|
| `GET` | `/health` | Vérification de l’API |
| `POST` | `/banking/connect` | Créer une session Bridge pour connecter ou gérer une banque |
| `GET` | `/banking/accounts` | Lister les comptes Bridge autorisés à importer |
| `POST` | `/banking/sync` | Synchroniser le compte Bridge fourni dans `accountId` et ses opérations |
| `GET` | `/auth/csrf` | Jeton CSRF de session |
| `POST` | `/auth/register` | Création d’un compte utilisateur |
| `POST` | `/auth/login` | Connexion par session |
| `POST` | `/auth/logout` | Déconnexion |
| `POST` | `/auth/forgot-password`, `/auth/reset-password` | Réinitialisation sécurisée du mot de passe par e-mail |
| `GET` | `/auth/me` | Profil courant |
| `GET` | `/notifications` | Notifications récentes et nombre de notifications non lues |
| `POST` | `/notifications/{id}/read` | Marquer une notification comme lue |
| `PATCH` | `/auth/preferences` | Mise à jour de la devise et de la langue |
| `GET` | `/currencies` | Devises fournies par Open Exchange Rates |
| `GET` | `/exchange-rates` | Derniers taux Open Exchange Rates (base USD) |
| `GET`, `POST`, `PATCH`, `DELETE` | `/accounts` et `/accounts/{id}` | Créer/modifier les comptes ; `DELETE` supprime définitivement le compte et ses données liées |
| `GET` | `/categories` | Catégories disponibles |
| `POST`, `PATCH`, `DELETE` | `/categories` et `/categories/{id}` | Gérer les catégories personnalisées |
| `GET`, `POST`, `PATCH`, `DELETE` | `/transactions` et `/transactions/{id}` | Rechercher, créer, modifier et supprimer logiquement recettes/dépenses (chaque opération est liée à son compte) |
| `GET` | `/transactions/export.csv` | Export CSV des transactions |
| `GET` | `/export/data.json` | Sauvegarde JSON des données utilisateur |
| `POST` | `/transfers` | Virement entre deux comptes du même utilisateur |
| `GET` | `/analytics/overview` | Indicateurs du mois |
| `GET` | `/analytics/cash-flow` | Historique mensuel |
| `GET` | `/analytics/intelligence` | Indicateurs, habitudes, anomalies, recommandations et prévision de solde |
| `POST` | `/assistant/chat` | Répondre à une question avec l’assistant Claude et le contexte financier de l’utilisateur |
| `GET`, `POST`, `PATCH`, `DELETE` | `/budgets` et `/budgets/{id}` | CRUD des budgets actifs, associés à un compte et éventuellement à une catégorie |
| `GET`, `POST`, `PATCH`, `DELETE` | `/savings-goals` et `/savings-goals/{id}` | CRUD des objectifs d’épargne |
| `GET` | `/savings-goals/{id}/history` | Historique des mouvements d’objectif |
| `POST`, `PATCH`, `DELETE` | `/savings-goals/{id}/contributions` et `/savings-goals/{id}/contributions/{contributionId}` | CRUD des mouvements d’objectif, rattachés au compte débité/crédité |
| `GET`, `POST`, `PATCH`, `DELETE` | `/themes` et `/themes/{id}` | Gérer les thèmes |
| `GET` | `/themes/{id}/analytics` | Synthèse d’un thème |

Les montants API sont des entiers en centimes et restent stockés en euros. La devise choisie dans les préférences ne modifie que l’affichage ; les paramètres et le convertisseur utilisent les devises et taux d’Open Exchange Rates. La clé `OPEN_EXCHANGE_RATES_APP_ID` reste côté serveur, les taux sont mis en cache une heure et la liste des devises une semaine. Les taux sont récupérés avec USD comme devise de base, ce qui permet aussi de calculer les conversions croisées sur les offres qui n’autorisent pas le changement de base. Une erreur de taux est signalée sans afficher de conversion erronée. La préférence de langue adapte les formats régionaux de dates et de montants.

Les nouveaux budgets sont associés à un compte et ne comptabilisent que ses dépenses. Les budgets créés avant cette évolution restent globaux tant qu’ils ne sont pas modifiés et associés à un compte. La liste des opérations accepte `accountId` pour filtrer un compte ; les virements apparaissent pour le compte source comme pour le compte destinataire. Les mouvements d’objectifs peuvent être corrigés ou supprimés ; leur impact est recalculé sur le solde de l’objectif et du compte.

La suppression d’un compte est définitive : elle efface ses opérations (ainsi que les virements liés dans leur intégralité), budgets et mouvements d’objectif. Les soldes des objectifs sont recalculés. Si cela rendait un objectif négatif, la suppression est refusée pour préserver la cohérence.

### Courriels et notifications

L’envoi utilise PHPMailer via le relais SMTP Brevo (`smtp-relay.brevo.com`, port `587`, TLS). Renseignez `SMTP_USERNAME`, `SMTP_PASSWORD` et `SMTP_FROM_EMAIL` dans le fichier `.env` à la racine pour Docker Compose, ou dans `backend/.env.local` pour un démarrage local. `SMTP_FROM_EMAIL` doit être une adresse autorisée/validée dans Brevo. Les identifiants sont vides par défaut et ne sont pas inclus dans le dépôt. La configuration accepte aussi le port `465` avec `SMTP_ENCRYPTION=ssl`.

Les e-mails servent aux liens de réinitialisation de mot de passe et aux notifications de connexion, opérations, budgets et objectifs d’épargne, ainsi qu’au message de bienvenue après inscription. Les notifications d’inscription et d’opération sont aussi visibles dans la cloche de l’application. Les liens de réinitialisation expirent après une heure.

### Assistant Anthropic (Claude)

La clé Anthropic reste exclusivement côté serveur. Pour le démarrage local, renseignez dans `backend/.env.local` :

```dotenv
ANTHROPIC_API_KEY=votre-cle-anthropic
ANTHROPIC_MODEL=claude-haiku-5-5
```

Pour Docker Compose, ajoutez `ANTHROPIC_API_KEY` et éventuellement `ANTHROPIC_MODEL` dans le fichier `.env` à la racine. Pour Vercel, ajoutez les mêmes variables dans les variables d’environnement du projet. Ne placez jamais la clé dans le frontend ni dans un fichier versionné.

La route `POST /api/v1/assistant/chat` accepte `message`, un historique limité de messages `user`/`assistant` et un `accountId` optionnel. Le serveur construit un contexte agrégé à partir des comptes, soldes, opérations récentes, budgets et objectifs de l’utilisateur, puis l’envoie à l’API Anthropic Messages. Les réponses sont générées à partir de ces données et ne constituent pas des conseils financiers personnalisés.

## Déploiement sur Vercel

Le fichier `vercel.json` déploie le frontend Vite et le backend Symfony comme deux services du même projet. Le backend utilise le `Dockerfile` du dossier `backend` et écoute sur le port `PORT` fourni par Vercel. Les sessions PHP sont stockées dans PostgreSQL afin de rester valides lorsque Vercel route les requêtes vers différentes instances du conteneur.

Configurez dans les variables d’environnement Vercel, au minimum, `APP_ENV=prod`, `APP_DEBUG=0`, un `APP_SECRET` unique, `OPEN_EXCHANGE_RATES_APP_ID`, `ANTHROPIC_API_KEY` et une `DATABASE_URL` pointant vers une base PostgreSQL accessible depuis Vercel. Configurez également `APP_FRONTEND_URL` avec le domaine du frontend. Vercel ne fournit pas de base PostgreSQL intégrée : utilisez une base hébergée et appliquez les migrations (`php bin/console doctrine:migrations:migrate --no-interaction`) après sa configuration. Ajoutez les variables SMTP et Bridge si ces fonctionnalités sont utilisées.

## Vérifications

```powershell
Set-Location frontend
npm run build
npm run lint

Set-Location ..\backend
php bin/console lint:container
php bin/console doctrine:migrations:status
```
