<?php

use App\Filament\Resources\SavedAds\Pages\ManageSavedAds;
use App\Models\SavedAd;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

// ── helpers ──────────────────────────────────────────────────────────────────

function adminUser(): User
{
    return User::factory()->create();
}

function editAction(SavedAd $ad)
{
    return Livewire::test(ManageSavedAds::class)
        ->mountAction(TestAction::make('edit')->table($ad));
}

// ── authorization ─────────────────────────────────────────────────────────────

test('unauthenticated user cannot access saved ads admin page', function () {
    $this->get('/admin/saved-ads')->assertRedirect('/admin/login');
});

test('authenticated admin can access saved ads admin page', function () {
    $this->actingAs(adminUser())
        ->get('/admin/saved-ads')
        ->assertOk();
});

// ── notes: create ─────────────────────────────────────────────────────────────

test('admin can add notes to an ad that has none', function () {
    $this->actingAs(adminUser());

    $ad = SavedAd::factory()->create(['notes' => null]);

    editAction($ad)
        ->setActionData(['notes' => 'Цікаве оголошення'])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect($ad->fresh()->notes)->toBe('Цікаве оголошення');
});

// ── notes: update ─────────────────────────────────────────────────────────────

test('admin can update existing notes', function () {
    $this->actingAs(adminUser());

    $ad = SavedAd::factory()->create(['notes' => 'Стара нотатка']);

    editAction($ad)
        ->setActionData(['notes' => 'Нова нотатка'])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect($ad->fresh()->notes)->toBe('Нова нотатка');
});

// ── notes: clear ──────────────────────────────────────────────────────────────

test('admin can clear notes', function () {
    $this->actingAs(adminUser());

    $ad = SavedAd::factory()->create(['notes' => 'Треба видалити']);

    editAction($ad)
        ->setActionData(['notes' => null])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect($ad->fresh()->notes)->toBeNull();
});

// ── notes: multiline ──────────────────────────────────────────────────────────

test('notes support multiline text', function () {
    $this->actingAs(adminUser());

    $ad = SavedAd::factory()->create(['notes' => null]);
    $multiline = "Рядок перший\nРядок другий\nРядок третій";

    editAction($ad)
        ->setActionData(['notes' => $multiline])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect($ad->fresh()->notes)->toBe($multiline);
});

// ── phone: add ────────────────────────────────────────────────────────────────

test('admin can add a phone number to an ad without one', function () {
    $this->actingAs(adminUser());

    $ad = SavedAd::factory()->create(['phone' => null]);

    editAction($ad)
        ->setActionData(['phone' => '+380991234567'])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect($ad->fresh()->phone)->toBe('+380991234567');
});

// ── phone: edit ───────────────────────────────────────────────────────────────

test('admin can edit an existing phone number', function () {
    $this->actingAs(adminUser());

    $ad = SavedAd::factory()->create(['phone' => '+380991111111']);

    editAction($ad)
        ->setActionData(['phone' => '+380992222222'])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect($ad->fresh()->phone)->toBe('+380992222222');
});

// ── phone: clear ──────────────────────────────────────────────────────────────

test('admin can clear a phone number', function () {
    $this->actingAs(adminUser());

    $ad = SavedAd::factory()->create(['phone' => '+380991234567']);

    editAction($ad)
        ->setActionData(['phone' => null])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect($ad->fresh()->phone)->toBeNull();
});

// ── no duplicates ─────────────────────────────────────────────────────────────

test('editing phone and notes does not create duplicate ads', function () {
    $this->actingAs(adminUser());

    $ad = SavedAd::factory()->create(['phone' => null, 'notes' => null]);
    $countBefore = SavedAd::count();

    editAction($ad)
        ->setActionData(['phone' => '+380991234567', 'notes' => 'Нотатка'])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect(SavedAd::count())->toBe($countBefore);
});

// ── correct association ───────────────────────────────────────────────────────

test('notes and phone are saved to the correct ad', function () {
    $this->actingAs(adminUser());

    $target = SavedAd::factory()->create(['notes' => null, 'phone' => null]);
    $other  = SavedAd::factory()->create(['notes' => null, 'phone' => null]);

    editAction($target)
        ->setActionData(['notes' => 'Тільки для цього', 'phone' => '+380990000001'])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect($target->fresh()->notes)->toBe('Тільки для цього');
    expect($other->fresh()->notes)->toBeNull();
    expect($other->fresh()->phone)->toBeNull();
});

// ── persistence ───────────────────────────────────────────────────────────────

test('notes and phone persist after page reload', function () {
    $this->actingAs(adminUser());

    $ad = SavedAd::factory()->create(['notes' => null, 'phone' => null]);

    editAction($ad)
        ->setActionData(['notes' => 'Збережено', 'phone' => '+380991234567'])
        ->callMountedAction();

    // Simulate reload — fresh query from DB
    $reloaded = SavedAd::find($ad->id);
    expect($reloaded->notes)->toBe('Збережено');
    expect($reloaded->phone)->toBe('+380991234567');
});

// ── display in table ──────────────────────────────────────────────────────────

test('notes column is visible in the saved ads table', function () {
    $this->actingAs(adminUser());

    SavedAd::factory()->create(['notes' => 'Видима нотатка']);

    $this->get('/admin/saved-ads')
        ->assertOk()
        ->assertSee('Нотатки');
});

test('phone column is visible in the saved ads table', function () {
    $this->actingAs(adminUser());

    SavedAd::factory()->create(['phone' => '+380991234567']);

    $this->get('/admin/saved-ads')
        ->assertOk()
        ->assertSee('+380991234567');
});

// ── infolist ──────────────────────────────────────────────────────────────────

test('notes appear in the view modal infolist', function () {
    $this->actingAs(adminUser());

    $ad = SavedAd::factory()->create(['notes' => 'Нотатка у модалці']);

    Livewire::test(ManageSavedAds::class)
        ->mountAction(TestAction::make('view')->table($ad))
        ->assertMountedActionModalSee('Нотатка у модалці');
});
