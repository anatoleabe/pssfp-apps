{{-- Listes par palier (07/12/2026) : dû, payé et reste de l'inscription et de chaque tranche, sans l'avance. --}}
@php
    $paliers = ['inscription' => 'Inscription', 'tranche1' => '1re tranche', 'tranche2' => '2e tranche'];
    $colonnes = 3 + ($avec_specialite ? 1 : 0) + 3 * count($paliers) + 2;
    $montants = function (?array $p) use ($paliers, $fcfa): string {
        $html = '';
        foreach (array_keys($paliers) as $cle) {
            foreach (['du', 'paye', 'reste'] as $champ) {
                $html .= '<td class="n'.($champ === 'du' ? ' debut' : '').'">'.e($p === null ? '—' : $fcfa($p[$cle][$champ] ?? null)).'</td>';
            }
        }

        return $html;
    };
@endphp
<style>
  table.liste.palier td, table.liste.palier th { padding: 0.7mm 1.1mm; }
  table.liste.palier td { font-size: 7.5pt; }
  table.liste.palier th.groupe-palier { text-align: center; border-bottom: 0.5pt solid #A592BD; }
  table.liste.palier .debut { border-left: 0.5pt solid #E6E0EE; }
</style>
<table class="liste palier">
  <thead>
    <tr>
      <th rowspan="2">Matricule</th><th rowspan="2">Nom et prénom</th><th rowspan="2">Niv.</th>@if ($avec_specialite)<th rowspan="2">Spécialité</th>@endif
      @foreach ($paliers as $libelle)<th colspan="3" class="groupe-palier debut">{{ $libelle }}</th>@endforeach
      <th rowspan="2" class="n debut">Reste total</th><th rowspan="2">Situation</th>
    </tr>
    <tr>@foreach ($paliers as $libelle)<th class="n debut">Dû</th><th class="n">Payé</th><th class="n">Reste</th>@endforeach</tr>
  </thead>
  <tbody>
    @foreach ($tableau['groupes'] as $groupe)
      @if ($groupe['titre'] !== null)
        <tr class="groupe"><td colspan="{{ $colonnes }}">{{ $groupe['titre'] }} — {{ $effectif($groupe['totaux']['effectif']) }}</td></tr>
      @endif
      @foreach ($groupe['lignes'] as $l)
        <tr>
          <td class="mat">{{ $l['matricule'] }}</td>
          <td>{{ $l['nom'] }}</td>
          <td>{{ $l['niveau'] ?? '—' }}</td>
          @if ($avec_specialite)<td>{{ $l['specialite'] ?? '—' }}</td>@endif
          {!! $montants($l['paliers']) !!}
          <td class="n debut">{{ $fcfa($l['reste']) }}@if (($l['a_confirmer'] ?? 0) > 0)<br><span style="font-size:6.5pt;">dont {{ $fcfa($l['a_confirmer']) }} à confirmer</span>@endif</td>
          <td class="sit">{{ $l['situation'] }}</td>
        </tr>
      @endforeach
      @if ($groupe['titre'] !== null)
        <tr class="sous-total">
          <td colspan="{{ $avec_specialite ? 3 : 2 }}">Sous-total — {{ $groupe['titre'] }}</td>
          <td class="n">{{ $effectif($groupe['totaux']['effectif']) }}</td>
          {!! $montants($groupe['totaux_paliers']) !!}
          <td class="n debut">{{ $fcfa($groupe['totaux']['reste']) }}</td>
          <td></td>
        </tr>
      @endif
    @endforeach
    <tr class="total">
      <td colspan="{{ $avec_specialite ? 3 : 2 }}">Total général</td>
      <td class="n">{{ $effectif($tableau['totaux']['effectif']) }}</td>
      {!! $montants($tableau['totaux_paliers']) !!}
      <td class="n debut">{{ $fcfa($tableau['totaux']['reste']) }}</td>
      <td></td>
    </tr>
  </tbody>
</table>
<p class="note">Dû : montant de l'inscription ou de la tranche après remise. Payé : versements confirmés par la scolarité, imputés de l'inscription vers la dernière tranche.
  Reste total : ce qu'il reste à payer sur l'année ; « à confirmer » : versements enregistrés en attente de confirmation.
  Un auditeur « Barème manquant » n'a pas d'inscription pour l'année : il compte dans l'effectif, pas dans les montants.</p>
