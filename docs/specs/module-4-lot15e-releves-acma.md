# Lot 15e — Relevés de notes d'après l'archive ACMA, et année académique dans la liste des auditeurs

> Complète la [spécification du lot 15](module-4-lot15-reprise-acma.md) (§7.8 et sous-lot 15e). Décisions du chef de projet du 01/12/2026. Là où ce document diffère du lot 15, ce document fait foi.

## 1. Pourquoi

La scolarité doit encore délivrer les relevés de notes des promotions P10 à P13. Leurs notes sont dans ACMA. L'archive les contient déjà depuis la reprise provisoire du 16/11, mais aucun écran ne produit de relevé. La scolarité doit aussi pouvoir retrouver rapidement les notes d'un auditeur.

Une demande séparée et plus petite est traitée ici aussi. La liste « Gestion des auditeurs » se filtre par année académique. L'année en cours est choisie par défaut, au lieu de « Tous ».

## 2. Décisions du 01/12/2026

| N° | Sujet | Décision |
|---|---|---|
| R1 | Où voir les années passées | Elles restent dans « Archives ACMA » (ADR-0014 inchangé). Les anciens ne deviennent pas des auditeurs de la plateforme, et aucune inscription passée n'est créée. |
| R2 | Décisions absentes d'ACMA | Elles sont importées depuis un fichier tiré du PV signé. Un aperçu est montré avant tout enregistrement. |
| R3 | Présentation des relevés | Comme le relevé officiel de la plateforme : même en-tête, même signataire, QR code de vérification. La source (archives ACMA) est mentionnée en petit en bas de page. |
| R4 | Production en série | Pour une année et un niveau, un seul PDF à imprimer, un relevé par page, dans l'ordre alphabétique. |
| R5 | Contrôle des corrections | **Une seule personne.** L'import d'un PV est enregistré par celui qui le fait, sans deuxième validation ni scan joint. Cela lève, pour les décisions et les dates de naissance, la « suite retenue n° 1 » du lot 15 (§17). La référence du PV et le motif restent obligatoires. |
| R6 | Impayés | Même règle que la plateforme. Pour un dossier lié à un auditeur, le relevé est refusé si l'auditeur n'est pas en règle (`DocumentsOfficiels::enRegle` sur son inscription en cours), sauf levée de la restriction (lot 19). Les dossiers non liés ne sont pas concernés. |
| R7 | « Admis » sans toutes les UE | Il y en a 85 pour P10 à P13. La décision enregistrée fait foi : le relevé s'imprime avec les notes telles quelles. Ces inscriptions (signalement `admis_sans_toutes_les_ue`) sont listées dans l'aperçu de la série et sur la page de garde, pour vérification avant signature. |

Choix du constructeur, sur données de production :

- **Dates de naissance incertaines.** Pour P10 à P13, il y a 11 « vers AAAA » et 16 « à vérifier ». Le relevé est refusé jusqu'à un complément « Date de naissance ».
- **Moyenne imprimée.** On prend celle du PV transcrit. À défaut, celle enregistrée dans ACMA. Sinon, aucune (« — »). Jamais la moyenne recalculée. 759 des 833 inscriptions sans décision n'ont pas de moyenne dans ACMA : le fichier du PV devra la porter.
- **Semestres.** Ceux d'ACMA : S1 et S2 en M1, S3 et S4 en M2. Pas la numérotation par promotion de la plateforme.
- **Relevé déjà délivré.** Tout nouveau complément de son inscription (décision, moyenne, note retenue) ou de son dossier (date de naissance) est refusé. Il faut d'abord révoquer le relevé, avec un motif.

## 3. Données concernées (production, 01/12/2026)

Le tableau ne contient que des comptages, sans nom.

| Promotion | Année et niveau | Inscrits | Avec notes | Décision dans ACMA |
|---|---|---|---|---|
| P13 | M1 2025-2026 | 324 | 316 | 316 (8 sans décision) |
| P12 | M1 2024-2025 | 335 | 294 | 294 (41 sans décision) |
| P12 | M2 2025-2026 | 276 | 244 | aucune (PV signé, Q4 du lot 15) |
| P11 | M1 2023-2024 | 270 | 248 | 248 (22 sans décision) |
| P11 | M2 2024-2025 | 296 | 250 | 188 (108 sans décision) |
| P10 | M1 2022-2023 | 247 | 228 | aucune (cohorte sans décision, Q3) |
| P10 | M2 2023-2024 | 262 | 228 | 228 (34 sans décision) |

Aucun conflit de notes n'est relevé. Environ 25 dates de naissance manquent. L'archive n'a pas de notion de promotion : on choisit une année et un niveau. Les P10 à P13 correspondent aux lignes ci-dessus.

L'archive vient de l'export du 15/11. Elle n'est pas gelée.

