import { getLocale } from 'next-intl/server';
import { contenuEnveloppe } from './enveloppe';

import type {
  ApiResult,
  Campagne,
  CandidatureProfile,
  Departement,
  Diplome,
  EmployeurPublicGroup,
  Pays,
  Region,
  RegisterCandidatPayload,
  RegisterCandidatResponse,
  Specialite,
  UniversitePays,
} from './types';

/**
 * Locale courante, ou `fr` hors contexte de requête (scripts, tests unitaires)
 * où `getLocale()` n'a pas de requête à interroger.
 */
async function currentLocale(): Promise<string> {
  try {
    return await getLocale();
  } catch {
    return 'fr';
  }
}

const API_BASE_URL = process.env.NEXT_PUBLIC_API_URL ?? 'http://localhost:8000/v1';

interface FetchOptions {
  revalidate?: number;
  signal?: AbortSignal;
  token?: string | null;
  headers?: Record<string, string>;
  /**
   * Force `cache: 'no-store'`. Utilisé pour les lectures authentifiées
   * spécifiques au candidat (PII) : ne JAMAIS mettre en Data Cache Next.js
   * une réponse `/applications/me` — sinon un candidat verrait des données
   * périmées après un auto-save (cf. bug « champ rempli affiché manquant »)
   * et les données sensibles resteraient en cache partagé côté serveur.
   */
  noStore?: boolean;
  /**
   * Budget réseau de l'appel, en millisecondes. Par défaut
   * `READ_TIMEOUT_MS` en GET et `MUTATION_TIMEOUT_MS` sur les écritures.
   */
  timeoutMs?: number;
}

/**
 * Budget d'une lecture SSR : une API indisponible ne doit jamais suspendre le
 * rendu du portail, donc on échoue vite et la page se rend en mode dégradé.
 */
const READ_TIMEOUT_MS = 3_000;

/**
 * Budget d'une écriture déclenchée par un clic explicite du candidat.
 *
 * `POST /applications/me/submit` génère le récépissé (deux rendus DomPDF, la
 * lecture de la photo et l'écriture du PDF sur MinIO) : il dépasse
 * régulièrement 3 s sur le VPS en période d'affluence. Avec l'ancien budget de
 * lecture appliqué à tous les appels, la 1re tentative de soumission était
 * avortée côté portail (« Erreur réseau ») alors que le backend committait bien
 * la candidature ; la 2e tentative, servie par le cache d'idempotence,
 * réussissait instantanément. D'où le symptôme « ça ne marche qu'au 2e essai ».
 */
const MUTATION_TIMEOUT_MS = 30_000;

async function apiCall<T>(
  method: 'GET' | 'POST' | 'PUT' | 'PATCH' | 'DELETE',
  path: string,
  body?: unknown,
  options: FetchOptions = {},
): Promise<ApiResult<T>> {
  // Les tests E2E du portail vérifient aussi le comportement de repli quand
  // l'API Laravel n'est pas démarrée. Court-circuiter les appels SSR évite que
  // Next.js ne remonte des rejets réseau parasites pendant cette recette.
  if (process.env.PSSFP_E2E_OFFLINE === '1' && typeof window === 'undefined') {
    return { ok: false, status: 0, message: 'API indisponible en environnement E2E' };
  }

  const timeoutMs =
    options.timeoutMs ?? (method === 'GET' ? READ_TIMEOUT_MS : MUTATION_TIMEOUT_MS);

  const url = `${API_BASE_URL}${path.startsWith('/') ? path : `/${path}`}`;
  const headers: Record<string, string> = {
    Accept: 'application/json',
    // La locale du visiteur, et non `fr` en dur : sans cela l'API renvoie les
    // champs traduisibles en français et le portail anglais affichait par
    // exemple le nom de campagne « Année académique 2026-2027 » en titre.
    'Accept-Language': await currentLocale(),
    ...options.headers,
  };
  if (body !== undefined) {
    headers['Content-Type'] = 'application/json';
  }
  if (options.token) {
    headers.Authorization = `Bearer ${options.token}`;
  }

  try {
    const response = await fetch(url, {
      method,
      headers,
      body: body !== undefined ? JSON.stringify(body) : undefined,
      // `cache: no-store` a priorité (données PII authentifiées) ; sinon
      // `next.revalidate` si fourni ; sinon comportement par défaut Next.js.
      ...(options.noStore
        ? { cache: 'no-store' as const }
        : options.revalidate !== undefined
          ? { next: { revalidate: options.revalidate } }
          : {}),
      signal: options.signal ?? AbortSignal.timeout(timeoutMs),
    });

    let payload: unknown = null;
    if (response.status !== 204) {
      try {
        payload = await response.json();
      } catch {
        payload = null;
      }
    }

    if (!response.ok) {
      const errorPayload = (payload ?? {}) as {
        message?: string;
        code?: string;
        errors?: Record<string, string[]>;
      };
      return {
        ok: false,
        status: response.status,
        message: errorPayload.message ?? `API ${response.status}`,
        code: errorPayload.code,
        errors: errorPayload.errors,
      };
    }

    return { ok: true, data: contenuEnveloppe<T>(payload) };
  } catch (error) {
    return {
      ok: false,
      status: 0,
      message: error instanceof Error ? error.message : 'Erreur réseau',
    };
  }
}

