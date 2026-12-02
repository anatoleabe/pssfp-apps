{{-- Aperçu d'une liste de « Listes et états » : le HTML du PDF, isolé dans un cadre (ses styles ne touchent pas l'admin). --}}
@if ($erreur !== null)
    <p role="alert" style="font-size:.875rem;margin:0;">{{ $erreur }}</p>
@else
    <iframe
        srcdoc="{{ $html }}"
        title="Aperçu de la liste"
        sandbox
        style="width:100%;height:70vh;border:1px solid rgba(0,0,0,.15);border-radius:.5rem;background:#fff;"
    ></iframe>
@endif
