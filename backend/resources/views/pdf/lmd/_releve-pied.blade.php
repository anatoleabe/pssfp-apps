{{-- Pied des documents de scolarité au format des relevés : signature, vérification, exemplaire unique. --}}
<style>.rl-pied { page-break-inside:avoid; } .rl-pied table { margin-top:3mm !important; } .rl-nb { margin:3mm 0 0; font-size:7.5pt; text-align:center; color:#5C5C5C; }</style>
<div class="rl-pied">
{{-- Signataire des relevés et attestations de la FSEG (chef de projet, 02/12/2026). --}}
{{-- Un aperçu ne se signe pas. --}}
@if ($qr !== null)
<table class="signatures"><tr><td></td><td style="text-align:center;width:70mm;">Soa, le / <em>the</em> {{ $edite_le->format('d/m/Y') }}<br><strong>Le Doyen</strong> / <em>The Dean</em></td></tr></table>
@endif
@include('pdf.lmd._verification')
@if ($qr !== null)
<p class="rl-nb">N.B. : Il n'est délivré qu'un seul exemplaire de ce document. Il appartient au titulaire d'en faire établir des copies certifiées conformes.<br><em>Only one copy of this document shall be issued. It is in the interest of the holder to make as many certified true copies as he (she) may desire.</em></p>
@endif
</div>
