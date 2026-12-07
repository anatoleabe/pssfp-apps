{{-- Page de garde d'une liasse de relevés d'archive (lot 15e, §5.5) : nombres, refusés, « admis sans toutes les UE » ; aucun nom. --}}
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <title>Liasse des relevés {{ $liasse->niveau }} {{ $liasse->annee }}</title>
    <style>
        @page { margin: 18mm 16mm; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 10pt; color: #3C3C3C; }
        h1 { font-size: 15pt; color: #4A2E67; margin: 0 0 2mm; }
        h2 { font-size: 11pt; color: #4A2E67; margin: 7mm 0 2mm; }
        p { margin: 0 0 2mm; }
        .discret { color: #5f5f5f; font-size: 8.5pt; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 0.4pt solid #A592BD; padding: 1.4mm 2mm; text-align: left; vertical-align: top; }
        th { background: #FAF7F2; font-weight: bold; }
        td.nombre { text-align: right; width: 22mm; }
        td.matricule { width: 30mm; white-space: nowrap; }
        tr { page-break-inside: avoid; }
    </style>
</head>
<body>
    <h1>Relevés de notes {{ $liasse->niveau }} · {{ $liasse->annee }}</h1>
    <p class="discret">D'après les archives du logiciel ACMA. Liasse d'impression éditée le {{ $edite_le->format('d/m/Y à H:i') }} : elle n'a pas de valeur propre, chaque relevé porte son numéro et son code de vérification.</p>

    <h2>Nombres</h2>
    <table>
        <tr><td>Relevés délivrés pour cette liasse</td><td class="nombre">{{ $nombres['nb_delivres'] }}</td></tr>
        <tr><td>Relevés déjà délivrés, repris tels quels</td><td class="nombre">{{ $nombres['nb_reutilises'] }}</td></tr>
        <tr><td>Inscriptions sans relevé</td><td class="nombre">{{ $nombres['nb_refuses'] }}</td></tr>
    </table>

    <h2>Inscriptions sans relevé</h2>
    @if ($refuses === [])
        <p>Aucune.</p>
    @else
        <table>
            <tr><th>Matricule</th><th>Motif</th></tr>
            @foreach ($refuses as $refus)
                <tr><td class="matricule">{{ $refus['matricule'] }}</td><td>{{ $refus['motif'] }}</td></tr>
            @endforeach
        </table>
    @endif

    <h2>Admis sans toutes les UE : à vérifier avant signature</h2>
    @if ($a_verifier === [])
        <p>Aucun.</p>
    @else
        <p class="discret">La décision enregistrée fait foi ; le relevé porte les notes telles qu'elles figurent dans l'archive.</p>
        <table>
            <tr><th>Matricule</th></tr>
            @foreach ($a_verifier as $matricule)
                <tr><td class="matricule">{{ $matricule }}</td></tr>
            @endforeach
        </table>
    @endif
</body>
</html>
