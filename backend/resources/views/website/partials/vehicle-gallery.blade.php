@php
    // Catalogue artwork is excluded: detail views show this vehicle's real photos.
    $galleryPhotos = collect([$vehicle['primary_photo'], ...$vehicle['photos']])->filter()->unique('url')->values();
    $galleryLabels = match ($locale) {
        'ru' => ['open' => 'Открыть фото', 'close' => 'Закрыть', 'previous' => 'Предыдущее фото', 'next' => 'Следующее фото', 'photo' => 'Фото'],
        'uk' => ['open' => 'Відкрити фото', 'close' => 'Закрити', 'previous' => 'Попереднє фото', 'next' => 'Наступне фото', 'photo' => 'Фото'],
        default => ['open' => 'Open photo', 'close' => 'Close', 'previous' => 'Previous photo', 'next' => 'Next photo', 'photo' => 'Photo'],
    };
@endphp
<section class="vehicle-photo-gallery" data-vehicle-gallery aria-label="{{ $t('vehicle_details') }}">
    <div class="vehicle-detail-visual">
        @if($galleryPhotos->isNotEmpty())
            <a href="{{ $galleryPhotos[0]['large'] ?? $galleryPhotos[0]['url'] }}" class="gallery-hero" data-gallery-open aria-label="{{ $galleryLabels['open'] }}: {{ $galleryPhotos[0]['alt'] }}">
                <img src="{{ $galleryPhotos[0]['large'] ?? $galleryPhotos[0]['url'] }}" alt="{{ $galleryPhotos[0]['alt'] }}" width="598" height="640" fetchpriority="high" data-gallery-hero>
            </a>
            <p class="gallery-photo-error" data-gallery-error hidden>{{ $t('photo_pending') }}</p>
        @else
            <div class="photo-pending">{{ $t('photo_pending') }}</div>
        @endif
    </div>
    @if($galleryPhotos->count() > 1)
        <div class="vehicle-gallery" aria-label="{{ $galleryLabels['photo'] }}">
            @foreach($galleryPhotos as $photo)
                <a href="{{ $photo['large'] ?? $photo['url'] }}" data-gallery-thumbnail data-gallery-alt="{{ $photo['alt'] }}" aria-label="{{ $galleryLabels['photo'] }} {{ $loop->iteration }}: {{ $photo['alt'] }}" @if($loop->first) aria-current="true" @endif><img src="{{ $photo['small'] ?? $photo['url'] }}" alt="" width="188" height="150" loading="lazy"></a>
            @endforeach
        </div>
    @endif
    @if($galleryPhotos->isNotEmpty())
        <dialog class="gallery-viewer" data-gallery-viewer aria-label="{{ $galleryLabels['photo'] }}: {{ $vehicle['name'] }}">
            <div class="gallery-viewer-shell">
                <div class="gallery-viewer-toolbar"><span data-gallery-position aria-live="polite"></span><button class="gallery-viewer-icon gallery-viewer-close" type="button" data-gallery-close aria-label="{{ $galleryLabels['close'] }}"><svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true" focusable="false"><path d="M6 6l12 12M18 6L6 18" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/></svg></button></div>
                <div class="gallery-viewer-stage"><img src="{{ $galleryPhotos[0]['large'] ?? $galleryPhotos[0]['url'] }}" alt="{{ $galleryPhotos[0]['alt'] }}" width="900" height="1200" data-gallery-full><p data-gallery-full-error hidden>{{ $t('photo_pending') }}</p></div>
                @if($galleryPhotos->count() > 1)
                    {{-- Big side arrows instead of text buttons; the names stay for screen readers. --}}
                    <div class="gallery-viewer-navigation"><button class="gallery-viewer-icon gallery-viewer-arrow gallery-viewer-previous" type="button" data-gallery-previous aria-label="{{ $galleryLabels['previous'] }}"><svg viewBox="0 0 24 24" width="30" height="30" aria-hidden="true" focusable="false"><path d="M15 4l-8 8 8 8" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg></button><button class="gallery-viewer-icon gallery-viewer-arrow gallery-viewer-next" type="button" data-gallery-next aria-label="{{ $galleryLabels['next'] }}"><svg viewBox="0 0 24 24" width="30" height="30" aria-hidden="true" focusable="false"><path d="M9 4l8 8-8 8" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg></button></div>
                @endif
            </div>
        </dialog>
    @endif
</section>
