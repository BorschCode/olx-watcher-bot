@php
    use Illuminate\Support\Js;

    $record = $getRecord();
    $rawImages = $record?->images ?? $getState();
    $images = is_array($rawImages)
        ? array_values(array_filter($rawImages, static fn (mixed $url): bool => is_string($url) && $url !== ''))
        : [];
@endphp

@if ($images !== [])
    <div
        x-data="{
            images: {{ Js::from($images) }},
            title: {{ Js::from($record->title ?? '') }},
        }"
        style="display: grid; grid-template-columns: repeat(auto-fill, minmax(170px, 1fr)); gap: 0.75rem; width: 100%;"
    >
        @foreach ($images as $index => $imageUrl)
            <button
                type="button"
                x-on:click.stop="$dispatch('open-saved-ad-lightbox', { images: images, index: {{ $index }}, title: title })"
                title="Відкрити у повному розмірі"
                aria-label="Відкрити фото {{ $index + 1 }} у повному розмірі"
                style="position: relative; display: block; width: 100%; padding: 0; border-radius: 0.5rem; overflow: hidden; border: 1px solid rgba(156, 163, 175, 0.3); background: rgba(17, 24, 39, 0.06); cursor: zoom-in; transition: border-color 0.15s ease, transform 0.15s ease;"
                onmouseover="this.style.borderColor='#f59e0b'; this.style.transform='translateY(-1px)';"
                onmouseout="this.style.borderColor='rgba(156, 163, 175, 0.3)'; this.style.transform='translateY(0)';"
            >
                <img
                    src="{{ $imageUrl }}"
                    alt="{{ ($record->title ?? 'Фото') . ' — ' . ($index + 1) }}"
                    loading="lazy"
                    style="width: 100%; height: 11rem; object-fit: cover; display: block;"
                />
                <span style="position: absolute; top: 0.45rem; right: 0.45rem; padding: 0.15rem 0.45rem; border-radius: 9999px; background: rgba(0, 0, 0, 0.68); color: #ffffff; font-size: 0.7rem; font-weight: 600; line-height: 1.2;">
                    {{ $index + 1 }} / {{ count($images) }}
                </span>
            </button>
        @endforeach
    </div>
@endif
