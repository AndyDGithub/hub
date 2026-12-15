# Hub — architecture

API centrale de l'environnement de travail d'Andy : elle stocke la connaissance (megadoc, cours, docs),
permet de la retrouver, la partage sur invitation, et pilote les autres outils (notifications, dashboard, cluster).

## Vue d'ensemble

```
                ┌──────────────── HUB (Laravel) ────────────────┐
 Claude Code ──►│ MCP  │ Identité & accès │ Journal d'audit      │
 Dashboard   ──►│ API  │  (rôles, tokens par outil, invitations) │
 Invités     ──►│      ├─────────────────────────────────────────┤
                │      │ Connaissance : megadoc, cours, docs     │
                │      │ Recherche : FULLTEXT → hybride (RRF)    │
                │      │ Événements → webhooks sortants          │──► telegram-notifier, ...
                │      │ Infra : paramètres + déclenchement      │──► runner CI ──► OpenTofu ──► cluster
                └───────────────────────────┬────────────────────┘
                                         MariaDB
```

## Décisions (ADR)

### ADR-1 — Monolithe modulaire Laravel (2026-11-24, accepté)
Une seule application, découpée en modules aux frontières strictes : un module n'accède jamais
directement aux tables d'un autre, il passe par son service/ses événements.
Modules : `Identity`, `Knowledge`, `Search`, `Events`, `Infra`.
Un module ne devient un service séparé que si un besoin réel l'impose (charge, langage, isolation).
*Pourquoi* : un seul développeur ; le coût opérationnel des microservices n'est pas justifié.

### ADR-2 — Megadoc en fiches structurées (accepté)
Une fiche = un problème : message d'erreur normalisé, contexte (langage, lib, version), cause, solution,
statut validée/non, compteur d'occurrences, liens. À chaque erreur : chercher d'abord ; si correspondance,
incrémenter ; sinon créer. Sources initiales : `~/hesso/megadoc_skills.md`, `~/megadoc/*`,
cours sur le serveur dans `~/hesso_save`.

### ADR-3 — Recherche progressive (accepté)
1. `FULLTEXT` MariaDB (disponible sur o2switch). Le classement d'InnoDB est une variante de TF-IDF, pas un vrai BM25 :
   le jeu d'évaluation dira s'il suffit. Mots de moins de 3 lettres non indexés, pas de racinisation (« volume » ≠ « volumes »).
2. Hybride : embeddings + fusion RRF (k≈60), sans calibration.
   o2switch = MariaDB 11.4 (pas de type `VECTOR`, arrivé en 11.7/11.8) et PostgreSQL 9.6 (pas de pgvector) :
   embeddings stockés en base, similarité calculée dans l'app tant que le volume reste de l'ordre de quelques milliers de fiches.
3. Jeu d'évaluation : ~20 requêtes réelles avec la fiche attendue, pour prouver chaque amélioration.

### ADR-4 — Partage sur invitation, autorisations par contenu (accepté)
Pas d'inscription publique : un admin/maintainer crée le compte, la personne reçoit un mot de passe temporaire.

| Rôle | Lire | Écrire du contenu | Outils standard | Outils coûteux | Créer des comptes | Rôles, permissions, données sensibles |
|---|---|---|---|---|---|---|
| `reader` | ✓ | | | | | |
| `user` | ✓ | | ✓ | | | |
| `premium` | ✓ | | ✓ | ✓ | | |
| `maintainer` | ✓ | ✓ | ✓ | ✓ | `premium`, `user`, `reader` | |
| `admin` | ✓ | ✓ (+ suppression) | ✓ | ✓ | tous | ✓ |
| `agent` | ✓ (sans pièces jointes) | créer seulement | | | | |
| `public-agent` | fiches `public` seulement | | | | | |

Permissions : `content.*`, `attachment.*`, `user.manage`, `tools.use`, `tools.premium`, et `admin.roles` / `admin.sensitive`
(admin seul : changer rôles et permissions, réglages et secrets d'intégration, journal d'audit complet). Source : `DatabaseSeeder`.
Les routes vérifient des **permissions**, jamais des rôles (recommandation Spatie) ; un test (`ContentAccessTest`)
échoue si une route de l'API n'exige pas token + compte non banni + permission. Rien n'est public.
Visibilité par fiche : `private` (défaut) ou `public` (`hub:content:visibility`). `public-agent` = compte de service
d'un agent public (chatbot du portfolio) : il ne voit que les fiches `public`, même par recherche.
Chaque outil reçoit son propre token, limité à ce dont il a besoin.