export function apiGet<T>(path: string, options?: FetchOptions): Promise<ApiResult<T>> {
  return apiCall<T>('GET', path, undefined, options);
}

export function apiPost<T>(
  path: string,
  body: unknown,
  options?: FetchOptions,
): Promise<ApiResult<T>> {
  return apiCall<T>('POST', path, body, options);
}

export function apiPut<T>(
  path: string,
  body: unknown,
  options?: FetchOptions,
): Promise<ApiResult<T>> {
  return apiCall<T>('PUT', path, body, options);
}

// ---------- Endpoints typés ----------

export function getCurrentCampaign(): Promise<ApiResult<Campagne | null>> {
  return apiGet<Campagne | null>('/applications/campaigns/current', { revalidate: 60 });
}

/** Communiqué des résultats : public même une fois la campagne close. */
export async function getCommuniqueResultats(): Promise<ApiResult<{ communique_resultats_url: string; promotion_numero: number } | null>> {
  return apiGet<{ communique_resultats_url: string; promotion_numero: number } | null>('/applications/campaigns/resultats', { revalidate: 60 });
}

export function getPays(): Promise<ApiResult<Pays[]>> {
  return apiGet<Pays[]>('/reference/pays', { revalidate: 86400 });
}

export function getRegions(): Promise<ApiResult<Region[]>> {
  return apiGet<Region[]>('/reference/regions-cameroun', { revalidate: 86400 });
}

export function getDepartements(regionCode: string): Promise<ApiResult<Departement[]>> {
  const qs = regionCode ? `?region=${encodeURIComponent(regionCode)}` : '';
  return apiGet<Departement[]>(`/reference/departements-cameroun${qs}`, { revalidate: 86400 });
}

export function getSpecialites(): Promise<ApiResult<Specialite[]>> {
  return apiGet<Specialite[]>('/reference/specialites', { revalidate: 86400 });
}

export function getDiplomes(): Promise<ApiResult<Diplome[]>> {
  return apiGet<Diplome[]>('/reference/diplomes', { revalidate: 86400 });
}

export function getUniversites(): Promise<ApiResult<UniversitePays[]>> {
  return apiGet<UniversitePays[]>('/reference/universites', { revalidate: 86400 });
}

export function getEmployeursPublics(): Promise<ApiResult<EmployeurPublicGroup[]>> {
  return apiGet<EmployeurPublicGroup[]>('/reference/employeurs-publics', { revalidate: 86400 });
}

/*
 * Authentification : `visiteur` = en-têtes de lib/api/visiteur.ts, lus par
 * l'action serveur appelante (l'IP réelle du visiteur pour les limites de l'API).
 */
