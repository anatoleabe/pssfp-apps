<?php

declare(strict_types=1);

namespace App\Services\Lmd;

/** Permissions du module « Parcours LMD » (spec module 4, lot 4). */
final class PermissionsLmd
{
    public const CONSULTER = 'lmd.consulter';

    public const REFERENTIEL = 'lmd.referentiel';

    public const INSCRIRE = 'lmd.inscrire';

    public const VALIDER_MAQUETTE = 'lmd.maquette_valider';

    public const REGLES = 'lmd.regles';

    /** Changer la spécialité d'un auditeur ; en M2, son parcours suit (administrateurs, 27/11/2026). */
    public const CHANGER_SPECIALITE = 'lmd.specialite_changer';

    public const NOTES_SAISIR = 'lmd.notes_saisir';

    public const NOTES_VERROUILLER = 'lmd.notes_verrouiller';

    public const NOTES_ROUVRIR = 'lmd.notes_rouvrir';

    public const NOTES_ENSEIGNANT = 'lmd.notes_enseignant';

    /** Point focal de classe (lot 16b) : assiduité et contrôle continu des cours de ses classes. */
    public const POINT_FOCAL = 'lmd.point_focal';

    public const DEROGATION_RATTRAPAGE = 'lmd.derogation_rattrapage';

    public const DELIBERATION_PREPARER = 'lmd.deliberation_preparer';

    public const DELIBERATION_ARRETER = 'lmd.deliberation_arreter';

    public const DELIBERATION_PUBLIER = 'lmd.deliberation_publier';

    public const JURY_SIGNER = 'lmd.jury_signer';

    public const DOCUMENTS_REVOQUER = 'lmd.documents_revoquer';

    public const DOCUMENTS_LEVER = 'lmd.documents_lever';

    /** Relevés de notes et profils académiques, plateforme et archive (spec du profil académique, P2) : l'administrateur par défaut. */
    public const RELEVES_PROFILS = 'lmd.releves_profils_delivrer';

    /** Délivrer le certificat de scolarité depuis la fiche de l'auditeur (spec lot 25). */
    public const CERTIFICAT_DELIVRER = 'lmd.certificat_delivrer';

    public const REQUETES_TRAITER = 'lmd.requetes_traiter';

    public const REQUETES_COTER = 'lmd.requetes_coter';

    public const REQUETES_JURY = 'lmd.requetes_jury';

    public const REQUETES_VALIDER = 'lmd.requetes_valider';

    public const ANONYMAT_GERER = 'lmd.anonymat_gerer';

    public const ANONYMAT_SAISIR = 'lmd.anonymat_saisir';

    public const ASSIDUITE = 'lmd.assiduite';

    public const MEMOIRES_SUIVRE = 'lmd.memoires_suivre';

    public const MEMOIRES_ATTESTER = 'lmd.memoires_attester';

    public const CALENDRIER_PREPARER = 'lmd.calendrier_preparer';

    public const CALENDRIER_REAJUSTER = 'lmd.calendrier_reajuster';

    public const CALENDRIER_SIGNER = 'lmd.calendrier_signer';

    public const ACTES_PRODUIRE = 'lmd.actes_produire';

    public const ACTES_SIGNER = 'lmd.actes_signer';

    public const EMPLOIS_DU_TEMPS = 'lmd.emplois_du_temps';

    public const PROGRAMMATION = 'lmd.programmation';

    public const PROGRAMMATION_VALIDER = 'lmd.programmation_valider';

    public const PROGRAMMATION_REPONDRE = 'lmd.programmation_repondre';

    /** Lot 13a : pointages de tous les enseignants, statut des dossiers de paie, suivi des heures. */
    public const POINTAGE = 'lmd.pointage_enseignants';

    /** Lot 13a : pointer ses propres séances (enseignant). */
    public const EMARGER = 'lmd.pointage_emarger';

    /** Lot 13a : NIU, banque et compte de virement des enseignants (service financier). */
    public const DOSSIER_PAIE = 'lmd.dossier_paie';

    /** Lot 13b : barème proposé, préparation et génération des états de paie. */
    public const PAIE_PREPARER = 'lmd.paie_preparer';

    /** Lot 13b : valider le barème, vérifier, transmettre et rejeter un état de paie. */
    public const PAIE_VERIFIER = 'lmd.paie_verifier';

    /** Lot 13b : visa du contrôleur interne (si le paramètre l'exige). */
    public const PAIE_VISER = 'lmd.paie_viser';

    /** Lot 13b : prise en charge et paiement d'un état de paie (service financier). */
    public const PAIE_PAYER = 'lmd.paie_payer';

    /** Lot 13c-2 : contrôle de gestion (coûts, tableau de bord mensuel, dossiers en retard), direction et service financier. */
    public const CONTROLE_GESTION = 'lmd.controle_gestion';
}
