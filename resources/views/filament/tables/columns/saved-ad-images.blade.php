@php
    use Illuminate\Support\Js;

    $record = $getRecord();
    $images = is_array($record?->images)
        ? array_values(array_filter($record->images, static fn (mixed $url): bool => is_string($url) && $url !== ''))
        : [];
@endphp

@if ($images === [])
    <span style="color: #9ca3af; font-size: 0.875rem;">—</span>
@else
    <div
        x-data="{
            images: {{ Js::from($images) }},
            title: {{ Js::from($record->title ?? '') }},
        }"
        style="display: inline-flex; align-items: center;"
    >
        <button
            type="button"
            x-on:click.stop="$dispatch('open-saved-ad-lightbox', { images: images, index: 0, title: title })"
            title="Відкрити фото ({{ count($images) }})"
            aria-label="Відкрити фото ({{ count($images) }})"
            style="display: inline-flex; align-items: center; gap: 0.5rem; padding: 0.15rem; border-radius: 0.5rem; border: 1px solid rgba(156, 163, 175, 0.35); background: rgba(156, 163, 175, 0.08); cursor: pointer; transition: border-color 0.15s ease, transform 0.15s ease;"
            onmouseover="this.style.borderColor='#f59e0b'; this.style.transform='scale(1.03)';"
            onmouseout="this.style.borderColor='rgba(156, 163, 175, 0.35)'; this.style.transform='scale(1)';"
        >
            <img
                src="{{ $images[0] }}"
                alt=""
                loading="lazy"
                style="width: 3.5rem; height: 2.625rem; object-fit: cover; border-radius: 0.375rem; display: block;"
            />
            <span style="padding-right: 0.45rem; font-size: 0.75rem; font-weight: 600; white-space: nowrap;">
                {{ count($images) }} шт.
            </span>
        </button>
    </div>
@endif
