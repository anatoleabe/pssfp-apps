# Profil académique individuel (PAI) et relevés de notes délivrés par l'administration

> Décisions du chef de projet du 01/12/2026. Proposition et maquettes (auditeur fictif) : https://claude.ai/artifact/JahNdjyzizwJu1PxrtcTXm.
>
> Complète [le lot 15e](module-4-lot15e-releves-acma.md). Là où il en diffère, ce document fait foi (présentation des relevés, droits, grades).

## 1. Pourquoi

L'administration doit pouvoir produire, pour tout auditeur, de la plateforme comme de l'archive ACMA :

- son **relevé de notes** ;
- son **profil académique**, un document officiel qui consolide tout son parcours.

L'auditeur n'y accède que sur **demande**, après **autorisation**. Le profil n'est pas un formulaire : il consolide automatiquement ce que la plateforme et l'archive savent déjà.

## 2. Décisions

| N° | Sujet | Décision |
|---|---|---|
| P1 | Grades, MGP et mention des années ACMA | **Recalculés avec la grille nationale du LMD** (`RegleEvaluation::GRILLE_GRADES`), la même qu'en 2026-2027. Les lettres imprimées par ACMA ne sont pas reprises : elles sont décalées (12/20 imprimé D), alors que sa MGP et sa mention suivent la grille nationale. Remplace Q12 du lot 15 et R3 du lot 15e (« pas de grade ni de mention »). |
| P2 | Qui produit relevés et profils | Une seule permission, « délivrer relevés et profils ». Par défaut : **l'administrateur seul** (admin, super_admin). L'administrateur peut l'accorder à la scolarité depuis l'écran des rôles, sans code. La scolarité consulte l'écran du profil. |
| P3 | Moyenne de cycle du diplôme (D15) | Moyenne du M1 et du M2 de la spécialité, **pondérée par les crédits**. Affichée seulement quand les deux années sont décidées. |
| P4 | Libellés de la formation | Nomenclature des attestations de la FSEG (chef de projet, 02/12/2026), centralisée dans `config/formation.php`. Domaine LMD : Sciences économiques et de gestion (non imprimé). « Spécialité / Discipline » : Finances publiques (la mention LMD). « Option » : le parcours (Tronc commun en M1, l'une des cinq spécialités en M2). Diplôme : Master II professionnel. |
| P5 | Accès de l'auditeur | Sur **demande depuis son espace, puis autorisation**. Le téléchargement libre du relevé 2026-2027 après publication **prend fin** : il passe par le même circuit. |
| P6 | Rang | **À l'écran seulement**, jamais dans un PDF. |
| P7 | Présentation des relevés | Celle des relevés ACMA que connaissent les auditeurs. Pour ACMA comme pour la plateforme : <br>• en-tête bilingue ;<br>• identité avec nationalité, niveau, filière et spécialité ;<br>• colonnes Code, Intitulé (français, puis anglais s'il est connu), Crédits, Note, Grade, Semestre et session, Décision par UE ;<br>• totaux : crédits, moyenne sur 20, MGP sur 4, mention, décision ;<br>• QR de vérification ;<br>• mention « un seul exemplaire ». |

Les règles R1 à R9, les accès, le plan et les scénarios de test sont ceux de la proposition, amendés par les décisions ci-dessus.

## 3. Règles de calcul (rappel)

- **Une seule source par année.** La plateforme dès qu'elle a délibéré l'année (délibération arrêtée), et toujours à partir de 2026-2027 ; sinon l'archive. 2026-2027 n'est jamais repris d'ACMA. Précision de l'étape 2 : les inscriptions de 2025-2026 reprises sur la plateforme pour la scolarité n'y ont ni notes ni délibération, leurs résultats sont dans ACMA.
- **Le profil se découpe par année, niveau et spécialité.** Le M1 est unique ; chaque M2 prépare un diplôme distinct.
- **Crédits requis par diplôme** : 60 de M1 et 60 de M2 de la spécialité. Une UE ne compte qu'une fois par diplôme, dans l'année où elle est acquise, et seulement d'une année décidée (jamais d'un résultat provisoire). La décision du jury prime : une année admise complète le diplôme (60 crédits), une année « autorisé à soutenir » en donne au moins 44 ; l'écran indique alors les crédits d'UE réellement validés (admis sans toutes les UE, R7 du lot 15e).
- **Moyenne et décision d'une année** : celles du jury. Il s'agit de la délibération publiée, ou de la décision enregistrée dans ACMA, ou de celle transcrite d'un PV. La moyenne recalculée n'est jamais imprimée.
- **M2 fait sur deux années** (chef de projet, 03/12/2026) : le relevé d'archive et la page d'un M2 admis réunissent les UE acquises les années précédentes du même dossier et de la même option, quand l'ensemble fait exactement 60 crédits. Elles portent « CA année ». Moyenne et mention restent celles du jury ; la MGP porte sur toutes les UE.
- **Grade d'une UE** : grille nationale appliquée à la note.
- **MGP** : moyenne des points de la grille sur les UE acquises, pondérée par leurs crédits. C'est la formule de la plateforme (`CalculScenario`).
- **Mention de l'année** : appréciation de la grille pour la moyenne, quand la décision est admis ou autorisé à soutenir.
- **Décision par UE** : « CA » si l'UE est acquise, sinon « NC ». Règle PSSFP : acquise à 12/20, pas de CANT.
- **Résultats provisoires** : à l'écran seulement, jamais dans un PDF.
- **Note absente** : « non saisie », jamais 0.
- **Donnée manquante** : « non disponible ».
- **Éligibilités** : indicatives. La décision du jury prime.
- **Document délivré** : scellé et conservé, il reste reproductible dans sa version d'origine.

## 4. Étapes

1. **Relevés au format retenu** (P1, P2, P7) : relevé d'après l'archive (PR #202 reprise) et relevé de la plateforme sur la même présentation ; permission unique.
2. **Calcul du profil** : CalculProfil et ProfilAcademique, sur les deux sources.
3. **Écran** : onglet « Profil académique » de la fiche de l'auditeur et de la fiche d'archive.
4. **Documents** : PDF synthétique et détaillé, scellés (PS-, PD-).
5. **Demande et autorisation** depuis l'espace de l'auditeur, pour le relevé (2026-2027 compris) et le profil.
6. **Aperçu** (03/12/2026) : avant la délivrance, relevé d'archive et profil filigranés « APERÇU SANS VALEUR », aux mêmes droits et contrôles sauf le gel ; ni numéro, ni code, ni QR ; rien n'est conservé, chaque aperçu est journalisé.
7. **Phase 2** : assiduité, mémoire, graphiques, anglais. **Phase 3** : compétences, CLR 2.0 et Europass.