export function registerCandidat(
  payload: RegisterCandidatPayload,
  visiteur: Record<string, string> = {},
): Promise<ApiResult<RegisterCandidatResponse>> {
  return apiPost<RegisterCandidatResponse>('/auth/candidat/register', payload, { headers: visiteur });
}

export function loginCandidat(
  payload: { phone_e164: string; pin: string },
  visiteur: Record<string, string> = {},
): Promise<ApiResult<RegisterCandidatResponse>> {
  return apiPost<RegisterCandidatResponse>('/auth/candidat/login', payload, { headers: visiteur });
}

/** Auditeurs : matricule et mot de passe FOAD. */
export function loginMatricule(
  payload: { identifiant: string; mot_de_passe: string },
  visiteur: Record<string, string> = {},
): Promise<ApiResult<RegisterCandidatResponse>> {
  return apiPost<RegisterCandidatResponse>('/auth/candidat/login-matricule', payload, { headers: visiteur });
}

export function forgotPin(
  payload: { phone_e164: string; turnstile_token?: string },
  visiteur: Record<string, string> = {},
): Promise<ApiResult<{ message?: string; resend_after?: number }>> {
  return apiPost<{ message?: string; resend_after?: number }>('/auth/candidat/forgot-pin', payload, {
    headers: visiteur,
  });
}

export function verifyOtp(
  payload: { phone_e164: string; code: string },
  visiteur: Record<string, string> = {},
): Promise<ApiResult<{ pin_reset_token: string; expires_at: string | null }>> {
  return apiPost('/auth/candidat/verify-otp', payload, { headers: visiteur });
}

export function resetPin(
  payload: { pin: string; pin_confirmation: string },
  pinResetToken: string,
): Promise<ApiResult<unknown>> {
  return apiPost<unknown>('/auth/candidat/reset-pin', payload, { token: pinResetToken });
}

export function logoutCandidat(token: string): Promise<ApiResult<unknown>> {
  return apiPost<unknown>('/auth/candidat/logout', {}, { token });
}

export function putApplicationsMe(
  body: CandidatureProfile,
  token: string,
): Promise<ApiResult<unknown>> {
  return apiPut<unknown>('/applications/me', body, { token });
}

export type CandidatureDocumentType =
  | 'diplome'
  | 'acte_naissance'
  | 'releves_notes'
  | 'cv'
  | 'lettre_motivation'
  | 'attestation_employeur'
  | 'autre';

export interface CandidatureDocumentItem {
  uuid: string;
  type: CandidatureDocumentType;
  original_filename: string;
  size: number;
  url: string;
  uploaded_at: string;
}

export interface MyCandidature extends CandidatureProfile {
  uuid: string;
  numero_dossier: string;
  statut: 'postulant' | 'candidat' | 'accepte' | 'refuse';
  /** 1 = formulaire antérieur à août 2026, 2 = formulaire courant. */
  form_version: number;
  submitted_at: string | null;
  reviewed_at: string | null;
  decided_at: string | null;
  withdrawn_at: string | null;
  frais_paye: boolean;
  mode_paiement: string | null;
  reference_paiement: string | null;
  date_paiement: string | null;
  recipisse_available: boolean;
  lettre_admission_available: boolean;
  /** Ancien auditeur réinscrit depuis l'archive ACMA : pas d'annonce d'admission ni de communiqué. */
  reinscrit_acma?: boolean;
  has_photo: boolean;
  photo_url: string | null;
  documents: CandidatureDocumentItem[];
  campagne: Pick<Campagne, 'slug' | 'nom' | 'closes_at' | 'results_at' | 'is_currently_open' | 'communique_resultats_url'> | null;
  /** Présent une fois la décision rendue, null avant. */
  decision: CandidatureDecision | null;
  /** Messages rédigés depuis l'admin et reçus par le candidat, du plus récent au plus ancien. */
  messages?: CandidatureMessage[];
}

export type CandidatureDecision =
  | { resultat: 'retenu'; commentaire: string | null; consignes: string | null }
  | { resultat: 'non_retenu'; motif: string | null };

