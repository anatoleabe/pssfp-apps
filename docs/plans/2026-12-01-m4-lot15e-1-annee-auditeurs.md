# Année académique dans « Gestion des auditeurs » — plan (lot 15e, PR 1)

> Exécution : superpowers:executing-plans. Spec : `docs/specs/module-4-lot15e-releves-acma.md` §5.1.

**But.** Ajouter un sélecteur « Année académique » devant les onglets de la liste des auditeurs :

- par défaut, l'année en cours ;
- les onglets, les pastilles et l'export suivent l'année choisie.

**Architecture.**

- Une propriété Livewire `annee` sur `ListAuditeurs`, liée à l'adresse (`?annee=`).
- `getTabs()` dépend de cette année.
- La liste déroulante est rendue par le crochet Filament `RESOURCE_PAGES_LIST_RECORDS_TABS_START`, limité à `ListAuditeurs`.

## Contraintes

- **Valeurs du sélecteur.**
  - Par défaut : `AnneeEnCours::annee()`.
  - Options : les années distinctes de `inscriptions_annuelles`, de la plus récente à la plus ancienne, l'année en cours étant toujours présente ; puis `toutes`, libellé « Toutes les années ».
- **Onglets pour une année choisie.**
  - « Tous » : les inscrits de l'année.
  - « Inscrits en M1 » et « Inscrits en M2 » : les inscrits de l'année à ce niveau.
  - « Non inscrits en <année> » : les auditeurs sans inscription cette année-là.
- **Onglets pour « Toutes les années ».**
  - « Tous » : tous les auditeurs.
  - M1 et M2 : le niveau de la dernière inscription (`inscriptionCourante`).
  - Pas d'onglet « Non inscrits ».
- **Sans année en cours configurée** : aucun onglet (comme aujourd'hui).

## Points de vigilance (testés)

1. Une adresse `?annee=abc` revient à l'année en cours, sans erreur.
2. Passer à « Toutes les années » depuis l'onglet « Non inscrits » ramène à l'onglet « Tous ».
3. L'export reprend l'année choisie, dans sa description comme dans ses lignes.
4. Les pastilles changent avec l'année : le cache des onglets est vidé.
5. Une année sans inscription donne une liste vide et des pastilles à 0.

## Tâche 1 — Onglets par année choisie

**Fichiers.**

- `backend/app/Filament/Resources/AuditeurResource/Pages/ListAuditeurs.php`
- `backend/resources/views/filament/scolarite/selecteur-annee.blade.php` (nouveau)
- `backend/app/Providers/Filament/AdminPanelProvider.php` (crochet)
- `backend/tests/Feature/Filament/ListeAuditeursTest.php`

**Interfaces.**

- `ListAuditeurs::TOUTES = 'toutes'`
- `public ?string $annee`, avec `#[Url(as: 'annee')]`
- `public static function optionsAnnees(): array<string, string>`
- `public function anneeChoisie(): ?string`, qui rend null pour « Toutes les années ».

**Étapes.**

- [ ] **1. Écrire les tests qui doivent échouer.** L'aide `$inscrit` est déplacée dans `beforeEach`.
  - Année par défaut et options : `['2026-2027', '2025-2026', 'toutes' => 'Toutes les années']`.
  - Choix de 2025-2026 :
    - « Tous » ne montre que l'ancien ;
    - « M1 » montre l'ancien ;
    - « Non inscrits » montre les inscrits de 2026-2027 ;
    - le libellé « Non inscrits en 2025-2026 » est affiché.
  - « Toutes les années » depuis « Non inscrits » :
    - l'onglet actif devient « Tous » ;
    - tout le monde est visible ;
    - l'onglet « Non inscrits en » n'est plus affiché.
  - `?annee=abc` donne l'année en cours.
  - L'export annonce « Année 2025-2026 ».
- [ ] **2.** Lancer `php artisan test --filter=ListeAuditeursTest` : les tests échouent.
- [ ] **3. Implémenter dans `ListAuditeurs`.**
  - `mount()` normalise l'année.
  - `updatedAnnee()` :
    - normalise l'année ;
    - vide le cache des onglets (`unset($this->cachedTabs)`) ;
    - passe à « Tous » si l'onglet actif disparaît ;
    - appelle `resetPage()`.
  - `getTabs()` construit les onglets selon l'année.
  - `descriptionExport()` cite l'année.
- [ ] **4. Vue du sélecteur et crochet.**
  - `<x-filament::input.select wire:model.live="annee">`, avec le libellé visible « Année académique ».
- [ ] **5. Vérifier.**
  - Lancer `php artisan test --filter='ListeAuditeursTest|AuditeurResourceTest|EtiquettesAuditeursTest'` : les tests passent.
  - Contrôler à l'écran : le sélecteur est devant « Tous », il fonctionne au clavier, et `?annee=` apparaît dans l'adresse.
- [ ] **6.** Lancer Pint, puis faire un commit Conventional Commits.
