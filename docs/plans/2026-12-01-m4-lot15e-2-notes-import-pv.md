# Notes ACMA sur la fiche et import des décisions d'un PV — plan (lot 15e, PR 2)

> Exécution : superpowers:executing-plans. Spec : `docs/specs/module-4-lot15e-releves-acma.md` §5.2, §5.3, décision R5.

**But.**

- Voir les notes d'ACMA, par année et par UE, sur la fiche de l'auditeur lié.
- Reporter en une fois les décisions d'un PV signé, avec un aperçu avant l'enregistrement.

## Contraintes

- **Droits.**
  - L'import exige `archives.completer`.
  - Les notes sur la fiche exigent `archives.consulter` et le droit de voir l'auditeur.
- **Journal.** L'import n'écrit qu'**une** entrée dans le journal `archives` (`decisions_pv_importees`). Elle porte l'année, le niveau, la référence du PV et le nombre de lignes par catégorie. Ni nom, ni matricule, ni note.
- **Écriture.** Les compléments `decision` et `moyenne` sont écrits par ligne avec les contrôles de `transcrireDecision`. Tout ou rien.
- **Décisions acceptées.** `admis` ; `non admis` (ou `non_admis`, ou `ajourné`). La casse, les accents et les espaces sont ignorés.
- **Moyenne.** Vide : aucune moyenne (`SANS_MOYENNE`). Sinon de 0 à 20, la virgule étant acceptée.
- **Fichier.** `.xlsx` ou `.csv`. La première ligne porte les en-têtes `matricule`, `decision`, `moyenne` ; « décision » avec accent est accepté. 2 000 lignes au plus, 10 Mo au plus.
- **Catégories de l'aperçu.**
  - `a_transcrire`
  - `identique`
  - `differente`
  - `deja_transcrite`
  - `inconnu`
  - `invalide`
  - `doublon`
  - Les « sans ligne » sont listés à part.
- **Fraîcheur.** L'aperçu est recalculé au moment de l'enregistrement : une transcription faite entre-temps n'est jamais écrasée.
- **Fichier lu une seule fois.** Les lignes lues sont gardées en cache 30 min, sous un jeton lié à l'utilisateur. Le fichier n'est pas conservé.

## Tâche 1 — Service d'import

**Fichiers.**

- `app/Services/Acma/ImportDecisionsPv.php` (nouveau)
- `app/Services/Acma/ArchivesAcma.php`
- `tests/Feature/Acma/ImportDecisionsPvTest.php`

**Interfaces.**

- `ImportDecisionsPv::lire(string $chemin, string $nomOriginal): list<array{ligne:int, matricule:string, decision:string, moyenne:string}>`. Lève `InvalidArgumentException` avec un message pour l'utilisateur.
- `ImportDecisionsPv::apercu(string $annee, string $niveau, array $lignes): array{lignes: list<array{ligne:int, matricule:string, categorie:string, decision:?string, moyenne:?string, inscription_id:?int}>, comptes: array<string,int>, sans_ligne: list<string>}`
- `ImportDecisionsPv::enregistrer(string $annee, string $niveau, array $lignes, string $reference, string $motif, User $auteur): array<string,int>`. Rend les comptes ; le nombre de décisions écrites est `a_transcrire`.
- `ArchivesAcma::transcrireDecisionsPv(list<array{inscription: AcmaInscription, decision: string, moyenne: ?string}> $lignes, string $reference, string $motif, User $auteur, array $resume): int`

**Étapes.**

- [ ] **1. Écrire les tests qui doivent échouer.** Le jeu d'essai `TransitAcma` sert de base, sur 2025-2026 M1.
  - Chaque catégorie de l'aperçu.
  - Aucune écriture avant `enregistrer`.
  - L'écriture produit deux compléments par ligne et une seule entrée de journal, sans matricule.
  - Un second import du même fichier donne `deja_transcrite`.
  - Le droit `archives.completer` est exigé.
  - Un fichier sans colonne `matricule` est refusé.
  - Un fichier CSV avec des `;` est lu.
  - La virgule est acceptée dans la moyenne.
- [ ] **2. Implémenter.**
  - `lire` utilise PhpSpreadsheet (`Xlsx` ou `Csv` selon l'extension, données seules).
  - Les contrôles de la moyenne sont extraits de `transcrireDecision` dans une méthode privée commune.
  - `ajouter()` reçoit `journaliser: bool`.
- [ ] **3.** Les tests passent.

## Tâche 2 — Écran « Archives ACMA » : importer, aperçu, enregistrer

**Fichiers.**

- `app/Filament/Resources/ArchiveAcmaResource/ImportDecisionsPvActions.php` (nouveau)
- `ListArchivesAcma.php`
- `resources/views/filament/archives/apercu-import-pv.blade.php` (nouveau)
- `tests/Feature/Filament/ArchivesAcmaTest.php`

**Étapes.**

- [ ] **1. Tests.**
  - Un agent sans `archives.completer` ne voit pas l'action ; le responsable la voit.
  - Importer conduit à l'aperçu : les comptes sont affichés, puis « Enregistrer » écrit.
  - Le modèle de fichier se télécharge, avec les seuls en-têtes.
- [ ] **2. Implémenter.**
  - Le groupe d'en-tête « Décisions des PV » contient « Importer un PV » et « Modèle de fichier ».
  - « Importer un PV » demande l'année (années de l'archive), le niveau, la référence, le motif et le fichier (`storeFiles(false)`).
  - Après lecture, la page passe à l'action `confirmerImportPv` (méthode `confirmerImportPvAction()` de la page, hors en-tête). Elle montre l'aperçu (vue Blade, jusqu'à 50 matricules par catégorie) et enregistre.
- [ ] **3.** Les tests passent.

## Tâche 3 — Notes ACMA sur la fiche de l'auditeur

**Fichiers.**

- `app/Livewire/NotesAcmaAuditeur.php` (nouveau)
- `resources/views/livewire/notes-acma-auditeur.blade.php` (nouveau)
- `AuditeurResource.php` (section « Historique ACMA »)
- tests dans `ArchivesAcmaTest.php`

**Étapes.**

- [ ] **1. Tests.**
  - L'auditeur lié voit, par année : les UE (code, intitulé, crédits, note, session, acquise), la moyenne et la décision.
  - Un rôle sans `archives.consulter` reçoit 403.
  - La fiche ne lit pas les notes avant le chargement différé.
- [ ] **2. Implémenter.**
  - Composant paresseux, avec le même `placeholder` que `HistoriqueAuditeur`.
  - Les résultats vivants sont chargés en une requête avec `unite`.
  - Les années sont triées.
  - Un conflit de notes est signalé.
- [ ] **3. Vérifier.**
  - Les tests passent.
  - Pint.
  - Contrôle à l'écran.
  - Commit.
