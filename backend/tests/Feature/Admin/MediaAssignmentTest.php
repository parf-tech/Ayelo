<?php

// File « Médias à modérer » : attribution (« Prendre ») avec verrou, comme pour les signalements, et décision depuis la fenêtre d'aperçu.
// - un média pris par une personne ne peut être approuvé ou refusé que par elle (le verrou expire au bout de `admin.assignment_ttl_minutes`) ;
// - l'administrateur peut le reprendre ; toute prise, libération ou reprise est tracée ;
// - la décision lève l'attribution ; l'aperçu, lui, reste possible (lecture seule, déjà journalisée).

use App\Filament\Models\MediaItem;
use App\Filament\Resources\MediaItemResource\Pages\ListMediaItems;
use App\Services\Admin\MediaAssignment;
use App\Services\Admin\MediaModeration;
use App\Services\Storage\MediaStorage;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Feature\Admin\Support\Seed;
use Tests\Support\FakeMediaStorage;

beforeEach(function () {
    Filament::setCurrentPanel('admin');
    Queue::fake();
    app()->instance(MediaStorage::class, new FakeMediaStorage);
    $this->mod = Seed::staff('moderator');
    $this->other = Seed::staff('moderator');
    $this->admin = Seed::staff('admin');
    $this->assign = app(MediaAssignment::class);
    $this->moderation = app(MediaModeration::class);
});

function ma_row(string $id): object
{
    return DB::table('media')->find($id);
}

function ma_media(string $kind = 'profile_photo', string $status = 'processing'): string
{
    return Seed::media(Seed::user()->id, $kind, $status, 'u/x/'.str()->uuid().'.jpg');
}

// ---------- attribution ----------

it('prend un média : attribué, horodaté, tracé', function () {
    $m = ma_media();

    $this->assign->claim($this->mod, $m);

    $row = ma_row($m);
    expect($row->assigned_to)->toBe($this->mod->id)->and($row->assigned_at)->not->toBeNull();
    $audit = Seed::audit('media.claim');
    expect($audit->actor_staff_id)->toBe($this->mod->id)->and($audit->subject_id)->toBe($m);
});

it('refuse de prendre un média pris par une autre personne, tant que le verrou n’a pas expiré', function () {
    $m = ma_media();
    $this->assign->claim($this->mod, $m);

    expect(fn () => $this->assign->claim($this->other, $m))->toThrow(DomainException::class);
    expect(ma_row($m)->assigned_to)->toBe($this->mod->id);

    DB::table('media')->where('id', $m)->update(['assigned_at' => now()->subMinutes(config('admin.assignment_ttl_minutes') + 1)]);
    $this->assign->claim($this->other, $m);
    expect(ma_row($m)->assigned_to)->toBe($this->other->id);
});

it('reprendre son propre média renouvelle le verrou', function () {
    $m = ma_media();
    $this->assign->claim($this->mod, $m);
    DB::table('media')->where('id', $m)->update(['assigned_at' => now()->subMinutes(30)]);

    $this->assign->claim($this->mod, $m);

    expect(strtotime(ma_row($m)->assigned_at))->toBeGreaterThan(time() - 60);
});

it('ne prend ni un média déjà traité ni un selfie de vérification', function () {
    expect(fn () => $this->assign->claim($this->mod, ma_media('profile_photo', 'approved')))->toThrow(DomainException::class);
    expect(fn () => $this->assign->claim($this->mod, ma_media('verification_selfie', 'processing')))->toThrow(DomainException::class);
});

it('libère : la personne qui l’a pris ou l’administrateur, pas une autre', function () {
    $m = ma_media();
    $this->assign->claim($this->mod, $m);

    expect(fn () => $this->assign->release($this->other, $m))->toThrow(DomainException::class);
    expect(ma_row($m)->assigned_to)->toBe($this->mod->id);

    $this->assign->release($this->mod, $m);
    expect(ma_row($m)->assigned_to)->toBeNull()->and(ma_row($m)->assigned_at)->toBeNull();
    expect(Seed::audit('media.release')->actor_staff_id)->toBe($this->mod->id);

    $this->assign->claim($this->mod, $m);
    $this->assign->release($this->admin, $m);
    expect(ma_row($m)->assigned_to)->toBeNull();
});

