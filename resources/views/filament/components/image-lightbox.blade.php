<style>
    .saved-ad-lightbox[x-cloak] {
        display: none !important;
    }

    .saved-ad-lightbox {
        position: fixed;
        inset: 0;
        z-index: 99999;
        display: flex;
        flex-direction: column;
        background: rgba(10, 10, 12, 0.94);
        backdrop-filter: blur(4px);
        color: #f9fafb;
        user-select: none;
    }

    .saved-ad-lightbox__header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 1rem;
        padding: 0.75rem 1.25rem;
        background: rgba(0, 0, 0, 0.45);
        border-bottom: 1px solid rgba(255, 255, 255, 0.1);
        flex-shrink: 0;
    }

    .saved-ad-lightbox__title-wrap {
        display: flex;
        align-items: center;
        gap: 0.75rem;
        min-width: 0;
    }

    .saved-ad-lightbox__counter {
        display: inline-flex;
        align-items: center;
        padding: 0.2rem 0.6rem;
        border-radius: 9999px;
        background: rgba(255, 255, 255, 0.14);
        font-size: 0.75rem;
        font-weight: 600;
        white-space: nowrap;
        flex-shrink: 0;
    }

    .saved-ad-lightbox__title {
        font-size: 0.9rem;
        font-weight: 500;
        color: #e5e7eb;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
    }

    .saved-ad-lightbox__actions {
        display: flex;
        align-items: center;
        gap: 0.5rem;
        flex-shrink: 0;
    }

    .saved-ad-lightbox__btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 0.35rem;
        padding: 0.4rem 0.75rem;
        border-radius: 0.5rem;
        border: 1px solid rgba(255, 255, 255, 0.18);
        background: rgba(255, 255, 255, 0.08);
        color: #f9fafb;
        font-size: 0.8rem;
        font-weight: 500;
        text-decoration: none;
        cursor: pointer;
        transition: background-color 0.15s ease, border-color 0.15s ease;
    }

    .saved-ad-lightbox__btn:hover {
        background: rgba(255, 255, 255, 0.2);
        border-color: rgba(255, 255, 255, 0.35);
    }

    .saved-ad-lightbox__close {
        width: 2.25rem;
        height: 2.25rem;
        padding: 0;
        font-size: 1.25rem;
        line-height: 1;
    }

    .saved-ad-lightbox__stage {
        position: relative;
        flex: 1 1 auto;
        display: flex;
        align-items: center;
        justify-content: center;
        overflow: auto;
        padding: 1rem 4rem;
        min-height: 0;
    }

    .saved-ad-lightbox__stage--zoomed {
        align-items: flex-start;
        justify-content: flex-start;
        padding: 1.5rem;
    }

    .saved-ad-lightbox__img {
        max-width: 100%;
        max-height: 100%;
        width: auto;
        height: auto;
        object-fit: contain;
        border-radius: 0.5rem;
        box-shadow: 0 20px 50px rgba(0, 0, 0, 0.6);
        cursor: zoom-in;
        background: rgba(255, 255, 255, 0.03);
    }

    .saved-ad-lightbox__img--zoomed {
        max-width: none;
        max-height: none;
        cursor: zoom-out;
        margin: auto;
    }

    .saved-ad-lightbox__nav {
        position: fixed;
        top: 50%;
        transform: translateY(-50%);
        z-index: 2;
        width: 3rem;
        height: 3rem;
        border-radius: 9999px;
        border: 1px solid rgba(255, 255, 255, 0.22);
        background: rgba(0, 0, 0, 0.6);
        color: #ffffff;
        font-size: 1.75rem;
        line-height: 1;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        cursor: pointer;
        transition: background-color 0.15s ease, transform 0.15s ease;
    }

    .saved-ad-lightbox__nav:hover {
        background: rgba(255, 255, 255, 0.2);
    }

    .saved-ad-lightbox__nav--prev {
        left: 1rem;
    }

    .saved-ad-lightbox__nav--next {
        right: 1rem;
    }

    .saved-ad-lightbox__thumbs {
        display: flex;
        align-items: center;
        justify-content: center;
        gap: 0.5rem;
        padding: 0.65rem 1rem;
        background: rgba(0, 0, 0, 0.55);
        border-top: 1px solid rgba(255, 255, 255, 0.1);
        overflow-x: auto;
        flex-shrink: 0;
    }

    .saved-ad-lightbox__thumb {
        width: 3.75rem;
        height: 2.75rem;
        padding: 0;
        border-radius: 0.375rem;
        overflow: hidden;
        border: 2px solid transparent;
        opacity: 0.55;
        cursor: pointer;
        flex-shrink: 0;
        background: #111827;
        transition: opacity 0.15s ease, border-color 0.15s ease, transform 0.15s ease;
    }

    .saved-ad-lightbox__thumb:hover {
        opacity: 0.9;
    }

    .saved-ad-lightbox__thumb--active {
        opacity: 1;
        border-color: #f59e0b;
        transform: scale(1.04);
    }

    .saved-ad-lightbox__thumb img {
        width: 100%;
        height: 100%;
        object-fit: cover;
        display: block;
    }

    @media (max-width: 640px) {
        .saved-ad-lightbox__stage {
            padding: 0.75rem;
        }

        .saved-ad-lightbox__nav {
            width: 2.5rem;
            height: 2.5rem;
            font-size: 1.5rem;
        }

        .saved-ad-lightbox__nav--prev {
            left: 0.5rem;
        }

        .saved-ad-lightbox__nav--next {
            right: 0.5rem;
        }
    }