export interface CandidatureMessage {
  sujet: string | null;
  message: string;
  canal: 'sms' | 'email';
  sent_at: string | null;
}

export function getMyCandidature(token: string): Promise<ApiResult<MyCandidature>> {
  // no-store : données candidat sensibles + doit toujours refléter le dernier
  // état sauvegardé (auto-save /dossier/edition) sans passer par le Data Cache.
  return apiGet<MyCandidature>('/applications/me', { token, noStore: true });
}

export type PalierCle = 'inscription' | 'tranche1' | 'tranche2';

export interface ScolaritePalier {
  cle: PalierCle;
  du: number;
  paye: number;
  reste: number;
  solde: boolean;
  /** Part du payé que la scolarité n'a pas encore confirmée : le palier n'est « soldé » qu'une fois confirmé. */
  a_confirmer?: number;
  en_retard: boolean;
  /** Date ISO (YYYY-MM-DD) ; null pour l'inscription, dont l'échéance est un texte. */
  echeance: string | null;
  echeance_texte: string | null;
}

export interface ScolariteVersement {
  date: string;
  montant: number;
  mode: string;
  reference: string;
  /** Reçu en vigueur émis par le service financier, ou null. */
  recu: { uuid: string; numero: string } | null;
  /** Reçu annulé que le reçu en vigueur remplace (correction d'un versement), téléchargeable. Absent d'une API antérieure. */
  remplace?: { uuid: string; numero: string; annule_le: string | null } | null;
  /** Jour de la vérification par la scolarité (AAAA-MM-JJ) ; null : reçu bancaire à présenter. Absent d'une API antérieure. */
  confirme_le?: string | null;
  /** `reglement` : part d'un règlement d'organisme, sans reçu à présenter par l'auditeur. Absent d'une API antérieure. */
  origine?: 'auditeur' | 'reglement';
}

export type AccesEtat = 'bloque' | 'en_preparation' | 'disponible';

export interface MaScolarite {
  matricule: string;
  identifiant: string;
  promotion_numero: number | null;
  annee_academique: string | null;
  niveau: 'M1' | 'M2' | null;
  statut: 'actif' | 'suspendu' | 'abandon' | 'exclu' | 'diplome' | null;
  du_total: number | null;
  remise: number | null;
  verse: number;
  /** Part du versé à confirmer par la scolarité : elle ne compte pas encore pour l'accès. Absente d'une API antérieure. */
  a_confirmer?: number;
  reste: number | null;
  /** Avance du compte de l'auditeur (versé au-delà du dû, ADR-0013), affichée « Avance ». */
  avance: number;
  /** Alias de `avance`, conservé jusqu'au sous-lot D2 pour une API pas encore à jour. */
  trop_percu: number;
  en_retard: boolean;
  paliers: ScolaritePalier[];
  versements: ScolariteVersement[];
  /**
   * `mot_de_passe_connu` faux : auditeur d'une promotion antérieure, il garde son mot de passe eCampus.
   * `regulariser_avant` (AAAA-MM-JJ) : accès accordé avant paiement, droits à régulariser avant cette date.
   */
  acces: {
    etat: AccesEtat;
    foad_url?: string;
    reste_inscription?: number;
    /** Droits payés, accès en attente de la confirmation du versement par la scolarité : rien à payer. */
    confirmation_en_attente?: boolean;
    /** Faux quand l'argent à confirmer vient d'un organisme : l'auditeur n'a pas de reçu à présenter. */
    recu_a_presenter?: boolean;
    mot_de_passe_connu?: boolean;
    lettre_disponible?: boolean;
    regulariser_avant?: string;
  };
}

export interface AccesRevele {
  identifiant: string;
  mot_de_passe: string;
  foad_url: string;
}

/** Situation de l'auditeur connecté ; 404 `auditeur_missing` hors retenu doté d'un matricule. */
export function getMyScolarite(token: string): Promise<ApiResult<MaScolarite>> {
  return apiGet<MaScolarite>('/applications/me/scolarite', { token, noStore: true });
}

