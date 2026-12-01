# Profil académique, étape 3 : onglet « Profil académique »

> Spec : [module-4-profil-academique.md](../specs/module-4-profil-academique.md) §4, étape 3. Maquette de l'onglet : proposition du 01/12/2026, https://claude.ai/artifact/JahNdjyzizwJu1PxrtcTXm.
> Branche : `feat/profil-3-ecran`, empilée sur `feat/profil-2-calcul`.

**But.** Afficher le profil calculé à l'étape 2 dans un onglet de la fiche de l'auditeur, placé entre « Parcours et notes » et « Documents ». Le même écran s'affiche dans la fiche d'archive d'un ancien. L'écran ne calcule rien : il présente `Profil`. Aucun PDF n'y est produit (étape 4).

## Règles d'affichage

- **Accès** : un droit propre au profil, identique sur les deux fiches, parce que le profil consolide la plateforme et l'archive. Il faut `lmd.consulter` ou `lmd.releves_profils_delivrer`, plus l'accès à la fiche affichée (`view_auditeur` ou `archives.consulter`). Sont ainsi admis l'administrateur et la scolarité ; le point focal, l'enseignant et le service financier n'y ont pas accès.
  - La règle est vérifiée au montage et à chaque nouveau rendu ; les modèles sont verrouillés (`#[Locked]`).
  - Le composant est chargé après la fiche (`lazy`), comme l'historique.
- **En-tête** :
  - identité : nom, matricule, naissance, nationalité, 1re inscription ;
  - formation, d'après `config/formation.php` (« Master professionnel en Finances publiques ») ;
  - une carte par diplôme suivi, avec ses crédits capitalisés / 60, une barre de progression accessible (texte et `aria-valuenow`) et sa dernière décision.
- **Tableau des années**, une ligne par tranche :
  - colonnes : année, niveau · option, moyenne, MGP, crédits, mention, décision, source ;
  - le statut est affiché en badge : « provisoire » ou « sans décision » ;
  - la ligne est dépliable, avec ses UE : code, intitulé, crédits, note (« non saisie » si absente), grade, semestre, session, validation (CA, NC, CA (jury), capitalisée en AAAA, « en conflit »).
- **Semestres délibérés** (plateforme) : moyenne et décision, sous la ligne de l'année.
- **Rang** (P6) : à l'écran seulement, pour les années délibérées sur la plateforme. On lit `resultats_annuels.rang` de la délibération retenue, et ce rang n'est jamais passé à un PDF. Il s'ajoute à `Tranche` sous le nom `rang`, avec null pour ACMA.
- **Reste à capitaliser** : UE restantes par diplôme. Moyenne de cycle par option, quand elle existe.
- **Éligibilités** : passage en M2, soutenance, diplôme, sous l'intitulé « indicatif : la décision du jury prime » (R8).
- **Signalements** : un encadré par tranche (décision à transcrire, conflit à arbitrer, délibération non publiée), avec, quand elle existe, l'action pour corriger dans la fiche d'archive.
- **Libellés** : en français, sans jargon interne ; jamais le mot « tranche » à l'écran (« année »).
- **Accessibilité** :
  - tableaux avec `caption` et `scope` ;
  - badges avec texte, pas de couleur seule ;
  - titres de niveau 3 et 4 sous l'onglet ;
  - contraste AA en mode clair et en mode sombre.

## Fichiers

| Fichier | Rôle |
|---|---|
| `app/Livewire/ProfilAcademiqueVue.php` | Composant `lazy` : `mount(?Auditeur $auditeur, ?AcmaDossier $dossier)`, droits, appel de `ProfilAcademique` |
| `resources/views/livewire/profil-academique.blade.php` | Rendu |
| `app/Support/Profil/Tranche.php`, `TranchesPlateforme.php` | Ajout du rang, sur la plateforme seulement |
| `AuditeurResource.php` | Onglet « Profil académique » entre « Parcours et notes » et « Documents » |
| `ArchiveAcmaResource.php` | Onglet « Profil académique » après « Années et résultats » |
| `tests/Feature/Lmd/ProfilAcademiqueVueTest.php` | Droits et rendu |

## Étapes

1. **Rang dans `Tranche`** (plateforme seulement). Tests : il est rendu pour une délibération publiée, et il vaut null pour ACMA.
2. **Composant et vue**. Tests, avec Livewire :
   - admin, responsable de scolarité et agent de scolarité voient l'onglet ;
   - le point focal et l'enseignant reçoivent un 403 ;
   - « provisoire » est affiché ;
   - une note absente s'affiche « non saisie » ;
   - « indicatif » est présent ;
   - ni le matricule ni le nom d'un autre auditeur n'apparaissent.
3. **Onglets des deux fiches**. Test : l'onglet apparaît sur chaque fiche, et le composant est rendu en différé.
4. **Vérification** :
   - Pint et tests ;
   - relecture par a11y-reviewer et filament-reviewer ;
   - capture d'écran sur le serveur local (mode clair et mode sombre, largeur téléphone) ;
   - PR empilée.
