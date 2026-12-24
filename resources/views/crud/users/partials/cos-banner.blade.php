@php($cosBanner = app(\App\Services\CosBanner::class)->configuration())
@if ($cosBanner['enabled'] && $cosBanner['image'])
    @php($cosBannerAlt = $cosBanner['alt'] ?: ($cosBanner['url'] ? 'Información destacada de Sefar Universal' : ''))
    @php($cosBannerImage = \Illuminate\Support\Facades\Storage::disk('public')->url($cosBanner['image']))
    @if ($cosBanner['url'])
        <a href="{{ $cosBanner['url'] }}" target="_blank" rel="noopener noreferrer" class="d-block mb-4">
            <img src="{{ $cosBannerImage }}" alt="{{ $cosBannerAlt }}" class="w-100" style="aspect-ratio:4/1;object-fit:cover">
        </a>
    @else
        <img src="{{ $cosBannerImage }}" alt="{{ $cosBannerAlt }}" class="d-block w-100 mb-4" style="aspect-ratio:4/1;object-fit:cover">
    @endif
@endif
