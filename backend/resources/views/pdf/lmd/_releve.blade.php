{{--
    Relevé de notes, présentation commune (spec du profil académique, P7) : celle des relevés ACMA que connaissent les
    auditeurs. $releve : App\Services\Lmd\PresentationReleve. Grades, MGP et mention selon la grille nationale (P1).
--}}
@include('pdf.lmd._releve-corps', ['releve' => $releve])

@include('pdf.lmd._releve-pied')
