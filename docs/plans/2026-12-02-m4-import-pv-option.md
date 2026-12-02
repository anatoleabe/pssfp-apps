# Import des décisions d'un PV : choisir la bonne inscription

> Spec : [module-4-lot15e-releves-acma.md](../specs/module-4-lot15e-releves-acma.md) §5.3. Accord du chef de projet le 02/12/2026.
> Branche : `fix/import-pv-double-inscription`.

**Défaut.** Pour une année et un niveau, `ImportDecisionsPv::inscriptions()` indexe les inscriptions par matricule : quand ACMA en porte plusieurs (M2, deux options la même année), la dernière l'emporte sans le dire. La décision du PV peut être écrite sur la mauvaise option. Aucune décision n'a encore été importée en production.

## Règles

- Le fichier accepte une colonne facultative `option` : `ACFP`, `EPGP`, `FFCP`, `MPP`, `GTFP` ou `TC` (casse et espaces ignorés ; `AC` et `GTFPL`, écrits sur les PV, valent `ACFP` et `GTFP`). Une option illisible rend la ligne « illisible ».
- Une seule inscription pour le matricule, sans option dans la ligne : elle reçoit la décision (comportement inchangé).
- Option donnée : seule l'inscription de cette option est visée.
- Plusieurs inscriptions sans option dans la ligne, ou option absente d'ACMA pour ce matricule : catégorie **« Option à préciser »**, rien n'est écrit ; l'aperçu montre les options d'ACMA.
- Un matricule peut figurer deux fois dans le fichier si chaque ligne porte une option différente ; sinon « doublon ».
- « Sans décision dans ACMA et absentes du fichier » se compte par inscription : une seconde inscription non visée y figure avec son option.

## Étapes

1. Tests Pest du service (double inscription, option donnée, option inconnue ou illisible, deux lignes d'un même matricule, inscription seule sans option, inscription non visée listée, ancien aperçu sans clé `option`).
2. `ImportDecisionsPv` : lecture de la colonne, rangement par inscription, catégorie `ambigu`.
3. Écran : aperçu (options d'ACMA), modèle de fichier, texte de la fenêtre. Test Livewire.
4. Spec §5.3 mise à jour ; colonne `option` ajoutée aux brouillons, hors dépôt.
5. Pint, tests du groupe `acma` et de l'écran des archives, relecture, PR.
