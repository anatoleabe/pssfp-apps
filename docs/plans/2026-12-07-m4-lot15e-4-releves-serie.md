# Lot 15e, PR 4 : relevés d'une année en série (07/12/2026)

Spec : `docs/specs/module-4-lot15e-releves-acma.md` §5.5 (décisions R4 et R7 du 01/12/2026). Accord du chef de projet :
« fais toutes les étapes une après les autres, rédige le plan et code » ; reprise le 07/12 (« en attendant, tu peux avancer ? »).

## Règles

1. **Action** « Relevés d'une année » en tête de « Archives ACMA », réservée à `lmd.releves_profils_delivrer`
   (`DocumentsHistoriques::PERMISSION`). On choisit l'année et le niveau (M1, M2).
2. **Aperçu** avant lancement : nombre d'inscriptions, nombre de relevés possibles, refusés regroupés par motif
   (`DocumentsHistoriques::indisponibilite()`). Avant le gel, tout est refusé (« archive non gelée ») : le lancement est désactivé.
3. **Production en file d'attente** : tâches de 25 relevés au plus, puis une tâche d'assemblage, enchaînées (`Bus::chain`).
   `timeout` 80 s, sous le `retry_after` de 90 s. Chaque tâche est rejouable : `obtenir()` rend le relevé déjà délivré, et le
   résultat d'une inscription déjà notée n'est pas réécrit (délivré, réutilisé, refusé avec motif).
4. **Liasse** : page de garde (année, niveau, nombres ; refusés avec matricule et motif ; « admis sans toutes les UE » à
   vérifier, matricule seul ; aucun nom), puis les fichiers scellés eux-mêmes, dans l'ordre alphabétique du nom, fusionnés
   avec FPDI (+ `setasign/fpdf`, MIT). Stockage privé, non scellée, téléchargeable par son auteur seul pendant 7 jours,
   puis purgée par `model:prune` (fichier compris).
5. **Suivi** : table `acma_liasses_releves` (uuid, auteur, année, niveau, statut `en_attente|en_cours|prete|echec`,
   résultats par inscription, nombres, chemin, expiration). L'action « Mes liasses » liste celles de l'utilisateur, avec
   statut et « Télécharger ». Pas de notification en base (#198). Une seule liasse en cours par auteur, année et niveau.
   Le téléchargement passe par une route du panneau (`TelechargerLiasseController`), en flux : 31,5 Mo pour 292 relevés à l'essai.
6. **Journal** `archives` : année, niveau, nombres délivrés, réutilisés, refusés ; aucun nom.

## Étapes

1. Migration et modèle `AcmaLiasseReleves` (prunable), dépendance `setasign/fpdf`.
2. Service `ReleveSerie` : inscriptions de l'année et du niveau (ordre alphabétique), aperçu, lancement, traitement d'un lot,
   assemblage (page de garde DomPDF + FPDI). Tests : ordre, réutilisation sans nouveau numéro, page des refusés,
   R7, lot rejoué sans doublon, droits.
3. Tâches `ProduireLotReleves`, `AssemblerLiasseReleves` ; échec de la chaîne → statut `echec`.
4. Actions Filament (« Relevés d'une année », « Mes liasses ») ; téléchargement réservé à l'auteur, non expiré. Tests.
5. Essai sur les données locales (temps de l'aperçu et d'un lot), relectures, PR. Déploiement : `composer install --no-dev`
   en plus de la séquence habituelle, et une migration.
