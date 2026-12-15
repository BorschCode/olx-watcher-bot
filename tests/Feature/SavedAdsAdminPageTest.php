<?php

use App\Filament\Resources\SavedAds\Pages\ManageSavedAds;
use App\Models\SavedAd;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

test('admin saved ads page renders image thumbnails and full-size lightbox popup', function () {
    $user = User::factory()->create();

    $adWithImages = SavedAd::factory()->create([
        'title' => 'MacBook Pro "16" test',
        'images' => [
            'https://ireland.apollo.olxcdn.com/v1/files/abc123/image;s=644x461',
            'https://ireland.apollo.olxcdn.com/v1/files/def456/image;s=644x461',
        ],
    ]);

    SavedAd::factory()->create([
        'title' => 'Ad without photos',
        'images' => null,
    ]);

    $this->actingAs($user)
        ->get('/admin/saved-ads')
        ->assertOk()
        ->assertSee('id="saved-ad-image-lightbox"', false)
        ->assertSee('open-saved-ad-lightbox', false)
        ->assertSee('https://ireland.apollo.olxcdn.com/v1/files/abc123/image;s=644x461', false)
        ->assertSee('2 шт.')
        ->assertSee($adWithImages->title);
});

test('admin saved ads view modal renders clickable gallery images for full-size popup', function () {
    $user = User::factory()->create();

    $savedAd = SavedAd::factory()->create([
        'title' => 'iPhone 15 Pro',
        'images' => [
            'https://ireland.apollo.olxcdn.com/v1/files/photo1/image;s=644x461',
            'https://ireland.apollo.olxcdn.com/v1/files/photo2/image;s=644x461',
        ],
    ]);

    $this->actingAs($user);

    Livewire::test(ManageSavedAds::class)
        ->mountAction(TestAction::make('view')->table($savedAd))
        ->assertMountedActionModalSee('https://ireland.apollo.olxcdn.com/v1/files/photo1/image;s=644x461', escape: false)
        ->assertMountedActionModalSee('https://ireland.apollo.olxcdn.com/v1/files/photo2/image;s=644x461', escape: false)
        ->assertMountedActionModalSee('open-saved-ad-lightbox', escape: false)
        ->assertMountedActionModalSee('1 / 2')
        ->assertMountedActionModalSee('2 / 2');
});