it('libérer un média que personne n’a pris est refusé', function () {
    expect(fn () => $this->assign->release($this->mod, ma_media()))->toThrow(DomainException::class);
});

it('l’administrateur reprend un média pris ; un modérateur ne le peut pas', function () {
    $m = ma_media();
    $this->assign->claim($this->mod, $m);

    expect(fn () => $this->assign->claim($this->other, $m, force: true))->toThrow(AuthorizationException::class);
    expect(ma_row($m)->assigned_to)->toBe($this->mod->id);

    $this->assign->claim($this->admin, $m, force: true);
    expect(ma_row($m)->assigned_to)->toBe($this->admin->id);
    $audit = Seed::audit('media.takeover');
    expect($audit->actor_staff_id)->toBe($this->admin->id)->and(json_decode($audit->before, true)['assigned_to'])->toBe($this->mod->id);
});

it('le soutien ne peut ni prendre ni libérer (aucun droit de modération des médias)', function () {
    $m = ma_media();

    expect(fn () => $this->assign->claim(Seed::staff('support'), $m))->toThrow(AuthorizationException::class);
});

// ---------- verrou sur la décision ----------

it('seule la personne qui a pris le média peut le décider ; la décision lève l’attribution', function () {
    $m = ma_media();
    $this->assign->claim($this->mod, $m);

    expect(fn () => $this->moderation->approve($this->other, $m))->toThrow(DomainException::class);
    expect(fn () => $this->moderation->reject($this->other, $m, 'spam'))->toThrow(DomainException::class);
    expect(ma_row($m)->status)->toBe('processing');

    $this->moderation->approve($this->mod, $m);
    $row = ma_row($m);
    expect($row->status)->toBe('approved')->and($row->assigned_to)->toBeNull()->and($row->assigned_at)->toBeNull();
});

it('un refus lève aussi l’attribution', function () {
    $m = ma_media();
    $this->assign->claim($this->mod, $m);

    $this->moderation->reject($this->mod, $m, 'spam');

    expect(ma_row($m)->status)->toBe('rejected')->and(ma_row($m)->assigned_to)->toBeNull();
});

it('un verrou expiré, un média libre ou pris par soi ne bloquent pas la décision', function () {
    $free = ma_media();
    $this->moderation->approve($this->other, $free);
    expect(ma_row($free)->status)->toBe('approved');

    $expired = ma_media();
    $this->assign->claim($this->mod, $expired);
    DB::table('media')->where('id', $expired)->update(['assigned_at' => now()->subMinutes(config('admin.assignment_ttl_minutes') + 5)]);
    $this->moderation->reject($this->other, $expired, 'other');
    expect(ma_row($expired)->status)->toBe('rejected');
});

it('l’aperçu reste possible pour une autre personne : lecture seule, déjà journalisée', function () {
    $m = ma_media();
    $this->assign->claim($this->mod, $m);

    expect($this->moderation->preview($this->other, $m))->toBeString();
});

// ---------- interface ----------

it('la liste propose « Prendre » et « Libérer », affiche qui l’a pris et filtre « Mes médias »', function () {
    $mine = ma_media();
    $theirs = ma_media();
    $free = ma_media();
    $this->assign->claim($this->other, $theirs);
    $this->actingAs($this->mod, 'staff');

    $page = Livewire::test(ListMediaItems::class)
        ->callTableAction('claim', MediaItem::find($mine))
        ->assertHasNoTableActionErrors();
    expect(ma_row($mine)->assigned_to)->toBe($this->mod->id);

    $page->assertTableActionVisible('release', MediaItem::find($mine))
        ->assertTableActionHidden('claim', MediaItem::find($mine))
        ->assertTableActionHidden('claim', MediaItem::find($theirs))
        ->assertTableActionHidden('approve', MediaItem::find($theirs))
        ->assertTableActionHidden('reject', MediaItem::find($theirs))
        ->assertTableActionVisible('approve', MediaItem::find($free))
        ->filterTable('mine')
        ->assertCanSeeTableRecords([MediaItem::find($mine)])
        ->assertCanNotSeeTableRecords([MediaItem::find($theirs), MediaItem::find($free)]);
});

