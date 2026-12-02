# Profil académique, étape 5 : demande de l'auditeur et autorisation

> Spec : [module-4-profil-academique.md](../specs/module-4-profil-academique.md) §2 (P2, P5) et §4, étape 5. Accord du chef de projet le 02/12/2026 (« rédige le plan et code »).
> Branche : `feat/profil-5-demande`. Constat du 02/12 en production : aucune délibération publiée, aucun relevé délivré, aucune requête.

**But.** L'auditeur demande ses relevés et son profil depuis « Mes requêtes » ; l'administrateur autorise, ce qui délivre le document scellé ; l'auditeur le télécharge dans son espace. Le téléchargement libre du relevé 2026-2027 prend fin (P5). L'attestation de réussite et le certificat ne changent pas.

## Règles

- **Documents** : relevé d'une délibération publiée (`releve_notes`), relevé d'une année de l'archive ACMA (`releve_archive`, avant 2026-2027, d'un dossier d'archive lié à l'auditeur), profil synthétique, profil détaillé.
- **Demande** : réservée à ce que l'auditeur peut demander ; une seule demande ouverte ou un seul document en vigueur par objet. Ni la délibération ni l'année d'un autre auditeur ne sont acceptées.
- **Circuit** : déposée, puis aussitôt « En traitement », sans agent (elle ne se cote pas : elle attend l'autorisation). L'auditeur peut l'annuler tant qu'elle n'est ni autorisée ni refusée.
- **Autorisation** : permission `lmd.releves_profils_delivrer` (P2), vérifiée par le service. Elle délivre par les services existants, avec leurs contrôles (en règle, archive gelée, décision présente…). Un contrôle refusé s'affiche et la demande reste en attente. Refus motivé (10 caractères au moins).
- **Téléchargement** : par la requête seulement ; document non révoqué, auditeur présent et en règle. Un document révoqué se redemande.
- **Écran** : une demande officielle n'offre ni cotation ni dépôt d'un PDF ; pastille pour les titulaires de la permission. `REQ_RETARD` (relance de l'agent) ignore ces demandes.

## Étapes

1. Migration (`deliberation_id`, `acma_inscription_id`, `document_delivre_id` ; types et cohérence en base) et modèle.
2. Service `DemandesOfficielles` (documents demandables, dépôt, autorisation, refus). Tests Pest.
3. API « Mes requêtes » et « Mes résultats » : choix, dépôt, téléchargement, fin du téléchargement libre. Tests.
4. Écran d'administration : autoriser, refuser, politique, pastille. Tests Livewire.
5. Portail : choix du document dans le formulaire, lien depuis « Mes résultats » (fr, en). Playwright.
6. Pint, tests `lmd`/`applications`, relectures sécurité et accessibilité, PR.
