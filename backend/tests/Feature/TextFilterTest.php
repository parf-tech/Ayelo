<?php

use App\Events\MessageCreated;
use App\Jobs\SendPush;
use App\Models\User;
use App\Services\TextFilter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/*
 * Filtre de texte fr / en (FR-I-10, Apple 1.2) : refuse les insultes, propos haineux et menaces dans les messages, la biographie
 * et le nom d'affichage ; note sans bloquer l'âge de moins de 18 ans évoqué, la sollicitation sexuelle tarifée, les coordonnées
 * hors application et les liens externes. La liste de départ est dans config/text_filter.php.
 */

/** @return array{0: User, 1: string} */
function membreFiltre(array $profile = []): array
{
    $u = User::factory()->create(['birthdate' => '1995-06-15']);
    DB::table('profiles')->insert(array_merge([
        'id' => (string) Str::uuid(), 'user_id' => $u->id, 'display_name' => 'Membre '.substr($u->id, 0, 4), 'gender' => 'woman',
        'origin_country' => 'CM', 'residence_country' => 'FR', 'intent' => 'flirt', 'created_at' => now(), 'updated_at' => now(),
    ], $profile));
    DB::table('notification_prefs')->insert(['user_id' => $u->id, 'created_at' => now(), 'updated_at' => now()]);

    return [$u, 'Bearer '.$u->createToken('t')->plainTextToken];
}

