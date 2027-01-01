<?php

use App\Jobs\SendPush;
use App\Models\User;
use App\Services\Admin\MediaModeration;
use App\Services\Media\MediaDecisionNotifier;
use App\Services\Storage\MediaStorage;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Admin\Support\Seed;
use Tests\Support\FakeMediaStorage;

/**
 * Décision de modération sur une photo de profil : la personne doit l'apprendre.
 *  - `GET /me` garde la photo refusée dans `profile.media` (statut `rejected`, sans adresse ni motif) pendant 30 jours, ou jusqu'à
 *    ce qu'elle la supprime ; les autres personnes ne la voient jamais ;
 *  - une notification (catégorie « messages », texte générique, jamais le motif) part à la décision, comme pour les photos envoyées
 *    en conversation ; l'application l'ouvre sur l'onglet Profil (`type` = `profile_media`).
 */

/** @return array{0: User, 1: string} */
function ppd_member(): array
{
    $u = User::factory()->create(['birthdate' => '1995-06-15']);
    DB::table('profiles')->insert([
        'id' => (string) Str::uuid(), 'user_id' => $u->id, 'display_name' => 'P'.substr($u->id, 0, 5), 'gender' => 'woman',
        'origin_country' => 'CM', 'residence_country' => 'FR', 'intent' => 'flirt', 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('notification_prefs')->insert(['user_id' => $u->id, 'created_at' => now(), 'updated_at' => now()]);

    return [$u, 'Bearer '.$u->createToken('t')->plainTextToken];
}

function ppd_as(string $bearer)
{
    app('auth')->forgetGuards();

    return test()->withHeader('Authorization', $bearer);
}

/** Média de profil à un emplacement précis (la position sert l'index unique des emplacements occupés). */
function ppd_photo(string $userId, string $status, int $position, ?string $label = null, ?string $updatedAt = null, string $kind = 'profile_photo'): string
{
    $id = (string) Str::uuid();
    DB::table('media')->insert([
        'id' => $id, 'user_id' => $userId, 'kind' => $kind, 'status' => $status, 'storage_key' => "u/$userId/$kind/$id.jpg", 'mime_type' => 'image/jpeg',
        'size_bytes' => 1234, 'position' => $position, 'moderation_label' => $label, 'created_at' => $updatedAt ?? now(), 'updated_at' => $updatedAt ?? now(),
    ]);

    return $id;
}

beforeEach(function () {
    app()->instance(MediaStorage::class, new FakeMediaStorage);
});

// ---------- ce que la personne voit ----------

it('GET /me garde la photo refusée, sans adresse ni motif, et oublie celles de plus de 30 jours', function () {
    [$u, $bearer] = ppd_member();
    $approved = ppd_photo($u->id, 'approved', 0);
    $processing = ppd_photo($u->id, 'processing', 1);
    $rejected = ppd_photo($u->id, 'rejected', 2, 'nudity', now()->subDays(3)->toDateTimeString());
    ppd_photo($u->id, 'rejected', 3, 'spam', now()->subDays(31)->toDateTimeString());

    $res = ppd_as($bearer)->getJson('/api/v1/me')->assertOk();
    $media = collect($res->json('profile.media'))->keyBy('id');

    expect($media->keys()->all())->toEqualCanonicalizing([$approved, $processing, $rejected])
        ->and($media[$rejected]['status'])->toBe('rejected')
        ->and($media[$rejected]['url'])->toBeNull()
        ->and($media[$approved]['url'])->not->toBeNull()
        ->and($res->getContent())->not->toContain('nudity')->not->toContain('spam')->not->toContain('moderation_label');
});

it('une photo refusée n’apparaît jamais sur le profil vu par les autres', function () {
    [$u] = ppd_member();
    [, $viewer] = ppd_member();
    ppd_photo($u->id, 'approved', 0);
    ppd_photo($u->id, 'rejected', 1, 'nudity');

    $media = ppd_as($viewer)->getJson('/api/v1/profiles/'.$u->id)->assertOk()->json('media');

    expect($media)->toHaveCount(1)->and($media[0]['status'])->toBeNull();
});

it('la personne supprime la photo refusée : elle disparaît de sa liste', function () {
    [$u, $bearer] = ppd_member();
    $rejected = ppd_photo($u->id, 'rejected', 0, 'illegal');

    ppd_as($bearer)->deleteJson('/api/v1/media/'.$rejected)->assertNoContent();

    expect(ppd_as($bearer)->getJson('/api/v1/me')->json('profile.media'))->toBe([]);
});

it('une photo refusée ne prend aucun emplacement et ne gêne ni l’ajout ni l’ordre', function () {
    [$u, $bearer] = ppd_member();
    $ids = [];
    foreach (range(0, 4) as $position) {
        $ids[] = ppd_photo($u->id, 'approved', $position);
    }
    ppd_photo($u->id, 'rejected', 5, 'other');

    // L'ordre porte sur les cinq photos en place : la photo refusée n'y figure pas (sinon la liste serait jugée incomplète).
    ppd_as($bearer)->putJson('/api/v1/me/media/order', ['ids' => array_reverse($ids)])->assertOk();
    // Cinq photos en place et une refusée : il reste un emplacement sur six.
    ppd_as($bearer)->postJson('/api/v1/media/upload-url', ['kind' => 'profile_photo', 'mime_type' => 'image/jpeg', 'size_bytes' => 2000])->assertCreated();
});

// ---------- l'avis de décision ----------

it('prévient la personne quand une modératrice refuse sa photo : catégorie messages, texte générique, jamais le motif', function () {
    Queue::fake();
    Filament::setCurrentPanel('admin');
    $mod = Seed::staff('moderator');
    $this->actingAs($mod, 'staff');
    [$u] = ppd_member();
    $photo = ppd_photo($u->id, 'processing', 0);

    app(MediaModeration::class)->reject($mod, $photo, 'nudity');

    Queue::assertPushed(SendPush::class, fn (SendPush $job) => $job->userId === $u->id && $job->kind === 'messages' && $job->title === 'Photo refusée'
        && $job->data === ['type' => 'profile_media', 'kind' => 'profile_photo']
        && ! str_contains(strtolower($job->title.$job->body.json_encode($job->data)), 'nudity'));
    Queue::assertPushed(SendPush::class, 1);
});

it('prévient la personne quand sa photo est approuvée', function () {
    Queue::fake();
    Filament::setCurrentPanel('admin');
    $mod = Seed::staff('moderator');
    $this->actingAs($mod, 'staff');
    [$u] = ppd_member();
    $photo = ppd_photo($u->id, 'processing', 0);

    app(MediaModeration::class)->approve($mod, $photo);

    Queue::assertPushed(SendPush::class, fn (SendPush $job) => $job->userId === $u->id && $job->kind === 'messages' && $job->title === 'Photo approuvée'
        && $job->data === ['type' => 'profile_media', 'kind' => 'profile_photo']);
});

it('une vidéo de profil refusée par le traitement automatique prévient aussi, avec son propre texte', function () {
    Queue::fake();
    [$u] = ppd_member();
    $video = ppd_photo($u->id, 'rejected', 0, 'unreadable', null, 'profile_video');

    app(MediaDecisionNotifier::class)->decided($video, 'rejected');

    Queue::assertPushed(SendPush::class, fn (SendPush $job) => $job->userId === $u->id && $job->title === 'Vidéo refusée' && $job->data === ['type' => 'profile_media', 'kind' => 'profile_video']);
});

it('n’avertit pas pour un selfie de vérification, qui a sa propre file', function () {
    Queue::fake();
    [$u] = ppd_member();
    $selfie = ppd_photo($u->id, 'rejected', 0, 'other', null, 'verification_selfie');

    app(MediaDecisionNotifier::class)->decided($selfie, 'rejected');

    Queue::assertNothingPushed();
});