</style>

<div
    id="saved-ad-image-lightbox"
    role="dialog"
    aria-modal="true"
    aria-label="Перегляд фото"
    x-data="{
        isOpen: false,
        images: [],
        index: 0,
        title: '',
        zoomed: false,
        _onKeydown: null,

        init() {
            this._onKeydown = (e) => {
                if (!this.isOpen) {
                    return;
                }

                if (e.key === 'Escape') {
                    e.preventDefault();
                    e.stopPropagation();
                    e.stopImmediatePropagation();
                    this.close();
                } else if (e.key === 'ArrowLeft') {
                    e.preventDefault();
                    e.stopPropagation();
                    this.prev();
                } else if (e.key === 'ArrowRight') {
                    e.preventDefault();
                    e.stopPropagation();
                    this.next();
                }
            };

            window.addEventListener('keydown', this._onKeydown, true);
        },

        destroy() {
            if (this._onKeydown) {
                window.removeEventListener('keydown', this._onKeydown, true);
            }
        },

        get currentImage() {
            return this.images[this.index] ?? '';
        },

        open(detail) {
            const rawImages = Array.isArray(detail?.images) ? detail.images : [];
            const validImages = rawImages.filter((url) => typeof url === 'string' && url.length > 0);

            if (validImages.length === 0) {
                return;
            }

            const requestedIndex = Number.isInteger(detail?.index) ? detail.index : 0;

            this.images = validImages;
            this.index = Math.max(0, Math.min(requestedIndex, validImages.length - 1));
            this.title = typeof detail?.title === 'string' ? detail.title : '';
            this.zoomed = false;
            this.isOpen = true;
        },

        close() {
            this.isOpen = false;
            this.zoomed = false;
        },

        prev() {
            if (this.images.length <= 1) {
                return;
            }

            this.index = (this.index - 1 + this.images.length) % this.images.length;
            this.zoomed = false;
        },

        next() {
            if (this.images.length <= 1) {
                return;
            }

            this.index = (this.index + 1) % this.images.length;
            this.zoomed = false;
        },

        select(i) {
            if (i < 0 || i >= this.images.length) {
                return;
            }

            this.index = i;
            this.zoomed = false;
        },

        toggleZoom() {
            this.zoomed = !this.zoomed;
        },
    }"
    x-on:open-saved-ad-lightbox.window="open($event.detail)"
    x-bind:class="{ 'fi-modal-open': isOpen }"
    x-show="isOpen"
    x-trap.noscroll="isOpen"
    x-cloak
    class="saved-ad-lightbox"
>
    <div class="saved-ad-lightbox__header">
        <div class="saved-ad-lightbox__title-wrap">
            <span
                class="saved-ad-lightbox__counter"
                x-text="(index + 1) + ' / ' + images.length"
            ></span>
            <span
                class="saved-ad-lightbox__title"
                x-show="title"
                x-text="title"
            ></span>
        </div>

        <div class="saved-ad-lightbox__actions">
            <button
                type="button"
                class="saved-ad-lightbox__btn"
                x-on:click="toggleZoom()"
                x-text="zoomed ? 'Вмістити' : '1:1'"
                title="Перемкнути масштаб"
            ></button>

            <a
                class="saved-ad-lightbox__btn"
                x-bind:href="currentImage"
                target="_blank"
                rel="noopener noreferrer"
                title="Відкрити зображення у новій вкладці"
            >
                Оригінал ↗
            </a>

            <button
                type="button"
                class="saved-ad-lightbox__btn saved-ad-lightbox__close"
                x-on:click="close()"
                aria-label="Закрити"
                title="Закрити (Esc)"
            >
                ×
            </button>
        </div>
    </div>

    <div
        class="saved-ad-lightbox__stage"
        x-bind:class="{ 'saved-ad-lightbox__stage--zoomed': zoomed }"
        x-on:click.self="close()"
    >
        <button
            type="button"
            class="saved-ad-lightbox__nav saved-ad-lightbox__nav--prev"
            x-show="images.length > 1"
            x-on:click.stop="prev()"
            aria-label="Попереднє фото"
            title="Попереднє фото (←)"
        >
            ‹
        </button>

        <img
            x-bind:src="currentImage"
            x-bind:alt="title || 'Фото оголошення'"
            x-bind:class="{ 'saved-ad-lightbox__img--zoomed': zoomed }"
            class="saved-ad-lightbox__img"
            x-on:click.stop="toggleZoom()"
        />

        <button
            type="button"
            class="saved-ad-lightbox__nav saved-ad-lightbox__nav--next"
            x-show="images.length > 1"
            x-on:click.stop="next()"
            aria-label="Наступне фото"
            title="Наступне фото (→)"
        >
            ›
        </button>
    </div>

    <div
        class="saved-ad-lightbox__thumbs"
        x-show="images.length > 1"
    >
        <template x-for="(img, i) in images" :key="i">
            <button
                type="button"
                class="saved-ad-lightbox__thumb"
                x-bind:class="{ 'saved-ad-lightbox__thumb--active': i === index }"
                x-on:click.stop="select(i)"
                x-bind:aria-label="'Фото ' + (i + 1)"
            >
                <img x-bind:src="img" alt="" loading="lazy" />
            </button>
        </template>
    </div>
</div>