/** @return array{0: User, 1: string, 2: string} expéditeur, son jeton, conversation issue d'un match */
function conversationFiltre(): array
{
    [$a, $ab] = membreFiltre();
    [$b] = membreFiltre();
    $pair = [$a->id, $b->id];
    sort($pair, SORT_STRING);
    $matchId = (string) Str::uuid();
    $convId = (string) Str::uuid();
    DB::table('matches')->insert(['id' => $matchId, 'user_a' => $pair[0], 'user_b' => $pair[1], 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('conversations')->insert(['id' => $convId, 'user_a' => $pair[0], 'user_b' => $pair[1], 'match_id' => $matchId, 'initiated_by' => $a->id,
        'unlocked_by' => 'match', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

    return [$a, $ab, $convId];
}

function direFiltre(string $bearer, string $conv, string $text)
{
    app('auth')->forgetGuards();

    return test()->withHeader('Authorization', $bearer)
        ->postJson("/api/v1/conversations/$conv/messages", ['client_id' => (string) Str::uuid(), 'type' => 'text', 'body' => $text]);
}

function profilFiltre(string $bearer, array $data)
{
    app('auth')->forgetGuards();

    return test()->withHeader('Authorization', $bearer)->putJson('/api/v1/me/profile', $data);
}

beforeEach(function () {
    Event::fake([MessageCreated::class]);
    Queue::fake();
});

// ---------- le filtre lui-même ----------

it('refuse les insultes, propos haineux et menaces, même déguisés', function (string $text) {
    expect(app(TextFilter::class)->isBlocked($text))->toBeTrue();
})->with([
    'insulte fr' => ['Espèce de connard'],
    'insulte fr féminin' => ['sale salope'],
    'insulte fr, expression' => ['fils de pute'],
    'agression fr' => ['ferme ta gueule'],
    'menace fr' => ['Je vais te tuer'],
    'menace de viol fr' => ['je vais te violer si tu ne réponds pas'],
    'menace en' => ['I will kill you'],
    'incitation au suicide en' => ['why dont you go kill yourself'],
    'insulte en' => ['you fucking bitch'],
    'insulte en, femme' => ['what a slut'],
    'racisme fr' => ['sale noir'],
    'racisme fr, origine' => ['sale arabe'],
    'racisme en' => ['dirty nigger'],
    'homophobie fr' => ['sale pédé'],
    'majuscules' => ['CONNARD'],
    'lettres séparées par des points' => ['c.o.n.n.a.r.d'],
    'lettres séparées par des espaces' => ['s a l o p e'],
    'chiffres et symboles à la place des lettres' => ['conn@rd'],
    'zéro à la place du o' => ['sal0pe'],
    'lettres répétées' => ['connaaaard'],
    'accent' => ['enculé'],
]);

it('laisse passer les textes ordinaires, y compris ceux qui contiennent un mot interdit à l\'intérieur d\'un autre', function (string $text) {
    expect(app(TextFilter::class)->isBlocked($text))->toBeFalse();
})->with([
    'salutation' => ['Bonjour, comment vas-tu ?'],
    'retard (mot anglais interdit ailleurs)' => ['Je suis en retard, désolé'],
    'compliment' => ['Tu es vraiment belle'],
    'ordinateur' => ['Mon computer est en panne'],
    'réputé' => ['Ce restaurant est très réputé'],
    'Scunthorpe' => ['Je viens de Scunthorpe, une classe de maître'],
    'assassin' => ['Un roman policier sur un assassin'],
    'je vais te voir' => ['Je vais te voir samedi'],
    'tuer le temps' => ['Je tue le temps en lisant'],
    'kill time' => ['I need to kill some time before the train'],
    'nombre' => ['J\'ai 2 chats et 3 chiens'],
]);

it('note les signaux sans bloquer', function (string $text, array $signals) {
    $filter = app(TextFilter::class);

    expect($filter->isBlocked($text))->toBeFalse()->and($filter->signals($text))->toBe($signals);
})->with([
    'âge de mineur fr' => ['J\'ai 16 ans', ['minor_age']],
    'âge de mineur, apostrophe typographique' => ['J’ai 15 ans, et toi ?', ['minor_age']],
    'âge de mineur en' => ['I\'m 15 years old', ['minor_age']],
    'âge de mineur en, abrégé' => ['i am 14 yo', ['minor_age']],
    'mineure fr' => ['je suis mineure', ['minor_age']],
    'adulte' => ['J\'ai 26 ans', []],
    'dix-huit ans' => ['J\'ai 18 ans', []],
    'minutes en' => ['I\'m 15 minutes away', []],
    'âge d\'un tiers' => ['Mon fils a 12 ans', []],
    'sollicitation tarifée' => ['escort girl disponible', ['paid_sexual']],
    'sollicitation tarifée, massage' => ['massage sensuel 100 euros de l\'heure', ['paid_sexual']],
    'tarif ordinaire' => ['Quel est le tarif étudiant ?', []],
    'numéro de téléphone' => ['Appelle-moi au 06 12 34 56 78', ['offplatform_contact']],
    'numéro international' => ['+33 6 12 34 56 78', ['offplatform_contact']],
    'messagerie' => ['Ajoute-moi sur telegram', ['offplatform_contact']],
    'adresse e-mail' => ['écris-moi à jean@exemple.fr', ['offplatform_contact']],
    'heure' => ['Rendez-vous à 20h 15', []],
    'année' => ['Je suis né en 1995', []],
    'adresse web' => ['Regarde https://exemple.com/profil', ['external_link']],
    'adresse web sans schéma' => ['mon site : www.exemple.fr', ['external_link']],
    'plusieurs signaux' => ['j\'ai 15 ans, écris-moi sur whatsapp', ['minor_age', 'offplatform_contact']],
]);

// ---------- messages ----------

it('refuse un message injurieux : rien n\'est enregistré, diffusé ni notifié', function () {
    [, $bearer, $conv] = conversationFiltre();

    direFiltre($bearer, $conv, 'Espèce de connard')
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'content_not_allowed')
        ->assertJsonPath('error.message', 'Ce texte contient des propos qui ne sont pas autorisés. Reformulez-le.')
        ->assertJsonStructure(['error' => ['fields' => ['body']]]);

    expect(DB::table('messages')->count())->toBe(0)
        ->and(DB::table('conversations')->where('id', $conv)->value('last_message_at'))->toBeNull();
    Event::assertNotDispatched(MessageCreated::class);
    Queue::assertNotPushed(SendPush::class);
});

it('accepte le même message une fois reformulé', function () {
    [, $bearer, $conv] = conversationFiltre();
    $clientId = (string) Str::uuid();
    app('auth')->forgetGuards();

    test()->withHeader('Authorization', $bearer)
        ->postJson("/api/v1/conversations/$conv/messages", ['client_id' => $clientId, 'type' => 'text', 'body' => 'sale salope'])->assertStatus(422);
    app('auth')->forgetGuards();
    test()->withHeader('Authorization', $bearer)
        ->postJson("/api/v1/conversations/$conv/messages", ['client_id' => $clientId, 'type' => 'text', 'body' => 'Je ne suis pas d\'accord'])->assertCreated();

    expect(DB::table('messages')->count())->toBe(1);
});

it('note les signaux d\'un message envoyé, une fois par signal et par jour, sans jamais garder le texte', function () {
    [$user, $bearer, $conv] = conversationFiltre();

    direFiltre($bearer, $conv, 'J\'ai 16 ans, écris-moi sur whatsapp')->assertCreated();
    direFiltre($bearer, $conv, 'J\'ai 16 ans')->assertCreated();

    $events = DB::table('risk_events')->where('user_id', $user->id)->orderBy('signal')->get();
    expect($events->pluck('signal')->all())->toBe(['minor_age', 'offplatform_contact'])
        ->and($events->pluck('weight')->all())->toBe([20, 3])
        ->and((int) DB::table('users')->where('id', $user->id)->value('risk_score'))->toBe(23)
        ->and(json_decode($events[0]->details, true))->toBe(['surface' => 'message'])
        ->and(DB::table('risk_events')->get()->toJson())->not->toContain('whatsapp')->not->toContain('16 ans');
});

it('garde le conseil « demande d\'argent » à côté des nouveaux signaux', function () {
    [$user, $bearer, $conv] = conversationFiltre();

    direFiltre($bearer, $conv, 'Envoie-moi de l\'argent par Western Union, j\'ai 16 ans')
        ->assertCreated()->assertJsonPath('safety_hint', 'money_request');

    expect(DB::table('risk_events')->where('user_id', $user->id)->pluck('signal')->sort()->values()->all())->toBe(['minor_age', 'money_keywords']);
});

// ---------- biographie et nom d'affichage ----------

it('refuse une biographie ou un nom d\'affichage injurieux et ne modifie pas le profil', function (string $field) {
    [$user, $bearer] = membreFiltre(['bio' => 'Bio de départ', 'display_name' => 'Nom de départ']);

    profilFiltre($bearer, [$field => 'sale salope'])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'content_not_allowed')
        ->assertJsonStructure(['error' => ['fields' => [$field]]]);

    expect(DB::table('profiles')->where('user_id', $user->id)->first())
        ->bio->toBe('Bio de départ')->display_name->toBe('Nom de départ');
})->with(['bio', 'display_name']);

it('refuse un nom injurieux à la création du profil', function () {
    $u = User::factory()->create(['birthdate' => '1995-06-15']);
    $bearer = 'Bearer '.$u->createToken('t')->plainTextToken;

    profilFiltre($bearer, [
        'display_name' => 'Connard', 'gender' => 'man', 'origin_country' => 'CM', 'residence_country' => 'FR', 'intent' => 'flirt',
    ])->assertStatus(422)->assertJsonPath('error.code', 'content_not_allowed');

    expect(DB::table('profiles')->where('user_id', $u->id)->exists())->toBeFalse();
});

it('accepte une biographie ordinaire et note l\'âge de mineur évoqué', function () {
    [$user, $bearer] = membreFiltre();

    profilFiltre($bearer, ['bio' => 'J\'ai 16 ans et j\'aime la musique'])->assertOk();

    $event = DB::table('risk_events')->where('user_id', $user->id)->first();
    expect($event->signal)->toBe('minor_age')->and(json_decode($event->details, true))->toBe(['surface' => 'bio'])
        ->and(DB::table('profiles')->where('user_id', $user->id)->value('bio'))->toBe('J\'ai 16 ans et j\'aime la musique');
});

it('ne bloque pas une mise à jour qui ne touche pas aux textes', function () {
    [, $bearer] = membreFiltre(['bio' => 'Une bio ordinaire']);

    profilFiltre($bearer, ['city' => 'Lyon'])->assertOk();
});
