{{-- À l'image du client (contrat § 9) : logo en https seulement, sans envoyer l'adresse de la page, texte simple. --}}
@if ($branding)
    <div class="zm-client {{ $compact ?? false ? 'zm-client-compact' : '' }}" data-client-brand>
        @if ($branding['logo_url'])
            <img class="zm-client-logo" src="{{ $branding['logo_url'] }}" alt="{{ $branding['company'] ? 'Logo '.$branding['company'] : 'Logo' }}" referrerpolicy="no-referrer" decoding="async" data-client-logo>
        @endif
        @if ($branding['company'])
            <p class="zm-client-company">{{ $branding['company'] }}</p>
        @endif
        @if ($branding['welcome'])
            <p class="zm-client-welcome">{{ $branding['welcome'] }}</p>
        @endif
    </div>
@endif
