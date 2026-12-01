{{--
    Synthèse du profil académique (spec du profil, étape 4) : page unique du profil synthétique, page de garde du détaillé.
    $profil : DocumentsProfil::donnees(). Décisions de jury seulement ; jamais le rang (P6).
--}}
@php
    $n = fn ($v): string => $v === null ? '—' : number_format((float) $v, 2, ',', ' ');
    $id = $profil['identite'];
@endphp
<style>
  .pf-titre { text-align:center; font-weight:700; font-size:13pt; color:#3C3C3C; margin:3mm 0 0; letter-spacing:.02em; }
  .pf-sous { text-align:center; margin:1mm 0 3mm; color:#5C5C5C; }
  .pf-id td { border:none; padding:.6mm 1.5mm; }
  .pf-id .k { color:#5C5C5C; width:34mm; }
  .pf-id .v { font-weight:700; color:#4A2E67; }
  .pf-t td.c, .pf-t th.c { text-align:center; white-space:nowrap; }
  .pf-t tr:nth-child(even) td { background:#FBF8F1; }
  .pf-note { font-size:7.5pt; color:#5C5C5C; margin-top:2mm; }
</style>

<p class="pf-titre">PROFIL ACADÉMIQUE / <em>ACADEMIC PROFILE</em></p>
<p class="pf-sous">Situation au / <em>Status as of</em> <strong>{{ $edite_le->format('d/m/Y') }}</strong></p>

<table class="pf-id">
  <tr><td class="k">Nom(s) / <em>Name</em></td><td class="v" colspan="3">{{ $id['nom'] }}</td></tr>
  <tr>
    <td class="k">Né(e) le / <em>Born on</em></td><td class="v">{{ $id['naissance'] ?? 'non disponible' }}</td>
    <td class="k">À / <em>At</em></td><td class="v">{{ $id['lieu'] ?? 'non disponible' }}</td>
  </tr>
  <tr>
    <td class="k">Matricule / <em>Reg. N°</em></td><td class="v">{{ $id['matricule'] ?? 'non disponible' }}</td>
    <td class="k">Nationalité / <em>Nationality</em></td><td class="v">{{ $id['nationalite'] ? mb_strtoupper($id['nationalite']) : 'non disponible' }}</td>
  </tr>
  <tr>
    <td class="k">Spécialité / <em>Discipline</em></td><td class="v">{{ mb_strtoupper((string) config('formation.specialite')) }}</td>
    <td class="k">Diplôme / <em>Degree</em></td><td class="v">{{ config('formation.diplome') }}</td>
  </tr>
  <tr><td class="k">1re inscription / <em>First enrolment</em></td><td class="v" colspan="3">{{ $id['premiere_inscription'] ?? 'non disponible' }}</td></tr>
</table>

<h2>Parcours / <em>Academic record</em></h2>
<table class="pf-t">
  <thead><tr>
    <th>Année<br><em>Year</em></th><th>Niveau · option<br><em>Level · option</em></th><th class="c">Moyenne / 20<br><em>Average</em></th>
    <th class="c">MGP / 4<br><em>GPA</em></th><th class="c">Crédits<br><em>Credits</em></th><th>Mention<br><em>Distinction</em></th>
    <th>Décision<br><em>Decision</em></th><th>Source</th>
  </tr></thead>
  <tbody>
    @foreach ($profil['lignes'] as $l)
      <tr>
        <td>{{ $l['annee'] }}</td><td>{{ $l['niveau'] }}</td><td class="c">{{ $n($l['moyenne']) }}</td><td class="c">{{ $n($l['mgp']) }}</td>
        <td class="c">{{ $l['credits'] ?? '—' }}</td><td>{{ $l['mention'] ?? '—' }}</td><td>{{ $l['decision'] }}</td><td>{{ $l['source'] }}</td>
      </tr>
    @endforeach
  </tbody>
</table>

<h2>Diplômes préparés / <em>Degrees in progress</em></h2>
<table class="pf-t">
  <thead><tr>
    <th>Diplôme<br><em>Degree</em></th><th class="c">Crédits capitalisés<br><em>Credits earned</em></th>
    <th class="c">Moyenne de cycle<br><em>Cycle average</em></th><th>Dernière décision<br><em>Latest decision</em></th>
  </tr></thead>
  <tbody>
    @foreach ($profil['diplomes'] as $d)
      <tr>
        <td>{{ $d['libelle'] }}</td>
        <td class="c">{{ $d['capitalises'] }} / {{ $d['requis'] }}@if ($d['des_ues'] !== null)<br><span class="pf-note">dont {{ $d['des_ues'] }} d'UE validées, complété par décision du jury</span>@endif</td>
        <td class="c">{{ $n($d['moyenne_cycle']) }}</td><td>{{ $d['decision'] ?? '—' }}</td>
      </tr>
    @endforeach
  </tbody>
</table>
<p class="pf-note">
  Seules les décisions de jury figurent sur ce document ; une année en cours n'y porte aucun résultat. Grades et moyenne
  pondérée selon la grille nationale du LMD. Moyenne de cycle : moyenne du Master 1 et du Master 2 de l'option, pondérée par
  leurs crédits. / <em>Only jury decisions are shown; a year in progress carries no result.</em>
</p>