export interface ParcoursEcue {
  code: string;
  intitule: string;
  credits: number;
  heures_cm: number;
  heures_td: number;
  heures_tp: number;
  heures_tpe: number;
}

export interface ParcoursUe {
  code: string;
  intitule: string;
  credits: number;
  /** `soutenance` : le mémoire, ouvert après l'autorisation de soutenir. */
  partie: 'ecrite' | 'soutenance';
  heures: number;
  ecues: ParcoursEcue[];
}

export interface MonParcours {
  annee_academique: string;
  niveau: string;
  parcours: { code: string; libelle: string } | null;
  /** La maquette n'est montrée qu'une fois validée par la scolarité. */
  maquette_validee: boolean;
  inscrit: boolean;
  credits_total: number;
  /**
   * `numero` : semestre enregistré dans la maquette (clé stable) ; `numero_affiche` :
   * numéro à montrer, selon le réglage de la promotion (S1-S4 ou S7-S10).
   */
  semestres: { numero: number; numero_affiche: number; credits: number; ues: ParcoursUe[] }[];
}

/** Parcours et maquette de l'inscription en cours ; 404 `auditeur_missing` sans inscription. */
export function getMyParcours(token: string): Promise<ApiResult<MonParcours>> {
  return apiGet<MonParcours>('/applications/me/parcours', { token, noStore: true });
}

export interface ResultatUe {
  code: string;
  intitule: string;
  semestre: number;
  /** Numéro à montrer, selon le réglage de la promotion (S1-S4 ou S7-S10). */
  semestre_affiche: number;
  credits: number;
  partie: 'ecrite' | 'soutenance';
  note: number | null;
  grade: string | null;
  /** acquise, par décision du jury, capitalisée (année), non acquise. */
  mode: 'acquise' | 'deliberation' | 'capitalisee' | 'non_acquise';
  annee_acquisition: string | null;
}

export interface ResultatPublie {
  deliberation: string;
  annee_academique: string;
  niveau: string;
  parcours: string | null;
  session: 'normale' | 'rattrapage';
  /** Numéro affiché du semestre pour une délibération de semestre, null pour l'année. */
  semestre: number | null;
  publie_le: string | null;
  requetes_jusqu_au: string | null;
  decision: 'AD' | 'AS' | 'AJ';
  credits: number;
  moyenne: number | null;
  mgp: number | null;
  mention: string | null;
  ues: ResultatUe[];
  /** null : disponible ; sinon le motif de l'indisponibilité. */
  documents: { releve_notes: string | null; attestation_reussite: string | null };
  /** Demande du relevé (autorisation de l'administration) ; null s'il n'est pas délivrable aujourd'hui. */
  releve_demande?: 'demandable' | 'en_cours' | 'disponible' | null;
}

export interface MesResultats {
  resultats: ResultatPublie[];
  /** null : disponible ; sinon le motif. */
  certificat_scolarite: string | null;
}

export interface DocumentVerifie {
  type: string;
  libelle: string;
  numero: string;
  delivre_le: string | null;
  titulaire: string;
  statut: 'authentique' | 'revoque';
  revoque_le: string | null;
}

/** Le PDF présenté (empreinte SHA-256 calculée par le navigateur) est-il celui qui a été délivré ? */
export function verifierContenuDocument(code: string, empreinte: string): Promise<ApiResult<DocumentVerifie & { conforme?: boolean }>> {
  return apiGet<DocumentVerifie & { conforme?: boolean }>(
    `/documents/verification/${encodeURIComponent(code)}?empreinte=${encodeURIComponent(empreinte)}`,
    { noStore: true },
  );
}

/** Résultats publiés de l'auditeur connecté (rien avant la publication). */
export function getMyResultats(token: string): Promise<ApiResult<MesResultats>> {
  return apiGet<MesResultats>('/applications/me/resultats', { token, noStore: true });
}

/** Vérification publique d'un document officiel par son code (sans connexion). */
export function verifierDocument(code: string): Promise<ApiResult<DocumentVerifie>> {
  return apiGet<DocumentVerifie>(`/documents/verification/${encodeURIComponent(code)}`, { noStore: true });
}

