# Profil académique : aperçu avant délivrance, UE capitalisées d'un M2, mise en page (03/12/2026)

Accord du chef de projet du 03/12/2026 : « 22EFP…: il faut mélanger les deux, c'est ce qui va lui faire 60 crédits » ; aperçu : « oui ».

## Constat

- Avant le gel de l'archive, aucun relevé ni profil ne peut être relu par la scolarité.
- Six dossiers ont fait leur M2 d'une même option sur deux années (par exemple le mémoire une année, les cours l'autre).
  Le diplôme compte bien 60 crédits dans le profil, mais le relevé et la page de l'année admise n'en montrent que 44.
- Deux défauts de mise en page : fin du N.B. seule sur une deuxième page, codes d'UE coupés en deux lignes.

## Règles

1. **UE capitalisées.** Le relevé (archive) et la page du profil d'un M2 **admis** reprennent les UE acquises les années
   précédentes du même dossier et de la même option, décision enregistrée, quand l'ensemble fait **exactement 60 crédits**.
   Elles portent « CA année ». Une UE ne figure qu'une fois : l'acquise de l'année l'emporte, la non acquise est remplacée.
   Sinon rien ne change. La moyenne et la mention restent celles du jury (R4) ; la MGP porte sur toutes les UE.
2. **Aperçu.** Mêmes droits (`lmd.releves_profils_delivrer`) et mêmes contrôles que la délivrance, sauf le gel. Filigrane
   « APERÇU SANS VALEUR » sur chaque page, ni numéro, ni code, ni QR ; rien n'est conservé ni révoqué. Chaque aperçu est journalisé.
3. **Mise en page.** Codes d'UE sur une ligne ; signature, vérification et N.B. ne se coupent pas ; le profil synthétique
   d'un parcours de deux ans tient sur une page.

4. **Relevé retenu.** Le relevé d'un M2 admis qui se compléterait à 60 crédits d'une année précédente sans décision, ou aux notes en
   conflit, attend cette décision : scellé, il ne changerait plus.

## Étapes

1. `TranchesArchive` : UE capitalisées (tests : réunion à 60, refus hors 60, autre option, année sans décision, doublon d'UE).
2. `DocumentsHistoriques` : mêmes UE au relevé ; `apercu()`.
3. `DocumentsProfil::apercu()` et filigrane partagé.
4. Boutons : onglet « Profil académique », fiche d'archive, onglet des notes ACMA de l'auditeur.
5. Vues PDF (mise en page), contrôle visuel, relectures, PR. Pas de migration.
