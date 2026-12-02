# Relevés au format retenu — plan (profil académique, étape 1 ; reprise de la PR #202)

> Spec : `docs/specs/module-4-profil-academique.md` (P1, P2, P7). Exécution : superpowers:executing-plans.

**But.** Le relevé d'après l'archive (RH-) et le relevé de la plateforme (RN-) partagent la présentation des relevés ACMA :

- grades, MGP et mention calculés avec la grille nationale ;
- une seule permission pour les délivrer.

## Contraintes

- **Permission unique.**
  - `lmd.releves_profils_delivrer` (module LMD, sensible), libellée « Délivrer les relevés de notes et les profils académiques (plateforme et archive) ».
  - Par défaut : super_admin et admin.
  - L'écran des rôles permet de l'accorder à la scolarité.
  - Elle remplace `archives.documents_delivrer` (PR #202 non déployée : la migration est réécrite).
- **Grille.** `RegleEvaluation::gradeNational(float $note): ?array` lit `GRILLE_GRADES`.
  - **Grade d'une UE** : celui de sa note dans la grille.
  - **MGP** : sur les UE acquises et notées, pondérée par leurs crédits, comme `CalculScenario`.
  - **Mention** : appréciation de la moyenne si la décision est admis.
  - **Décision par UE** : CA ou NC.
- **Libellés de la formation.** `config/formation.php`, qui contient `filiere` = « Master en finances publiques » et `diplome` = « Master professionnel en finances publiques ». Domaine et mention restent nuls, en attente du chef de projet.
- **Présentation.** Une vue partagée `pdf/lmd/_releve.blade.php` reçoit un tableau normalisé :
  - `titre`, `annee` ;
  - `identite` : nom, naissance, lieu, nationalité, matricule, niveau, filière, spécialité ;
  - `ues` : code, intitulé, intitulé anglais, crédits, note, grade, semestre et session, décision ;
  - `totaux` : crédits, moyenne, MGP, mention, décision ;
  - `source`.

  Elle ajoute l'en-tête `_entete`, la vérification `_verification`, la mention « un seul exemplaire » et le signataire « Le Chef de la scolarité ».
- **Le relevé de la plateforme garde ses données** (délibération, semestres numérotés selon la promotion, rang absent du PDF). Seule sa présentation change.

## Étapes

- [ ] **1.** Écrire les tests qui doivent échouer :
  - relevé d'archive : grade B- pour 12,00, MGP sur les UE acquises, mention « Assez bien », décision CA ou NC, intitulé anglais, nationalité, filière et spécialité ;
  - relevé de la plateforme : nouvelle présentation, semestres toujours numérotés selon la promotion ;
  - permission : responsable refusé par défaut, accepté une fois le droit accordé.
- [ ] **2.** Implémenter :
  - permission, migration, carte des modules et seeder ;
  - `gradeNational`, `config/formation.php` ;
  - vue partagée ;
  - `DocumentsHistoriques::donnees` complété ;
  - `DocumentsOfficiels::pdf` du relevé sur la vue partagée.
- [ ] **3.** Lancer les suites des documents LMD, de l'archive et de la reprise. Contrôler le PDF d'essai à l'écran.
- [ ] **4.** Commit sur la branche de la PR #202, puis mise à jour de la description de la PR.
