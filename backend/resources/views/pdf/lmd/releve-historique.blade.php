<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<title>Relevé de notes {{ $numero }}</title>
@include('pdf.lmd._entete')
</head>
<body>
  {{-- Relevé d'après l'archive ACMA (lot 15e), présentation commune des relevés (profil académique, P7). --}}
  @include('pdf.lmd._releve', ['releve' => $releve])
</body>
</html>
