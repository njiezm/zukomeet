{{-- Réglages pendant l'appel : arrière-plan (flou ou image) et haut-parleur (zukomeet-appel.js). --}}
<button type="button" class="btn btn-sm btn-outline-secondary mb-3" data-bg-open><i class="fa-solid fa-image me-2" aria-hidden="true"></i>Choisir un arrière-plan (flou ou image)</button>
<h3 class="zm-settings-title">Haut-parleur</h3>
<div data-speaker-wrap hidden>
    <label for="zm-speaker-call" class="form-label small mb-1">Sortie du son</label>
    <select id="zm-speaker-call" class="form-select form-select-sm mb-2" data-speaker></select>
</div>
<button type="button" class="btn btn-sm btn-outline-secondary" data-speaker-test><i class="fa-solid fa-volume-high me-2" aria-hidden="true"></i>Tester le son</button>
<p class="small text-white-50 mt-2">Un son court est joué sur la sortie choisie, sans déranger les autres participants.</p>
