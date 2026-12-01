<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<title>Relevé de notes {{ $numero }}</title>
@php
    $n = fn ($v): string => $v === null ? '—' : number_format((float) $v, 2, ',', ' ');
@endphp
@include('pdf.lmd._entete')
</head>
<body>
  {{-- Lot 15e : relevé au format officiel, d'après l'archive ACMA. Pas de grade ni de mention (Q12). --}}
  <h1>Relevé de notes</h1>
  <p class="sous-titre"><em>Transcript of records</em> · Année académique {{ $inscription->annee }}</p>

  <table>
    <tr><td style="border:none;width:45mm;color:#5C5C5C;">Nom et prénom / <em>Name</em></td><td style="border:none;"><strong>{{ mb_strtoupper((string) $dossier->nom_complet) }}</strong></td></tr>
    <tr><td style="border:none;color:#5C5C5C;">Matricule</td><td style="border:none;">{{ $dossier->matricule }}</td></tr>
    <tr><td style="border:none;color:#5C5C5C;">Né(e) le / <em>Born on</em></td><td style="border:none;">{{ $naissance }}</td></tr>
    <tr><td style="border:none;color:#5C5C5C;">Formation</td><td style="border:none;">Master professionnel en finances publiques · {{ $inscription->niveau === 'M1' ? 'Master 1' : 'Master 2' }}{{ $inscription->parcours ? ' · '.$inscription->parcours : '' }}</td></tr>
  </table>

  <h2>Unités d'enseignement</h2>
  <table>
    <thead><tr><th>Sem.</th><th>Code</th><th>Intitulé</th><th class="n">Crédits</th><th class="n">Note / 20</th><th>Session</th><th>Acquisition</th></tr></thead>
    <tbody>
      @foreach ($ues as $ue)
        <tr>
          <td>{{ $ue['semestre'] }}</td>
          <td>{{ $ue['code'] }}</td>
          <td>{{ $ue['intitule'] }}</td>
          <td class="n">{{ $ue['credits'] ?? '—' }}</td>
          <td class="n">{{ $n($ue['note']) }}</td>
          <td>{{ $ue['session'] }}</td>
          <td>{{ $ue['acquise'] ? 'Acquise' : 'Non acquise' }}</td>
        </tr>
      @endforeach
    </tbody>
  </table>

  <h2>Résultat de l'année</h2>
  <table>
    <thead><tr><th class="n">Crédits acquis</th><th class="n">Moyenne / 20</th><th>Décision</th></tr></thead>
    <tbody><tr>
      <td class="n">{{ $credits_acquis === null ? '—' : $credits_acquis.($credits_programme ? ' / '.$credits_programme : '') }}</td>
      <td class="n">{{ $n($moyenne) }}</td>
      <td>{{ $decision }}</td>
    </tr></tbody>
  </table>
  <p style="font-size:8pt;color:#5C5C5C;">Établi d'après les archives du logiciel ACMA (reprise du {{ $reprise_le }}). Décision : {{ $source_decision }}.</p>

  <table class="signatures"><tr><td></td><td style="text-align:right;">Le Chef de la scolarité</td></tr></table>
  @include('pdf.lmd._verification')
</body>
</html>
