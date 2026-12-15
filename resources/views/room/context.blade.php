{{-- Fiche client : organisateurs seulement (jamais dans la page d'un invité). --}}
<div class="zm-panel-body zm-context" data-panel-body="context">
    @if ($context['title'])
        <h3 class="zm-context-title">{{ $context['title'] }}</h3>
    @endif
    @if ($context['lines'] !== [])
        <dl class="zm-context-lines">
            @foreach ($context['lines'] as $line)
                <div><dt>{{ $line['label'] }}</dt><dd>{{ $line['value'] }}</dd></div>
            @endforeach
        </dl>
    @endif
    @if ($context['url'])
        <a class="btn btn-zm w-100" href="{{ $context['url'] }}" target="_blank" rel="noopener noreferrer"><i class="fa-solid fa-arrow-up-right-from-square me-2" aria-hidden="true"></i>Ouvrir dans ZUKO</a>
    @endif
    <p class="small text-white-50 mt-3 mb-0"><i class="fa-solid fa-eye-slash me-1" aria-hidden="true"></i>Visible par vous et votre équipe seulement.</p>
</div>
