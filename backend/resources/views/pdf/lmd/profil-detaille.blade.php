<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<title>Profil académique détaillé {{ $numero }}</title>
@include('pdf.lmd._entete')
</head>
<body>
  {{-- Profil académique détaillé (PD-) : la synthèse, puis une page par année décidée au format du relevé (étape 4). --}}
  @include('pdf.lmd._profil-synthese')
  @include('pdf.lmd._releve-pied')
  @foreach ($profil['pages'] as $page)
    <div style="page-break-before: always;">
      @include('pdf.lmd._banniere', ['banniere' => null])
      @include('pdf.lmd._releve-corps', ['releve' => $page])
    </div>
  @endforeach
</body>
</html>
