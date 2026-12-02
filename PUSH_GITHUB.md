# Publier le projet sur GitHub

Ce guide est à exécuter manuellement dans PowerShell, depuis le dossier du projet.

## À savoir sur les commits de fonctionnalités

Le dossier actuel ne contient pas encore de dépôt Git (`.git`). Il contient déjà l'application complète, et plusieurs fonctionnalités partagent les mêmes fichiers, notamment `frontend/src/App.tsx`, `frontend/src/index.css` et `backend/src/Controller/ApiController.php`.

Git ne peut pas recréer les étapes passées à partir de ces seuls fichiers finaux. Pour éviter des commits vides ou un historique trompeur, le premier push ci-dessous publie un commit initial complet. À partir de maintenant, fais un commit par nouvelle fonctionnalité ou correction, avant de commencer la suivante. Pour obtenir un commit séparé pour chaque fonctionnalité déjà intégrée, il faudrait disposer des anciennes versions des fichiers.

## 1. Initialiser Git et configurer GitHub

```powershell
Set-Location 'C:\Users\Dell\Desktop\samakalpè'

git init
git branch -M main

# Remplace ces deux valeurs par ton identité GitHub.
git config user.name "Ton nom"
git config user.email "ton-adresse-email@example.com"

git remote add origin https://github.com/amarpene/samakalpe.git
git remote -v
```

Si `git remote add` indique que `origin` existe déjà, vérifie d'abord son adresse avec `git remote -v`; ne l'écrase pas sans vérifier.

## 2. Vérifier les fichiers ignorés et le dépôt distant

Les fichiers `.env`, les dépendances, les caches et les configurations Docker locales doivent rester ignorés. Vérifie-le avant d'indexer le projet :

```powershell
git check-ignore -v .env backend\.env backend\.env.dev backend\.env.local backend\vendor frontend\node_modules frontend\dist .vite frontend\.vite backend\compose.override.yaml
git status --short --ignored | Select-Object -First 40
```

Vérifie aussi si le dépôt GitHub est vide :

```powershell
git ls-remote --heads origin
```

Si cette dernière commande affiche déjà une branche, arrête-toi avant le push : le dépôt distant a un historique qu'il faut examiner et fusionner. Ne force pas le push avec `--force`.

## 3. Préparer et contrôler le premier commit

```powershell
git add -A
git status --short
git diff --cached --check
git diff --cached --stat
git diff --cached --name-only
```

Contrôle que les vrais fichiers d'environnement ne sont pas indexés. `.env.example` est un modèle, mais `.env`, `backend/.env` et `backend/.env.local` ne doivent jamais être publiés :

```powershell
$secrets = git diff --cached --name-only | Where-Object { $_ -match '(^|[\\/])\.env($|\.local$)' }
if ($secrets) {
    Write-Error "Fichiers d'environnement sensibles indexés : $secrets"
} else {
    Write-Host "Aucun fichier .env sensible n'est indexé."
}
```

Lis ensuite les changements indexés et vérifie qu'ils ne contiennent ni mot de passe, ni clé API, ni jeton. Si un fichier sensible apparaît, ne fais pas le commit : corrige l'index et vérifie à nouveau.

```powershell
git diff --cached
```

Quand tout est vérifié :

```powershell
git commit -m "chore: initial project snapshot"
git status --short
```

## 4. Envoyer le commit initial

À exécuter uniquement si `git ls-remote --heads origin` n'a affiché aucune branche :

```powershell
git push -u origin main
```

GitHub peut ouvrir une fenêtre de connexion via Git Credential Manager. N'ajoute jamais de jeton ou de mot de passe dans l'URL Git.

## 5. Faire un commit par fonctionnalité à l'avenir

Pour chaque fonctionnalité, termine et vérifie ses changements, puis indexe uniquement les fichiers concernés :

```powershell
git status --short
git add <chemins-des-fichiers-modifies>
git diff --cached --check
git diff --cached
git commit -m "feat: description courte de la fonctionnalité"
git push
```

Exemples de messages :

```text
feat: ajouter la conversion de devises
feat: intégrer le logo de Samakalpè
feat: connecter les comptes bancaires avec Bridge
fix: corriger la synchronisation des opérations bancaires
docs: documenter la configuration de Bridge
```

Si une fonctionnalité est répartie dans plusieurs fichiers, ajoute-les tous au même commit. Évite `git add -A` pour les commits suivants si tu as commencé une autre fonctionnalité en parallèle : cela mélangerait leurs changements.