### ADR-5 — IaC : git est la vérité, l'API déclenche (accepté)
Le code OpenTofu vit dans git. L'API stocke des paramètres (taille, durée max, job) et déclenche un runner CI,
qui obtient des identifiants cloud courts via OIDC. State dans un bucket chiffré.
**Aucune clé cloud sur l'hébergement web.**

### ADR-6 — Hébergement : o2switch d'abord, portable ensuite (accepté)
- PHP minimum **8.4** (dépendances Symfony 8). Sur o2switch (CloudLinux), `php` en CLI = 8.1 et `/opt/alt/php84/usr/bin/php` seul démarre sans mbstring/intl/dom :
  utiliser le lanceur `~/apps/hub/php artisan …` créé par `deploy/deploy.sh init` (`PHP_INI_SCAN_DIR=/etc/cl.php.d/alt-php84`).
  Base : MariaDB `viyo8618_DOCS_BDD` (le PostgreSQL d'o2switch est en 9.6, et la recherche utilise `MATCH … AGAINST`).
- Pas de worker permanent ni de websockets : files traitées par cron (`queue:work --stop-when-empty`).
- Configuration 100 % par variables d'environnement (jamais `env()` hors de `config/`) pour pouvoir déménager
  sur un VPS ou le cluster sans réécriture.

### ADR-7 — Authentification : JWT pour les personnes, tokens Sanctum pour les outils (2026-11-25, accepté)
- Personnes : JWT HS256 maison (`JwtService`), 60 min + refresh, révocation par `jti`.
- Outils (Claude Code, dashboard, workers) : tokens Laravel Sanctum, créés par `php artisan hub:token:create`,
  avec des abilities (`knowledge:read`, `knowledge:write`) et une expiration (90 j par défaut).
  Un outil MCP exige **à la fois** la permission du compte et l'ability du token (`App\Mcp\Tools\AuthorizesTool`) :
  un token lecture seule ne peut jamais écrire, même sur un compte admin. Un token ne peut pas dépasser les droits du compte.
- Coupure des sessions : chaque JWT porte la version de session du compte (claim `sv`). Changer de mot de passe ou
  être banni l'incrémente → tous les JWT émis avant sont refusés (y compris au refresh). Un ban supprime aussi les tokens d'outil.
- Comptes de service (`hub:user:create … --service`) : mot de passe aléatoire jamais affiché, pas de connexion, seulement des tokens.
- Gestion : `hub:token:list`, `hub:token:revoke <id>` (ou `--user=… --all`), `hub:user:ban <email> [--unban]`, `POST /api/users/{id}/ban|unban`.
- Unifier sur Sanctum pour les personnes aussi reste possible plus tard, si le JWT devient un coût.

### ADR-9 — Journal d'audit (2026-12-10, accepté)
- Chaque appel API et MCP est journalisé par le middleware `AuditRequest` (lectures et refus compris) : route, paramètres
  de route, paramètres de requête utiles, outil MCP et sa requête, statut, durée, IP, user-agent. Jamais le corps ni les en-têtes.
- Événements métier en plus, là où ils ont lieu : `auth.login` (réussi / échoué / refusé), `auth.refresh`, `auth.logout`,
  `auth.password_changed`, `user.created|banned|unbanned`, `token.created|revoked`, `content.visibility`, créations / modifications / suppressions.
- Point d'écriture unique `AuditLogger` : clés sensibles masquées, textes tronqués ; un email inconnu au login n'est gardé
  que sous forme d'empreinte (on y tape parfois son mot de passe). Champ `outcome` : success / denied / failed.
- Consultation : `GET /api/audit-logs` (`admin.sensitive`). Conservation : `hub:audit:prune` chaque nuit, 90 j pour les
  appels ordinaires, 365 j pour la sécurité (auth, comptes, tokens, refus). Exige la tâche cron `schedule:run`.

### ADR-8 — Outils : catalogue dans le hub, exécution là où c'est possible (2026-11-25, proposé)
Chaque outil est déclaré dans le hub (nom, permission requise `tools.use`/`tools.premium`, où il s'exécute, limites).
Un appel crée un **job** (`tool_runs` : entrée, statut, sortie, durée, coût), visible dans le dashboard et notifié (phase 3).
Trois lieux d'exécution, du moins cher au plus cher :

| Lieu | Quand | Exemples |
|---|---|---|
| **Navigateur** (JS/Canvas/WASM) | calcul léger sur les fichiers de l'utilisateur, rien à stocker | noir et blanc, inversion, contraste, révéler les bits de poids faible (curseur 1–8 bits) |
| **Hub** (PHP + cron) | court, sans GPU, ou appel d'une API externe | PDF via iLoveAPI, recherche megadoc |
| **Workers** (cluster, PC) | lourd : ffmpeg, GPU, modèles | mp4 ↔ gif, transcription + locuteurs (psifx : `audio/transcription`, `audio/diarization`), vidéo (pose, visage) |

Les workers **tirent** les jobs (`GET /api/jobs/next` avec un token propre à chaque worker) au lieu d'être appelés :
aucun port ouvert sur le cluster, aucune clé cloud sur o2switch (ADR-5), et un worker éteint ne fait que retarder.
o2switch n'a pas de file permanente : les jobs « hub » passent par cron (ADR-6).
Fichiers : taille max et durée de conservation par outil ; jamais servis depuis `public/`.

## Feuille de route

| Phase | Contenu | État |
|---|---|---|
| 0 — Fondations | git, dépôt privé, CI tests, bêta sur sous-domaine | fait (scripts de déploiement prêts, 1er déploiement à faire) |
| 1 — Connaissance | fiches, import megadoc et cours, recherche FULLTEXT, résolutions d'erreurs, serveur MCP (`laravel/mcp`) | fait (OCR des PDF scannés : voir dette) |
| 2 — Partage | rien de public, permissions partout, journal d'audit, révocation, visibilité public/privé, comptes de service | fait (2026-12-10) ; intégrations atodo et portfolio en cours |
| 3 — Événements | webhooks vers telegram-notifier, dashboard, envoi du mot de passe temporaire | |
| 4 — Outils | catalogue + jobs (ADR-8) ; d'abord éditeur d'images (navigateur), puis PDF, puis workers | |
| 5 — Recherche hybride | embeddings, RRF, jeu d'évaluation | |
| 6 — Infra | pilotage du cluster, workers premium | |

## Connaissance (phase 1)

Une fiche est un `contents` (comme docs et cours) avec `type` : `concept`, `resolution`, `project`, `note`, `doc`, `course`, `exercise`.
`source` + `source_hash` rendent l'import idempotent ; `verification` = `planned` < `in_code` < `executed` < `validated`.

- `php artisan hub:knowledge:import ~/hesso/megadoc_skills.md ~/megadoc` : simulation ; `--write` pour écrire.
  `megadoc_skills.md` → une fiche par `###` ; autres pages → une fiche par fichier. Pages vides, cachées, `README.md`
  et > 200 Ko ignorées, ainsi que `hub.knowledge.import_exclude` (exports `claude-config*`) ; une fiche qui contient
  un secret probable est sautée.
- `GET /api/knowledge/search?q=…&type=…` (`content.read`), `GET /api/knowledge/{slug}`.
- `POST /api/knowledge/resolutions` (`content.create`) : `{error_message, context?, cause?, solution?, tags?}`.
  Erreur connue → `known`, compteur +1 ; inconnue sans solution → `unknown` + fiches proches ; avec solution → `created`.
  L'empreinte ignore chemins, nombres, adresses : la même erreur dans un autre fichier est reconnue.

- `php artisan hub:courses:import ~/hesso_courses` (copie locale de `~/hesso_save`, `--write` pour écrire, `--module=X` pour un seul module).
  Prend `<Module>/*.{md,pdf}` et `<Module>/docs/**.{pdf,html,md}` ; le code, les builds et les données des projets ne sont pas parcourus.
  Texte des PDF via `pdftotext` (poppler, absent d'o2switch : l'import se lance depuis un poste). Le type vient du nom :
  `synthese*`/`fiche*`/`study_notes*` → `course` (tag `synthese`), notes datées → `note`, examens/corrigés/séries/exercices → `exercise`,
  texte > 200 000 caractères → `doc` (livre de référence, score × 0,3 dans la recherche pour ne pas écraser les supports).
  Tags : `cours`, le module, le genre. Métadonnées : module, chemin, format, pages. Fichiers au texte identique importés une seule fois.
  Un « secret » détecté dans un support publié (clé AWS de démo, identifiants de VM de TP) peut être autorisé fichier par fichier
  dans `hub.knowledge.secret_scan_allow`, après relecture ; jamais pour des notes personnelles.
- Serveur MCP `POST /mcp/hub` (token Sanctum) : `search-knowledge`, `get-fiche` (lecture), `record-resolution` (écriture).
  Les outils non autorisés pour le token n'apparaissent même pas dans `tools/list`.

## Déploiement (bêta : `beta-api.andy-montaru.fr`)

Depuis le PC, sur un commit poussé avec CI verte. Aucun outil de build sur le serveur (ni git, ni composer, ni npm).

- `deploy/deploy.sh init` (une fois) : crée `~/apps/hub/{releases,shared}` et `shared/.env` ; `APP_KEY`, `JWT_SECRET`,
  `PASSWORD_PEPPER` sont générés sur le serveur et jamais affichés. Seul `DB_PASSWORD` est à saisir (`nano`).
- `deploy/deploy.sh` : construit le commit (`composer install --no-dev`), l'envoie dans `releases/<date>-<commit>`,
  lance `migrate`, `db:seed` (rôles), `optimize`, puis bascule le lien `current` (atomique) et vérifie `GET /up`.
  Une étape qui échoue arrête tout avant la bascule et supprime la version : le site reste sur l'ancienne. 5 versions gardées.
- `deploy/deploy.sh rollback` : lien `current` sur la version précédente (les migrations ne sont pas annulées :
  elles doivent rester compatibles avec la version d'avant).
- Racine web du sous-domaine (cPanel) : `apps/hub/current/public`. La version de PHP choisie dans MultiPHP est écrite
  dans `public/.htaccess` : le script la reporte dans chaque nouvelle version.
- `deploy/import-knowledge.sh [--write]` : megadoc + cours vers la base de la bêta, lancés depuis le PC
  (pdftotext absent d'o2switch) par un tunnel SSH ; identifiants lus dans le `.env` du serveur, jamais écrits sur le PC.

## Dette connue

Corrigé le 2026-11-24 :
- [x] Pepper d'exemple → pepper obligatoire (≥ 32 caractères, sinon l'app refuse de hacher), appliqué par HMAC-SHA256
  avant bcrypt (bcrypt ignore tout au-delà de 72 octets). Tous les anciens mots de passe sont invalidés.
- [x] Comptes `ADMIN_*`/`READER_*` en double dans `.env` → supprimés ; le seeder ne crée plus que rôles et permissions.
- [x] `POST /auth/register` public → `POST /api/users` (admin, maintainer) + `php artisan hub:user:create`,
  avec mot de passe temporaire (72 h) à changer avant tout autre appel. Rôles attribuables : `config/hub.php`.
- [x] `env()` hors de `config/` → `config/hub.php`.
- [x] Migrations redondantes du 2025-12-17 fusionnées dans `create_users_table` (colonnes `description` inutilisées retirées).
- [x] Tests : création de comptes, droits par rôle, mot de passe temporaire, pepper.

Reste :
- [ ] **Le `.env` local pointe sur la base de prod o2switch** (`viyo8618_DOCS_ANDY`) : passer sur la base de dev
  (`compose.yaml`) ; ne jamais lancer `migrate:fresh` avec ce `.env`.
- [ ] Cours : 36 PDF sans couche texte (scans, dont tous les cours de CryptCode) → OCR à prévoir (`ocrmypdf`, worker, ADR-8).
- [x] Cours : faux positifs du détecteur de secrets dans `synthese_CloudSys.md` (`Secret: aws-credentials`, nom d'un Secret K8s)
  et `synthese_CyberSec.md` (`password: généré à l'install`) → reformulés dans les fichiers (2026-12-09).
  `BDA Lc00 Welcome.pdf` reste volontairement sauté (clé d'inscription Moodle, page sans contenu de cours).
- [x] `GET /api/docs|courses|exercices` étaient publics (corps complet des cours) et renvoyaient l'e-mail de l'auteur
  → token + `content.read` obligatoires, nom seul (2026-12-10).
- [x] `POST /auth/refresh` ne vérifiait pas `is_banned` → refusé et token révoqué (2026-12-10).
- [x] La suppression de contenu acceptait le rôle maintainer alors que `content.delete` est réservé à l'admin (2026-12-10).
- [ ] Envoi automatique du mot de passe temporaire (e-mail ou Telegram) : phase 3, événement `user.created`.
- [ ] Mises à jour majeures en attente : `spatie/laravel-permission` 8, `laravel/framework` 13.
