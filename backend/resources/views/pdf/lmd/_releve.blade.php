{{--
    Relevé de notes, présentation commune (spec du profil académique, P7) : celle des relevés ACMA que connaissent les
    auditeurs. $releve : App\Services\Lmd\PresentationReleve. Grades, MGP et mention selon la grille nationale (P1).
--}}
@php
    $n = fn ($v, int $dec = 2): string => $v === null ? '—' : number_format((float) $v, $dec, ',', ' ');
    $id = $releve['identite'];
    $t = $releve['totaux'];
@endphp
<style>
  .rl-titre { text-align:center; font-family:'Source Sans 3', DejaVu Sans, sans-serif; font-weight:700; font-size:13pt; color:#3C3C3C; margin:3mm 0 0; letter-spacing:.02em; }
  .rl-annee { text-align:center; margin:1mm 0 3mm; color:#5C5C5C; }
  .rl-annee strong { color:#4A2E67; }
  .rl-id td { border:none; padding:.6mm 1.5mm; }
  .rl-id .k { color:#5C5C5C; width:30mm; }
  .rl-id .v { font-weight:700; color:#4A2E67; }
  .rl-ues th { text-align:center; }
  .rl-ues td.c { text-align:center; white-space:nowrap; }
  .rl-ues tr:nth-child(even) td { background:#FBF8F1; }
  .rl-en { color:#6B6B6B; font-style:italic; }
  .rl-tot th { background:none; color:#3C3C3C; text-transform:none; font-size:8pt; text-align:center; border:none; }
  .rl-tot th em { display:block; font-weight:400; color:#6B6B6B; }
  .rl-tot td { text-align:center; font-weight:700; font-size:11pt; color:#4A2E67; border:none; }
  .rl-nb { margin-top:4mm; font-size:7.5pt; text-align:center; color:#5C5C5C; }
</style>

<p class="rl-titre">RELEVÉ DE NOTES / <em>TRANSCRIPT</em></p>
<p class="rl-annee">{{ $releve['titre'] !== 'Relevé de notes' ? $releve['titre'].' · ' : '' }}Année académique / <em>Academic year</em> : <strong>{{ $releve['annee'] }}</strong></p>

<table class="rl-id">
  <tr><td class="k">Nom(s) / <em>Name</em></td><td class="v" colspan="3">{{ $id['nom'] }}</td></tr>
  <tr>
    <td class="k">Né(e) le / <em>Born on</em></td><td class="v">{{ $id['naissance'] ?? 'non disponible' }}</td>
    <td class="k">À / <em>At</em></td><td class="v">{{ $id['lieu'] ?? '—' }}</td>
  </tr>
  <tr>
    <td class="k">Matricule / <em>Reg. N°</em></td><td class="v">{{ $id['matricule'] }}</td>
    <td class="k">Nationalité / <em>Nationality</em></td><td class="v">{{ $id['nationalite'] ?? 'non disponible' }}</td>
  </tr>
  <tr>
    <td class="k">Spécialité / <em>Discipline</em></td><td class="v">{{ mb_strtoupper($id['specialite']) }}</td>
    <td class="k">Niveau / <em>Level</em></td><td class="v">{{ $id['niveau'] }}</td>
  </tr>
  @if ($id['option'])
    <tr><td class="k">Option</td><td class="v" colspan="3">{{ $id['option'] }}</td></tr>
  @endif
</table>

<table class="rl-ues" style="margin-top:3mm;">
  <thead><tr>
    <th>Code</th><th style="text-align:left;">Intitulé de l'unité d'enseignement / <em>Course title</em></th>
    <th>Crd</th><th>Notes / 20<br><em>Marks</em></th><th>Grade</th><th>Sem</th><th>Déc</th>
  </tr></thead>
  <tbody>
    @foreach ($releve['ues'] as $ue)
      <tr>
        <td>{{ $ue['code'] }}</td>
        <td>{{ $ue['intitule'] }}@if ($ue['intitule_en']) <span class="rl-en">({{ $ue['intitule_en'] }})</span>@endif</td>
        <td class="c">{{ $ue['credits'] ?? '—' }}</td>
        <td class="c">{{ $ue['note'] === null ? 'non saisie' : $n($ue['note']) }}</td>
        <td class="c">{{ $ue['grade'] ?? '—' }}</td>
        <td class="c">{{ $ue['sem_ses'] }}</td>
        <td class="c">{{ $ue['dec'] }}</td>
      </tr>
    @endforeach
  </tbody>
</table>

<table class="rl-tot" style="margin-top:4mm;">
  <tr>
    <th>Total des crédits<em>Total number of credits</em></th>
    <th>Moyenne générale / 20<em>Grade point average / 20</em></th>
    <th>Moyenne générale pondérée / 4<em>Grade point average / 4</em></th>
    <th>Mention<em>Distinction</em></th>
    <th>Décision<em>Decision</em></th>
  </tr>
  <tr>
    <td>{{ $t['credits'] }}</td><td>{{ $n($t['moyenne']) }}</td><td>{{ $n($t['mgp']) }}</td>
    <td>{{ $t['mention'] ? mb_strtoupper($t['mention']) : '—' }}</td><td>{{ mb_strtoupper($t['decision']) }}</td>
  </tr>
</table>
<p style="font-size:7.5pt;color:#5C5C5C;margin-top:2mm;">{{ \App\Services\Lmd\PresentationReleve::LEGENDE }}. Grades et moyenne pondérée selon la grille nationale du LMD. {{ $releve['source'] }}</p>

{{-- Signataire des relevés et attestations de la FSEG (chef de projet, 02/12/2026). --}}
<table class="signatures"><tr><td></td><td style="text-align:center;width:70mm;">Soa, le / <em>the</em> {{ $edite_le->format('d/m/Y') }}<br><strong>Le Doyen</strong> / <em>The Dean</em></td></tr></table>
@include('pdf.lmd._verification')
<p class="rl-nb">N.B. : Il n'est délivré qu'un seul exemplaire de ce document. Il appartient au titulaire d'en faire établir des copies certifiées conformes.<br><em>Only one copy of this document shall be issued. It is in the interest of the holder to make as many certified true copies as he (she) may desire.</em></p>