export interface RequeteEtape {
  statut: string;
  libelle: string;
  le: string | null;
}

export interface MaRequete {
  id: string;
  numero: string;
  type: 'note' | 'document';
  objet: string;
  statut: string;
  statut_libelle: string;
  deposee_le: string | null;
  empreinte: string;
  annulable: boolean;
  mention: string | null;
  note_retenue: number | null;
  motif_decision: string | null;
  document_disponible: boolean;
  /** Pourquoi un document autorisé n'est plus remis (révoqué, échéance en retard) ; null sinon. */
  document_motif?: string | null;
  etapes: RequeteEtape[];
}

export interface MesRequetes {
  requetes: MaRequete[];
  /** ECUE (code) et notes sur lesquels une requête est recevable aujourd'hui. */
  cibles: { ecue: string; intitule: string; session: 'normale' | 'rattrapage'; notes: ('cc' | 'assiduite' | 'examen')[] }[];
  motifs: Record<string, string>;
  documents: Record<string, string>;
  /** Relevés et profils, délivrés sur autorisation ; `reference` désigne l'année ou la délibération. */
  officiels?: DocumentOfficiel[];
}

export interface DocumentOfficiel {
  type: string;
  reference: string | null;
  libelle: string;
  etat: 'demandable' | 'en_cours' | 'disponible';
}

/** Requêtes de l'auditeur connecté et cibles recevables. */
export function getMyRequetes(token: string): Promise<ApiResult<MesRequetes>> {
  return apiGet<MesRequetes>('/applications/me/requetes', { token, noStore: true });
}

export interface AssiduiteEcue {
  ecue: string;
  intitule: string;
  tenues: number;
  presents: number;
  justifies: number;
  note: number | null;
}

/** Assiduité provisoire de l'année, par ECUE (séances tenues seulement). */
export function getMyAssiduite(token: string): Promise<ApiResult<AssiduiteEcue[]>> {
  return apiGet<AssiduiteEcue[]>('/applications/me/assiduite', { token, noStore: true });
}

/** Mot de passe FOAD, à la demande seulement : jamais présent dans la page initiale. */
export function revelerAcces(token: string): Promise<ApiResult<AccesRevele>> {
  return apiPost<AccesRevele>('/applications/me/acces/reveler', {}, { token, noStore: true });
}

export function submitMyCandidature(
  token: string,
  idempotencyKey?: string,
): Promise<ApiResult<{ recipisse_url?: string }>> {
  const headers = idempotencyKey ? { 'X-Idempotency-Key': idempotencyKey } : undefined;
  return apiPost(
    '/applications/me/submit',
    { confirmation_engagement: true },
    { token, headers },
  );
}

export function withdrawMyCandidature(token: string): Promise<ApiResult<unknown>> {
  return apiPost('/applications/me/withdraw', { confirmation: true }, { token });
}

export interface UploadPhotoResponse {
  photo_path: string;
  photo_url: string;
}

/**
 * POST /v1/applications/me/photo (multipart/form-data).
 *
 * Délègue à fetch directement (pas via apiCall — JSON.stringify détruirait le FormData).
 * Pas de Content-Type set : le browser/Node fetch déduit `multipart/form-data; boundary=...`.
 */
export async function uploadPhoto(
  file: File | Blob,
  token: string,
): Promise<ApiResult<UploadPhotoResponse>> {
  const fd = new FormData();
  fd.append('photo', file);

  const url = `${API_BASE_URL}/applications/me/photo`;
  const headers: Record<string, string> = {
    Accept: 'application/json',
    'Accept-Language': 'fr',
    Authorization: `Bearer ${token}`,
  };

  try {
    const response = await fetch(url, { method: 'POST', headers, body: fd });
    let payload: unknown = null;
    if (response.status !== 204) {
      try {
        payload = await response.json();
      } catch {
        payload = null;
      }
    }
    if (!response.ok) {
      const errorPayload = (payload ?? {}) as { message?: string; errors?: Record<string, string[]> };
      return {
        ok: false,
        status: response.status,
        message: errorPayload.message ?? `API ${response.status}`,
        errors: errorPayload.errors,
      };
    }
    const data = contenuEnveloppe<UploadPhotoResponse>(payload);
    return { ok: true, data };
  } catch (error) {
    return {
      ok: false,
      status: 0,
      message: error instanceof Error ? error.message : 'Erreur réseau',
    };
  }
}

