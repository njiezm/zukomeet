{{-- Fin de réunion côté invité : prochain rendez-vous et note de satisfaction (zukomeet-orga.js les affiche). --}}
@if ($room->nextBookingUrl())
    <a class="btn btn-zm btn-lg mt-3" href="{{ $room->nextBookingUrl() }}" target="_blank" rel="noopener" data-next-booking hidden><i class="fa-solid fa-calendar-plus me-2" aria-hidden="true"></i>Prendre le prochain rendez-vous</a>
@endif
@if ($room->feedback)
    <form class="zm-summary zm-feedback" data-feedback-form novalidate hidden>
        <fieldset>
            <legend class="zm-summary-title">Votre avis sur cette réunion</legend>
            <div class="zm-stars" data-stars>
                @for ($i = 1; $i <= 5; $i++)
                    <input class="visually-hidden" type="radio" name="rating" id="zm-star-{{ $i }}" value="{{ $i }}" data-star>
                    <label for="zm-star-{{ $i }}" title="{{ $i }} sur 5"><i class="fa-solid fa-star" aria-hidden="true"></i><span class="visually-hidden">{{ $i }} étoile{{ $i > 1 ? 's' : '' }} sur 5</span></label>
                @endfor
            </div>
        </fieldset>
        <label for="zm-feedback-comment" class="form-label small text-white-50 mt-3">Un commentaire ? <span class="text-white-50">(facultatif)</span></label>
        <textarea id="zm-feedback-comment" class="form-control" rows="3" maxlength="500" data-feedback-comment></textarea>
        <div class="alert alert-danger small mt-2 mb-0" data-feedback-error role="alert" hidden></div>
        <button class="btn btn-zm w-100 mt-3" data-feedback-send><i class="fa-solid fa-paper-plane me-2" aria-hidden="true"></i>Envoyer</button>
    </form>
    <p class="mt-3 mb-0" data-feedback-done role="status" hidden><i class="fa-solid fa-heart text-warning me-2" aria-hidden="true"></i>Merci pour votre note !</p>
@endif