it('l’administrateur voit « Reprendre » sur un média pris par une autre personne', function () {
    $m = ma_media();
    $this->assign->claim($this->mod, $m);
    $this->actingAs($this->admin, 'staff');

    Livewire::test(ListMediaItems::class)
        ->assertTableActionVisible('take_over', MediaItem::find($m))
        ->callTableAction('take_over', MediaItem::find($m));

    expect(ma_row($m)->assigned_to)->toBe($this->admin->id);
});

// ---------- décision depuis la fenêtre d'aperçu ----------

it('l’aperçu propose « Approuver » : le média est approuvé sans fermer la fenêtre puis rouvrir l’action', function () {
    $m = ma_media();
    $this->actingAs($this->mod, 'staff');

    Livewire::test(ListMediaItems::class)
        ->callTableAction('preview', MediaItem::find($m), arguments: ['decision' => 'approve'])
        ->assertHasNoTableActionErrors();

    expect(ma_row($m)->status)->toBe('approved')->and(ma_row($m)->moderated_by)->toBe($this->mod->id);
    expect(Seed::audit('media.approved')->subject_id)->toBe($m);
});

it('l’aperçu propose « Refuser » avec un motif : média refusé, objet supprimé', function () {
    $m = ma_media();
    $this->actingAs($this->mod, 'staff');

    Livewire::test(ListMediaItems::class)
        ->callTableAction('preview', MediaItem::find($m), data: ['label' => 'nudity'], arguments: ['decision' => 'reject'])
        ->assertHasNoTableActionErrors();

    expect(ma_row($m)->status)->toBe('rejected')->and(ma_row($m)->moderation_label)->toBe('nudity');
});

it('un refus depuis l’aperçu sans motif est refusé : rien n’est décidé', function () {
    $m = ma_media();
    $this->actingAs($this->mod, 'staff');

    Livewire::test(ListMediaItems::class)
        ->callTableAction('preview', MediaItem::find($m), arguments: ['decision' => 'reject']);

    expect(ma_row($m)->status)->toBe('processing');
    expect(DB::table('audit_logs')->where('action', 'media.rejected')->count())->toBe(0);
});

it('l’aperçu d’un média pris par une autre personne ne permet pas de le décider', function () {
    $m = ma_media();
    $this->assign->claim($this->other, $m);
    $this->actingAs($this->mod, 'staff');

    Livewire::test(ListMediaItems::class)
        ->callTableAction('preview', MediaItem::find($m), arguments: ['decision' => 'approve']);

    expect(ma_row($m)->status)->toBe('processing');
});

/** Noms des boutons de pied de la fenêtre d'aperçu monté : ce que la personne pourrait cliquer. @return list<string> */
function ma_footer($page): array
{
    $action = $page->instance()->getMountedAction();

    return collect($action->getExtraModalFooterActions())->map(fn ($a) => $a->getName())->values()->all();
}

it('la fenêtre d’aperçu affiche « Approuver » et « Refuser » seulement quand on peut décider', function () {
    $free = ma_media();
    $taken = ma_media();
    $this->assign->claim($this->other, $taken);
    $this->actingAs($this->mod, 'staff');

    $page = Livewire::test(ListMediaItems::class);

    expect(ma_footer($page->mountTableAction('preview', MediaItem::find($free))))->toBe(['approve_from_preview', 'reject_from_preview']);
    expect(ma_footer(Livewire::test(ListMediaItems::class)->mountTableAction('preview', MediaItem::find($taken))))->toBe([]);
});