export async function deleteMyPhoto(token: string): Promise<ApiResult<null>> {
  const url = `${API_BASE_URL}/applications/me/photo`;
  try {
    const response = await fetch(url, {
      method: 'DELETE',
      headers: {
        Accept: 'application/json',
        Authorization: `Bearer ${token}`,
      },
    });
    if (!response.ok) {
      let message = `API ${response.status}`;
      try {
        const body = (await response.json()) as { message?: string };
        if (body?.message) {
          message = body.message;
        }
      } catch {
        // ignore
      }
      return { ok: false, status: response.status, message };
    }
    return { ok: true, data: null };
  } catch (error) {
    return {
      ok: false,
      status: 0,
      message: error instanceof Error ? error.message : 'Erreur réseau',
    };
  }
}

/**
 * POST /v1/applications/me/documents (multipart/form-data).
 *
 * Pièce justificative optionnelle — même limitation que uploadPhoto : pas
 * de Content-Type explicite, laissé au fetch/boundary automatique.
 */
export async function uploadCandidatureDocument(
  file: File | Blob,
  type: CandidatureDocumentType,
  token: string,
): Promise<ApiResult<CandidatureDocumentItem>> {
  const fd = new FormData();
  fd.append('fichier', file);
  fd.append('type', type);

  const url = `${API_BASE_URL}/applications/me/documents`;
  const headers: Record<string, string> = {
    Accept: 'application/json',
    'Accept-Language': 'fr',
    Authorization: `Bearer ${token}`,
  };

  try {
    const response = await fetch(url, { method: 'POST', headers, body: fd });
    let payload: unknown = null;
    try {
      payload = await response.json();
    } catch {
      payload = null;
    }
    if (!response.ok) {
      const errorPayload = (payload ?? {}) as { message?: string; errors?: Record<string, string[]> };
      return {
        ok: false,
        status: response.status,
        message: errorPayload.message ?? `API ${response.status}`,
        errors: errorPayload.errors,
      };
    }
    const data = contenuEnveloppe<CandidatureDocumentItem>(payload);
    return { ok: true, data };
  } catch (error) {
    return {
      ok: false,
      status: 0,
      message: error instanceof Error ? error.message : 'Erreur réseau',
    };
  }
}

export async function deleteCandidatureDocument(
  uuid: string,
  token: string,
): Promise<ApiResult<null>> {
  const url = `${API_BASE_URL}/applications/me/documents/${uuid}`;
  try {
    const response = await fetch(url, {
      method: 'DELETE',
      headers: {
        Accept: 'application/json',
        Authorization: `Bearer ${token}`,
      },
    });
    if (!response.ok) {
      let message = `API ${response.status}`;
      try {
        const body = (await response.json()) as { message?: string };
        if (body?.message) {
          message = body.message;
        }
      } catch {
        // ignore
      }
      return { ok: false, status: response.status, message };
    }
    return { ok: true, data: null };
  } catch (error) {
    return {
      ok: false,
      status: 0,
      message: error instanceof Error ? error.message : 'Erreur réseau',
    };
  }
}

export interface EtapeMemoire {
  etape: string;
  libelle: string;
  poids: number;
  date_prevue: string | null;
  statut: 'a_faire' | 'depose' | 'valide' | 'ajourne' | 'dispense';
  statut_libelle: string;
  realisee_le: string | null;
  note: number | null;
  appreciation: string | null;
  document_depose: boolean;
  deposable: boolean;
}

