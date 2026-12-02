<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<title>Relevé de notes {{ $numero }}</title>
@include('pdf.lmd._entete')
</head>
<body>
  {{-- Relevé de la plateforme (lot 7), présentation commune des relevés (profil académique, P7). --}}
  @include('pdf.lmd._releve', ['releve' => \App\Services\Lmd\PresentationReleve::plateforme($dossier, $inscription, $d, $resultat, $ues, $promotion ?? null)])
</body>
</html>
