<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<title>Profil académique {{ $numero }}</title>
@include('pdf.lmd._entete')
</head>
<body>
  {{-- Profil académique synthétique (PS-), une page (spec du profil académique, étape 4). --}}
  @include('pdf.lmd._profil-synthese')
  @include('pdf.lmd._releve-pied')
</body>
</html>