export interface MonMemoire {
  theme: string | null;
  structure_accueil: string | null;
  encadreur_academique: string | null;
  encadreur_professionnel: string | null;
  statut: string;
  statut_libelle: string;
  date_soutenance: string | null;
  avancement: { pourcentage: number; estime: number | null; prochaine: string | null; retards: string[] };
  etapes: EtapeMemoire[];
  conditions: { libelle: string; ok: boolean }[];
  attestation: { numero: string; delivree_le: string | null } | null;
}

export interface SeanceAuditeur {
  id: string;
  date: string;
  debut: string;
  fin: string;
  ecue: string | null;
  intitule: string | null;
  nature: 'CM' | 'TD' | 'TP' | 'evaluation' | null;
  enseignant: string | null;
  salle: string | null;
  lien_reunion: string | null;
  modalite: 'presentiel' | 'distanciel' | 'hybride';
  statut: 'prevue' | 'tenue' | 'annulee' | 'reportee';
  reportee_au: string | null;
}

export interface EmploiDuTempsAuditeur {
  semaine: string;
  precedente: string;
  suivante: string;
  premiere: string | null;
  derniere: string | null;
  seances: SeanceAuditeur[];
}

/** GET /applications/me/emploi-du-temps — séances publiées du parcours, semaine contenant `semaine` (AAAA-MM-JJ). */
export function getMyEmploiDuTemps(token: string, semaine?: string): Promise<ApiResult<EmploiDuTempsAuditeur>> {
  const query = semaine ? `?semaine=${encodeURIComponent(semaine)}` : '';
  return apiGet<EmploiDuTempsAuditeur>(`/applications/me/emploi-du-temps${query}`, { token, noStore: true });
}

export interface EpreuveAuditeur {
  id: string;
  session: string;
  rattrapage: boolean;
  date: string;
  debut: string;
  fin: string;
  ecue: string;
  intitule: string | null;
  salle: string | null;
}

export interface ExamensAuditeur {
  autorise: boolean;
  epreuves: EpreuveAuditeur[];
}

/** GET /applications/me/examens — épreuves des plannings d'examens publiés où l'auditeur est convoqué, avec sa salle. */
export function getMyExamens(token: string): Promise<ApiResult<ExamensAuditeur>> {
  return apiGet<ExamensAuditeur>('/applications/me/examens', { token, noStore: true });
}

/** GET /applications/me/memoire — `data` null tant qu'aucun dossier de mémoire n'est ouvert. */
export function getMyMemoire(token: string): Promise<ApiResult<MonMemoire | null>> {
  return apiGet<MonMemoire | null>('/applications/me/memoire', { token, noStore: true });
}

export interface EvenementCalendrierAuditeur {
  libelle: string;
  type: string;
  type_libelle: string;
  debut: string;
  fin: string;
  jalon: boolean;
  statut: 'prevu' | 'en_cours' | 'realise' | 'reporte' | 'annule';
  statut_libelle: string;
  reporte: boolean;
}

export interface CommuniqueAuditeur {
  uuid: string;
  objet: string;
  numero: string;
  date_signature: string | null;
}

export interface CalendrierAuditeur {
  annee_academique: string;
  version: number;
  publie_le: string | null;
  evenements: EvenementCalendrierAuditeur[];
  /** Communiqués signés et diffusés de son niveau (lot 12b). */
  communiques: CommuniqueAuditeur[];
}

/**
 * GET /lettre-acces/{jeton} — le lien de la lettre d'accès (SMS) est-il encore
 * valable ? Ne consomme rien ; 410 pour un lien fermé.
 */
export function getLienLettreAcces(jeton: string, visiteur: Record<string, string> = {}): Promise<ApiResult<{ expire_le: string }>> {
  return apiGet<{ expire_le: string }>(`/lettre-acces/${encodeURIComponent(jeton)}`, { headers: visiteur, noStore: true });
}

/** GET /applications/me/calendrier — `data` null tant qu'aucun calendrier n'est publié. */
export function getMyCalendrier(token: string): Promise<ApiResult<CalendrierAuditeur | null>> {
  return apiGet<CalendrierAuditeur | null>('/applications/me/calendrier', { token, noStore: true });
}
