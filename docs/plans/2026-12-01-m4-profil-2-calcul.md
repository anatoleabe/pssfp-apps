# Profil académique, étape 2 : calcul du profil (CalculProfil, ProfilAcademique)

> Spec : [module-4-profil-academique.md](../specs/module-4-profil-academique.md) §3 et §4 (étape 2). Proposition validée le 01/12/2026 (règles R1 à R9, décisions P1 à P7).
> Branche : `feat/profil-2-calcul`, empilée sur `feat/lot15e-3-releve-historique` (PR #202).

**But.** Un assembleur en lecture seule rend le profil d'un auditeur (plateforme et archive) ou d'un ancien sans compte (archive seule). Il produit un objet immuable : identité, une tranche par année, niveau et option, les diplômes suivis avec leurs crédits capitalisés, les éligibilités indicatives. Cette étape n'apporte ni écran ni PDF (étapes 3 et 4). Rien n'est écrit en base.

## Contraintes

- Une seule source par année (R1) : la plateforme si l'inscription y est, sinon l'archive. 2026-2027 n'est jamais lu d'ACMA.
- Diplômes (R2, R3) : un seul M1, et un diplôme par option de M2. Chaque diplôme demande 60 crédits. Une UE (même code) ne compte qu'une fois par diplôme, dans l'année où elle est acquise.
- Moyenne et décision d'une année : celles du jury (R4).
  - Côté plateforme : la dernière délibération annuelle arrêtée et publiée, dans l'ordre admission, puis rattrapage, puis normale.
  - Côté archive : le PV transcrit, sinon ACMA.
  - La moyenne recalculée n'est jamais rendue.
- Grade et MGP (P1) : grille nationale (`RegleEvaluation::gradeNational`). La MGP est pondérée par les crédits des UE acquises. Ce calcul est mis en commun avec `DocumentsHistoriques`, qui ne le refait plus de son côté.
- Provisoire (R6) : une délibération arrêtée mais non publiée rend la tranche « provisoire ». Une délibération en simulation est ignorée.
- Note absente : `null`, avec le libellé « non saisie », hors moyennes et hors crédits (R7).
- Moyenne de cycle (P3) : (M1 × crédits M1 + M2 × crédits M2) / somme des crédits. Elle n'est calculée que si le M1 est admis et le M2 de l'option admis.
- Éligibilités (R8), indicatives, au vu des crédits :
  - passage en M2 : 60 crédits de M1 ;
  - soutenance : 44 crédits de M2 dans l'option ;
  - diplôme : 60 + 60.
- Rang (P6) : il n'est pas calculé à cette étape.
- Le service de lecture de l'archive ne lève pas d'exception pour une donnée incomplète : il la signale, par exemple « conflit non arbitré » ou « décision non enregistrée ». Les refus de délivrance restent dans `DocumentsHistoriques`.

## Fichiers

| Fichier | Rôle |
|---|---|
| `app/Support/Profil/LigneUe.php` | UE d'une tranche (readonly) : code, intitulé, intitulé EN, crédits, note ?float, semestre, session, acquise, mode (`acquise`, `jury`, `capitalisee`, `non_acquise`, `conflit`) |
| `app/Support/Profil/Tranche.php` | Année, niveau, code et libellé d'option, clé de diplôme, source (`plateforme`, `acma`), statut (`definitive`, `provisoire`, `sans_decision`), UE, moyenne, MGP, mention, code et libellé de décision, provenance de la décision, signalements |
| `app/Support/Profil/Diplome.php` | Clé (`M1`, `M2-ACFP`…), libellé, crédits capitalisés, crédits requis, UE restantes, tranches |
| `app/Support/Profil/Profil.php` | Identité (nom, naissance, lieu, nationalité, matricule, promotion, 1re inscription), tranches, diplômes, moyenne de cycle par option de M2, éligibilités |
| `app/Services/Lmd/CalculProfil.php` | Fonctions pures, sans base : `mgp(list<LigneUe>): ?float`, `mention(?float, ?string decision): ?string`, `cleDiplome(niveau, ?option): string`, `diplomes(list<Tranche>): list<Diplome>`, `moyenneCycle(?Tranche m1, ?Tranche m2): ?float`, `eligibilites(list<Diplome>): array` |
| `app/Services/Lmd/TranchesPlateforme.php` | Tranches d'un `Auditeur` d'après ses inscriptions et délibérations ; les UE viennent de `ResultatsAuditeur::ues()` |
| `app/Services/Acma/TranchesArchive.php` | Tranches d'un ou plusieurs `AcmaDossier` (non retirés). Reprend `ues`, `moyenne` et `decision` de `DocumentsHistoriques` et `ArchivesAcma`, sans exception. `DocumentsHistoriques` délègue sa MGP à `CalculProfil::mgp` |
| `app/Services/Lmd/ProfilAcademique.php` | `pourAuditeur(Auditeur): Profil`, `pourDossierArchive(AcmaDossier): Profil` : applique R1 et assemble |
| `tests/Unit/Lmd/CalculProfilTest.php` | Fonctions pures |
| `tests/Feature/Lmd/ProfilAcademiqueTest.php` | Scénarios des deux sources |

## Étapes

1. **Objets du profil et CalculProfil**, tests unitaires d'abord :
   - MGP pondérée ;
   - mention seulement si admis ou AS ;
   - UE de même code comptée une fois, dans l'année d'acquisition ;
   - UE capitalisée au redoublement non recomptée ;
   - note nulle hors crédits ;
   - deux options de M2, donc deux diplômes ;
   - moyenne de cycle (et null si M2 non admis) ;
   - éligibilités à 59, 60, 43 et 44 crédits.
2. **TranchesArchive** et délégation de la MGP de `DocumentsHistoriques`. Tests :
   - PV transcrit (moyenne et référence) ;
   - cohorte sans décision, donc statut `sans_decision` ;
   - conflit non arbitré, donc mode `conflit` hors crédits ;
   - rattrapage, avec la session « Rattrapage » ;
   - inscription retirée de la source, ignorée.

   Les tests du relevé d'archive (ReleveHistoriqueTest) restent verts.
3. **TranchesPlateforme**. Tests :
   - délibération publiée, donc tranche définitive ;
   - arrêtée non publiée, donc provisoire ;
   - simulation ignorée ;
   - rattrapage qui prime sur la session normale ;
   - inscription sans délibération, donc `sans_decision`.
4. **ProfilAcademique**. Tests de scénarios :
   - M1 dans ACMA et M2 sur la plateforme : deux sources, crédits additionnés une fois ;
   - M2 refait dans une autre option : deux diplômes ;
   - même année présente dans les deux sources : la plateforme l'emporte ;
   - 2026-2027 dans ACMA, ignoré ;
   - ancien sans compte : profil depuis le dossier d'archive ;
   - auditeur sans inscription : profil vide, sans erreur.
5. **Vérification** :
   - Pint ;
   - tests Acma, Lmd et Unit, en `--processes=2` ;
   - relecture par sous-agent (code et base) ;
   - mise à jour de la spec si une découverte l'impose ;
   - PR empilée sur #202.

## Points de vigilance (non couverts ailleurs)

- Un auditeur relié à **deux dossiers d'archive** (fiches fusionnées) : les tranches des deux sont lues, et une même année ne figure qu'une fois. En cas de doublon entre dossiers, la tranche est signalée « en double dans l'archive » et n'est pas comptée.
- Année « deux niveaux la même année » dans ACMA (`deux_niveaux_meme_annee`) : chaque niveau donne sa propre tranche.
- Parcours d'archive inconnu de la plateforme : le libellé reste le code et le diplôme garde sa clé `M2-<code>`.
- N+1 : chargement groupé des inscriptions, résultats, unités et compléments, et un seul appel `ResultatsAuditeur` par résultat retenu.