## 4. Objectifs, non-objectifs, anti-objectifs

**Objectifs**

- Retrouver les notes d'un auditeur par année :
  - depuis sa fiche, s'il est sur la plateforme ;
  - sinon depuis « Archives ACMA ».
- Reporter en une fois les décisions d'un PV signé.
- Délivrer un relevé vérifiable, pour un auditeur ou pour une année et un niveau entiers.
- Filtrer la liste des auditeurs par année.

**Non-objectifs (pour plus tard)**

- L'attestation de réussite historique (`AH-`), prévue au lot 15. Elle viendra ensuite et réutilisera le même socle.
- Les arriérés (15f) et les acquis des redoublants (15g).
- L'envoi des relevés aux auditeurs : la scolarité les imprime.

**Anti-objectifs**

Le travail est un échec s'il :

- refait une délibération ;
- invente un grade ou une mention (Q12 : la grille d'ACMA est fausse) ;
- délivre un relevé sans décision ;
- délivre un relevé scellé dont les notes changeraient à une reprise suivante ;
- écrit une ligne au compte d'un auditeur.

## 5. Conception

### 5.1 Année académique dans « Gestion des auditeurs » (PR 1)

**Le sélecteur**

- Une liste déroulante « Année académique » est placée devant les onglets, à côté de « Tous ».
- Ses options sont les années présentes dans `inscriptions_annuelles`, de la plus récente à la plus ancienne, puis « Toutes les années ».
- Valeur par défaut : `AnneeEnCours::annee()`.
- La valeur est gardée dans l'adresse de la page (`?annee=`) : elle survit au rafraîchissement et se partage.

**Les onglets selon l'année choisie**

| Onglet | Année choisie | « Toutes les années » |
|---|---|---|
| Tous | inscrits cette année-là | tous les auditeurs (comportement actuel) |
| Inscrits en M1 / M2 | inscrits à ce niveau cette année-là | dernière inscription à ce niveau |
| Non inscrits en <année> | sans inscription cette année-là | onglet masqué |

- Les pastilles comptent pour l'année choisie.
- L'export Excel suit l'année, l'onglet, les filtres et la recherche, comme aujourd'hui. Sa description cite l'année.
- Aujourd'hui, la plateforme n'a que 2026-2027 : le sélecteur prendra tout son sens en 2027-2028. Les années passées se consultent dans « Archives ACMA », qui a déjà son filtre « Année ».

### 5.2 Notes sur la fiche de l'auditeur (PR 2)

La section « Historique ACMA » de la fiche, visible avec `archives.consulter` quand un dossier est lié, est complétée.

- **Par année**, un tableau des UE :
  - semestre, code, intitulé, crédits ;
  - note retenue sur 20, session, acquise ou non ;
  - puis la moyenne et la décision.
- Le tableau se **charge après la fiche** (composant Livewire paresseux), comme l'onglet Historique (#199). La fiche ne doit pas s'alourdir.
- Un bouton « Relevé de notes » apparaît par année. Il est visible seulement avec le droit de délivrer (§5.4).

Les anciens non liés (P10 à P12 pour l'essentiel) se retrouvent dans « Archives ACMA » : recherche par matricule ou par nom, onglet des résultats. Cet écran existe déjà et reçoit le même bouton par année.

### 5.3 Import des décisions d'un PV signé (PR 2)

C'est une action d'en-tête de « Archives ACMA » : « Importer les décisions d'un PV ». Elle demande la permission `archives.completer`, la même que la transcription à l'unité.

**1. Saisie**

- année et niveau ;
- référence du PV signé (obligatoire) ;
- motif (obligatoire, minimum habituel) ;
- fichier Excel ou CSV à quatre colonnes :
  - `matricule` ;
  - `decision`, qui vaut `admis` ou `non admis` ;
  - `moyenne`, facultative, sur 20, la virgule étant acceptée ;
  - `option`, facultative (`ACFP`, `EPGP`, `FFCP`, `MPP`, `GTFP`, `TC`) : nécessaire quand ACMA porte plusieurs inscriptions la même année (02/12/2026). `AC` et `GTFPL` sont acceptés.
- Taille maximale : 2 000 lignes, et la limite d'envoi de la production (10 Mo).
- Un modèle de fichier est téléchargeable depuis l'action.

**2. Aperçu.** Rien n'est encore enregistré. L'aperçu compte et liste :

| Catégorie | Effet |
|---|---|
| à transcrire | décision absente d'ACMA, ligne valide |
| déjà identique | ACMA a la même décision : rien à faire |
| différente d'ACMA | ACMA a une autre décision : **rien n'est changé**, ligne listée pour arbitrage |
| déjà transcrite | une transcription existe déjà : rien n'est changé |
| option à préciser | plusieurs inscriptions sans option dans la ligne, ou option absente d'ACMA : **rien n'est changé**, les options d'ACMA sont montrées |
| matricule inconnu pour cette année et ce niveau | ligne refusée |
| ligne invalide | décision ou moyenne illisible : ligne refusée |
| en double | même matricule deux fois dans le fichier : les deux lignes sont refusées |
| sans ligne dans le fichier | inscription de l'année sans décision qui manque au fichier : listée, rien n'est changé |

**3. Enregistrement**, après confirmation de l'aperçu :

- chaque ligne « à transcrire » reçoit les mêmes compléments (`decision`, `moyenne`) et subit les mêmes contrôles que dans `ArchivesAcma::transcrireDecision`, avec la référence et le motif saisis ;
- la logique est extraite dans une méthode commune. L'import n'écrit **pas** d'entrée de journal par ligne : on évite 500 entrées, conformément au §7.11 du lot 15 ;
- la moyenne est absente quand la colonne est vide (`SANS_MOYENNE`) ;
- tout est fait dans une seule transaction : en cas d'erreur, rien n'est écrit ;
- une seule entrée de journal `archives` résume l'import : PV, année, niveau, nombre de lignes par catégorie. Le journal ne contient aucun nom.

Les « différentes d'ACMA » restent pour l'arbitrage par la transcription à l'unité. **Celle-ci refuse aujourd'hui une inscription déjà décidée dans ACMA ; ce comportement ne change pas dans ce lot.**

### 5.4 Relevé de notes d'après l'archive (PR 3)

**Stockage** : migration de `documents_delivres` pour le seul type `releve_historique`.

- `auditeur_id` et `inscription_annuelle_id` sont déjà facultatifs depuis le lot 16a.
- Ajout de `acma_inscription_id` : clé étrangère RESTRICT, indexée.
- Le CHECK des types est mis à jour.
- La contrainte `documents_delivres_objet_check` est réécrite. Pour `releve_historique` :
  - `acma_inscription_id` est obligatoire ;
  - `inscription_annuelle_id` et `deliberation_id` restent vides ;
  - `auditeur_id` est renseigné si le dossier est lié, pour que le relevé apparaisse aussi sur la fiche de l'auditeur.
- Index unique partiel : un seul relevé en vigueur par inscription d'archive.
- `down()` est refusé tant qu'un relevé historique existe.

**Délivrance** :

- permission `archives.documents_delivrer`, accordée au responsable de la scolarité, à l'admin et au super_admin, par une migration additive ;
- service `DocumentsHistoriques` ;
- la numérotation, le code de vérification, le scellement SHA-256 et le stockage privé sont extraits de `DocumentsOfficiels::emettre()` (aujourd'hui privé et lié à un `Auditeur`) dans un composant commun, sans changer le comportement des documents existants ;
- le titulaire est le nom du dossier d'archive ;
- l'entrée de journal va à `archives`, et à `lmd` sur l'auditeur si le dossier est lié ;
- numéro `RH-AAAA-NNNNNN` ;
- un second téléchargement rend le même fichier.

**Préalables.** Si l'un manque, le relevé est refusé avec le motif :

- l'archive est **gelée** (§6) ;
- l'inscription a des notes ;
- aucun conflit de notes n'est en attente d'arbitrage ;
- la date de naissance est connue et sûre :
  - soit une date complète d'ACMA, ni « vers », ni « à vérifier » ;
  - soit un complément ;
- la **décision** est enregistrée dans ACMA ou transcrite ;
- pour un dossier lié, l'auditeur est en règle ou la restriction est levée (R6).

**Gabarit** `pdf/lmd/releve-historique.blade.php`, calqué sur `releve-notes` (même `_entete`, même `_verification`, même signataire « Le Chef de la scolarité ») :

- titre « Relevé de notes / *Transcript of records* », année académique ;
- nom (tel qu'il figure dans ACMA), matricule, date et lieu de naissance ;
- formation « Master professionnel en finances publiques · Master 1 ou 2 », avec le parcours ;
- tableau : semestre, code, intitulé, crédits, note sur 20, session, acquisition ;
- **pas de colonne Grade, ni MGP, ni Mention** (Q12) ;
- résultat : crédits acquis, moyenne, décision ;
  - la moyenne vient du PV transcrit, sinon de la moyenne enregistrée dans ACMA ;
  - sinon la moyenne est omise : jamais de moyenne recalculée sur un document ;
- pied de page, en petit : « Établi d'après les archives du logiciel ACMA (reprise du JJ/MM/AAAA). Décision : PV n° … », ou « décision enregistrée dans ACMA ».

**Vérification publique** (`/verifier/{code}`) : seul le libellé du nouveau type s'ajoute. Elle n'affiche ni note ni matricule.

**Révocation** : celle du lot 7, avec motif obligatoire.

**Actions** : « Relevé de notes » par année, sur la fiche d'archive et dans la section « Historique ACMA » de la fiche de l'auditeur.

### 5.5 Relevés en série (PR 4)

C'est une action d'en-tête de « Archives ACMA » : « Relevés d'une année ». Elle demande le droit de délivrer les relevés (`lmd.releves_profils_delivrer`, comme le relevé à l'unité).

- On choisit l'année et le niveau. Un aperçu donne le nombre de relevés possibles et le nombre de refusés, par motif.
- La production tourne **dans la file d'attente**, car 300 relevés dépassent la durée d'une requête.
  - Le travail est découpé en tâches de 25 relevés au plus, puis une tâche d'assemblage. La file Redis reprend une tâche au bout de 90 s (`retry_after`) : une tâche unique serait lancée deux fois.
  - Chaque tâche est rejouable sans doublon.
- Chaque inscription reçoit son relevé numéroté et scellé. Si un relevé existe déjà, on le réutilise, sans nouveau numéro.
- Les relevés sont assemblés en un seul PDF, dans l'ordre alphabétique du nom, avec FPDI.
  - FPDI est installé mais inutilisable sans `setasign/fpdf` : on ajoute cette dépendance (MIT, compagne habituelle de FPDI).
  - On fusionne les fichiers scellés eux-mêmes, pour que la liasse imprime exactement ce que vérifie le QR code.
- La liasse est rangée dans le stockage privé. Elle n'est pas scellée : ce n'est qu'une liasse d'impression.
  - Elle se télécharge par une route du panneau (authentification et double facteur), envoyée par morceaux : 292 relevés pèsent 31,5 Mo, trop pour un téléchargement Livewire sous la limite de 128 Mo de PHP-FPM (essai du 07/12/2026).
- Une petite table `acma_liasses_releves` suit chaque liasse : auteur, année, niveau, statut, nombres de relevés délivrés, réutilisés et refusés, chemin, expiration à 7 jours.
  - L'action « Relevés d'une année » affiche les liasses de l'utilisateur avec leur statut et le bouton « Télécharger ».
  - L'administration n'a pas de notifications en base. Les activer ferait interroger le serveur toutes les 30 s par chaque page, ce que l'on vient d'alléger (#198).
- Page de garde :
  - les refusés, avec matricule et motif ;
  - les « admis sans toutes les UE » (R7), à vérifier ;
  - aucune autre donnée.
- Le journal `archives` enregistre l'année, le niveau, et les nombres de relevés délivrés, réutilisés et refusés.

## 6. Ordre et jour J de la reprise

Un relevé scellé ne doit plus changer. Les relevés ne sont donc délivrés en production **qu'après le gel** de l'archive.

1. **PR 1 à 4** : codées et testées, puis mises en production sur votre accord. Avant le gel, le bouton de délivrance indique « Archive non gelée ». L'import des décisions et la consultation des notes fonctionnent déjà.
2. **Jour J**, quand la base ACMA à jour arrive :
   - plus aucune saisie dans ACMA ;
   - `acma:charger`, reprise à blanc, contrôles, reprise appliquée, rapport des écarts ;
   - `acma:geler`.
   - Une décision transcrite avant le jour J reste prioritaire sur ACMA. Le rapport de la reprise liste donc les inscriptions où ACMA porte désormais une décision différente de la transcription, pour arbitrage.
3. **Import des PV** : M2 2025-2026 de la P12, M1 2022-2023 de la P10, puis les autres décisions manquantes.
4. **Relevés en série**, année par année.

## 7. Tests (Pest)

- **Sélecteur** :
  - année par défaut ;
  - onglets et pastilles par année ;
  - « Toutes les années » ;
  - l'export suit l'année.
- **Import** :
  - chaque catégorie de l'aperçu ;
  - aucune écriture avant la confirmation ;
  - tout ou rien en cas d'erreur ;
  - droit requis ;
  - doublons ;
  - virgule dans la moyenne ;
  - journal sans nom.
- **Relevé** :
  - chaque préalable refusé, dont : date « vers » ou « à vérifier », auditeur lié non en règle, puis accepté après levée de la restriction ;
  - complément refusé après délivrance, accepté après révocation ;
  - documents existants inchangés après l'extraction du scellement ;
  - contenu (notes, décision transcrite, absence de grade) ;
  - numéro `RH-` ;
  - même fichier au second téléchargement ;
  - vérification publique sans note ;
  - révocation ;
  - `down()` refusé ;
  - droits.
- **Série** :
  - ordre alphabétique ;
  - réutilisation sans nouveau numéro ;
  - page des refusés ;
  - lien réservé à l'auteur ;
  - job relancé sans doublon.

## 8. Laissé au constructeur

- Le moyen d'afficher le sélecteur devant les onglets (crochet de rendu Filament ou vue de la page).
- Le format exact du modèle de fichier d'import.
- Le stockage et l'expiration de la liasse.
