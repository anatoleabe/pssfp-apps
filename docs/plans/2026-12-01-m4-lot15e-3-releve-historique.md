# Relevé de notes d'après l'archive ACMA — plan (lot 15e, PR 3)

> Exécution : superpowers:executing-plans. Spec : `docs/specs/module-4-lot15e-releves-acma.md` §2 (R3, R6, R7, choix), §5.4.

**But.** Délivrer, pour une inscription d'archive, un relevé de notes `RH-AAAA-NNNNNN`, scellé, conservé et vérifiable, au format du relevé officiel.

## Contraintes

- **Permission.** `archives.documents_delivrer`, accordée à super_admin, admin et scolarite_responsable :
  - par une migration additive ;
  - dans `ModulePermissionMap` (sensible) ;
  - dans le seeder, pour une base neuve.
- **Préalables.** Si l'un manque, la délivrance est refusée avec le motif.
  - L'archive est gelée.
  - L'inscription n'a pas disparu de la source.
  - Elle a des notes vivantes.
  - Aucun conflit n'est sans note retenue.
  - La date de naissance est sûre : un complément, ou une date ACMA complète ni « vers » ni « à vérifier ».
  - La décision est `admis` ou `non_admis`, d'ACMA ou transcrite.
  - Pour un dossier lié : l'inscription en cours de l'auditeur est en règle (`DocumentsOfficiels::enRegle`), s'il en a une.
- **Moyenne imprimée.** Celle du PV transcrit (numérique), sinon `moyenneEnregistree()` d'ACMA, sinon « — ». Jamais la moyenne recalculée.
- **Gabarit.** Calqué sur `releve-notes` : `_entete`, `_verification`, signataire « Le Chef de la scolarité ».
  - Pas de colonne Grade, ni MGP, ni Mention.
  - Pied de page : « Établi d'après les archives du logiciel ACMA (reprise du JJ/MM/AAAA). Décision : … ».
- **Stockage.**
  - Colonne `acma_inscription_id` (clé étrangère RESTRICT, indexée).
  - Type `releve_historique`.
  - `documents_delivres_objet_check` réécrite.
  - Index unique partiel par inscription d'archive, sur les relevés en vigueur.
  - `down()` refusé si un relevé historique existe.
  - `auditeur_id` est renseigné si le dossier est lié.
- **Réutilisation.**
  - Le scellement (numéro, code, stockage, SHA-256) est extrait de `DocumentsOfficiels` dans `SceauDocuments`, sans changer les documents existants.
  - Un second appel rend le même document.
- **Après délivrance.** Tout complément de l'inscription (décision, moyenne, note retenue) ou du dossier (date de naissance) est refusé tant que le relevé n'a pas été révoqué.
- **Journal.**
  - `archives` : `releve_historique_delivre`, avec l'uuid de l'inscription et le numéro.
  - Plus `lmd` sur l'auditeur, si le dossier est lié.
- **Vérification publique.** Seul le libellé du nouveau type s'ajoute.

## Tâche 1 — Stockage, permission, scellement commun

- [ ] Migrations `2026_12_23_100000_releves_historiques_acma.php` et `2026_12_23_100100_grant_archives_documents_delivrer.php`.
- [ ] `DocumentDelivre` :
  - `RELEVE_HISTORIQUE`, avec son libellé et son préfixe `RH` ;
  - relation `acmaInscription()`.
- [ ] `App\Services\Lmd\SceauDocuments` :
  - `numero(string $prefixe, int $annee, string $verrou): string` ;
  - `code(): string` ;
  - `conserver(string $pdf, string $erreur): array{chemin: string, sha256: string}`.
  - `emettre()` et `archiverPv()` l'utilisent.
- [ ] Les tests existants des documents LMD restent verts.

## Tâche 2 — Service `App\Services\Acma\DocumentsHistoriques`

- [ ] **Interface.**
  - `PERMISSION = 'archives.documents_delivrer'`
  - `indisponibilite(AcmaInscription): ?string`
  - `obtenir(AcmaInscription, User): DocumentDelivre`
  - `donnees(AcmaInscription): array` (le contenu du relevé, pour la vue et les tests)
- [ ] **Tests** (`tests/Feature/Acma/ReleveHistoriqueTest.php`, sur le jeu `TransitAcma`) :
  - chaque préalable refusé, puis accepté une fois levé (gel, complément de naissance, transcription, levée de restriction) ;
  - contenu : notes, décision, moyenne du PV, pas de grade ;
  - numéro `RH-` ;
  - même document au second appel ;
  - droit requis ;
  - vérification publique sans note ni matricule ;
  - complément refusé après délivrance, accepté après révocation ;
  - `down()` refusé.

## Tâche 3 — Écrans

- [ ] **Fiche d'archive** : action « Relevé de notes ». On choisit l'année et le niveau parmi les inscriptions vivantes ; une indisponibilité est notifiée avec son motif ; sinon le PDF conservé est téléchargé.
- [ ] **Fiche de l'auditeur** : bouton « Relevé de notes » par année dans `NotesAcmaAuditeur`, visible avec la permission, même service.
- [ ] **Tests** : actions visibles selon le droit, téléchargement, refus motivé.
