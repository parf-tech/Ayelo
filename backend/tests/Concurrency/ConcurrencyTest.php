<?php

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concurrency\ConcurrentRequests;

/**
 * Concurrence réelle (spécifications 003 T007 et 011 T006).
 *
 * Les tests de la suite Feature tournent dans UNE transaction sur UNE connexion : aucun verrou, aucun index unique ne peut s'y
 * chevaucher. Ici, chaque requête est jouée par son propre processus PHP, sur sa propre connexion, dans une base qui n'a aucune
 * transaction ouverte autour (`<base>_concurrence`, créée puis supprimée par ce fichier). Les requêtes partent en rafale depuis
 * un même signal, et chaque scénario est répété plusieurs fois : une course rare doit se montrer.
 *
 * Vérifié par mutation le 2027-01-01 : sans le verrou consultatif de SwipeService ou sans le verrou de ligne de
 * ConversationController::store, le scénario correspondant échoue.
 */
const CONCURRENCY_ROUNDS = 12;

function concurrencyEnv(string $key, string $default): string
{
    $value = $_ENV[$key] ?? getenv($key);

    return is_string($value) && $value !== '' ? $value : $default;
}

function concurrencyDatabaseName(): string
{
    return concurrencyEnv('DB_DATABASE', 'app_test').'_concurrence';
}

function concurrencyAdmin(): PDO
{
    return new PDO(
        sprintf('pgsql:host=%s;port=%s;dbname=postgres', concurrencyEnv('DB_HOST', '127.0.0.1'), concurrencyEnv('DB_PORT', '5432')),
        concurrencyEnv('DB_USERNAME', 'postgres'),
        concurrencyEnv('DB_PASSWORD', 'postgres'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
}

/** Crée la base de ces essais une seule fois par exécution (les migrations sont rejouées sur la connexion du test en cours). */
function concurrencyPrepare(): void
{
    static $created = false;

    $name = concurrencyDatabaseName();
    $fresh = ! $created;
    if ($fresh) {
        $admin = concurrencyAdmin();
        $admin->exec("drop database if exists \"$name\" with (force)");
        $admin->exec("create database \"$name\"");
        $created = true;
    }

    config(['database.connections.pgsql.database' => $name]);
    DB::purge('pgsql');

    if ($fresh) {
        Artisan::call('migrate', ['--force' => true]);
        // Élargit la fenêtre de course : une pause de 150 ms juste après l'insertion d'un swipe ou d'une conversation, dans la
        // transaction. Sans elle, deux processus qui partent au même signal se chevauchent trop peu pour qu'un verrou manquant se
        // voie (essai par mutation du 2027-01-01 : avec le verrou retiré, le test passait). Uniquement dans cette base d'essai.
        DB::unprepared(<<<'SQL'
            create function concurrency_pause() returns trigger language plpgsql as $$ begin perform pg_sleep(0.15); return null; end $$;
            create trigger concurrency_pause_swipes after insert on swipes for each row execute function concurrency_pause();
            create trigger concurrency_pause_conversations after insert on conversations for each row execute function concurrency_pause();
            SQL);
    }
}

afterAll(function () {
    concurrencyAdmin()->exec('drop database if exists "'.concurrencyDatabaseName().'" with (force)');
});

/** @return array{0: User, 1: string} */
function concurrencyMember(): array
{
    $u = User::factory()->create(['birthdate' => '1993-05-06']);
    DB::table('profiles')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'display_name' => 'C'.substr($u->id, 0, 5), 'gender' => 'woman',
        'origin_country' => 'CM', 'residence_country' => 'FR', 'intent' => 'flirt', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('notification_prefs')->insert(['user_id' => $u->id, 'created_at' => now(), 'updated_at' => now()]);

    return [$u, $u->createToken('t')->plainTextToken];
}

function concurrencyCredits(User $user, int $count): void
{
    DB::table('credit_ledger')->insert(['id' => (string) Str::uuid(), 'user_id' => $user->id, 'credit_type' => 'conversation', 'delta' => $count,
        'reason' => 'purchase', 'idempotency_key' => 'grant-'.$user->id, 'created_at' => now()]);
}

function concurrencyBalance(User $user): int
{
    return (int) DB::table('credit_balances')->where('user_id', $user->id)->where('credit_type', 'conversation')->value('balance');
}

/** @return array{0: string, 1: string} */
function concurrencyPair(User $a, User $b): array
{
    $pair = [$a->id, $b->id];
    sort($pair, SORT_STRING);

    return $pair;
}

/** @return array<string, mixed> */
function concurrencySwipe(string $token, User $target, string $action = 'like'): array
{
    return ['method' => 'POST', 'uri' => '/api/v1/swipes', 'token' => $token, 'body' => ['target_id' => $target->id, 'action' => $action]];
}

/** @return array<string, mixed> */
function concurrencyOpen(string $token, User $target): array
{
    return ['method' => 'POST', 'uri' => '/api/v1/conversations', 'token' => $token, 'body' => ['target_id' => $target->id]];
}

/**
 * @param  list<array<string, mixed>>  $jobs
 * @return list<array{status: int, body: mixed, retry_after: string|null, match_events: int, ms: float}>
 */
function concurrencyRun(array $jobs): array
{
    return ConcurrentRequests::run($jobs, ['DB_DATABASE' => concurrencyDatabaseName(), 'BROADCAST_CONNECTION' => 'null', 'APP_ENV' => 'testing']);
}

/** Réponses des deux requêtes d'un tour, pour le message d'échec (l'erreur du serveur y figure si APP_DEBUG est vrai). */
function concurrencyTrace(array $results, int $round): string
{
    return json_encode(array_slice($results, 2 * $round, 2), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

beforeEach(function () {
    concurrencyPrepare();
});

it('deux likes réciproques simultanés créent exactement un match et une conversation', function () {
    $pairs = [];
    $jobs = [];
    for ($i = 0; $i < CONCURRENCY_ROUNDS; $i++) {
        [$a, $ta] = concurrencyMember();
        [$b, $tb] = concurrencyMember();
        $pairs[] = [$a, $b];
        $jobs[] = concurrencySwipe($ta, $b);
        $jobs[] = concurrencySwipe($tb, $a);
    }

    $results = concurrencyRun($jobs);

    foreach ($pairs as $i => [$a, $b]) {
        $first = $results[2 * $i];
        $second = $results[2 * $i + 1];
        [$userA, $userB] = concurrencyPair($a, $b);

        $this->assertSame([201, 201], [$first['status'], $second['status']], "tour $i : statuts ".concurrencyTrace($results, $i));
        // Le premier à valider ne voit pas encore l'autre like ; le second le voit : exactement un des deux annonce le match.
        $this->assertSame(1, count(array_filter([$first, $second], fn ($r) => $r['body']['matched'] === true)), "tour $i : un seul des deux annonce le match");
        $this->assertSame(1, $first['match_events'] + $second['match_events'], "tour $i : le signal de match part une seule fois");
        $this->assertSame(2, DB::table('swipes')->whereIn('swiper_id', [$a->id, $b->id])->whereIn('target_id', [$a->id, $b->id])->count(), "tour $i : deux swipes");
        $this->assertSame(1, DB::table('matches')->where('user_a', $userA)->where('user_b', $userB)->where('status', 'active')->count(), "tour $i : un match");
        $this->assertSame(1, DB::table('conversations')->where('user_a', $userA)->where('user_b', $userB)->count(), "tour $i : une conversation");

        $match = DB::table('matches')->where('user_a', $userA)->where('user_b', $userB)->first();
        $conversation = DB::table('conversations')->where('user_a', $userA)->where('user_b', $userB)->first();
        $this->assertSame($match->id, $conversation->match_id, "tour $i : la conversation pointe sur le match");
        $winner = $first['body']['matched'] === true ? $first : $second;
        $this->assertSame([$match->id, $conversation->id], [$winner['body']['match_id'], $winner['body']['conversation_id']], "tour $i : la réponse donne le bon match");
    }
});

it('le même like envoyé deux fois en parallèle n’est enregistré et compté qu’une fois', function () {
    $members = [];
    $jobs = [];
    for ($i = 0; $i < CONCURRENCY_ROUNDS; $i++) {
        [$a, $ta] = concurrencyMember();
        [$b] = concurrencyMember();
        $members[] = [$a, $b];
        $jobs[] = concurrencySwipe($ta, $b);
        $jobs[] = concurrencySwipe($ta, $b);
    }

    $results = concurrencyRun($jobs);

    foreach ($members as $i => [$a, $b]) {
        $statuses = [$results[2 * $i]['status'], $results[2 * $i + 1]['status']];
        sort($statuses);

        $this->assertSame([200, 201], $statuses, "tour $i : un enregistrement, un rejeu ".concurrencyTrace($results, $i));
        $this->assertSame(1, DB::table('swipes')->where('swiper_id', $a->id)->where('target_id', $b->id)->count(), "tour $i : un seul swipe");
        // Le quota est réservé avant l'enregistrement puis rendu pour le rejeu : une seule unité consommée.
        $this->assertSame(1, (int) DB::table('daily_counters')->where(['user_id' => $a->id, 'kind' => 'likes'])->value('count'), "tour $i : une seule unité de quota");
    }
});

it('deux personnes qui s’ouvrent une conversation au même instant n’en créent qu’une et ne dépensent qu’un crédit', function () {
    $pairs = [];
    $jobs = [];
    for ($i = 0; $i < CONCURRENCY_ROUNDS; $i++) {
        [$a, $ta] = concurrencyMember();
        [$b, $tb] = concurrencyMember();
        concurrencyCredits($a, 1);
        concurrencyCredits($b, 1);
        $pairs[] = [$a, $b];
        $jobs[] = concurrencyOpen($ta, $b);
        $jobs[] = concurrencyOpen($tb, $a);
    }

    $results = concurrencyRun($jobs);

    foreach ($pairs as $i => [$a, $b]) {
        [$userA, $userB] = concurrencyPair($a, $b);
        $statuses = [$results[2 * $i]['status'], $results[2 * $i + 1]['status']];
        sort($statuses);

        $this->assertSame([200, 201], $statuses, "tour $i : une création, une reprise (jamais d'erreur) ".concurrencyTrace($results, $i));
        $this->assertSame(1, DB::table('conversations')->where('user_a', $userA)->where('user_b', $userB)->count(), "tour $i : une conversation");
        $this->assertSame(-1, (int) DB::table('credit_ledger')->whereIn('user_id', [$a->id, $b->id])->where('reason', 'spend_conversation')->sum('delta'), "tour $i : un seul crédit dépensé");
        $this->assertSame(1, concurrencyBalance($a) + concurrencyBalance($b), "tour $i : un crédit restant sur les deux comptes");
    }
});

it('un seul crédit ne peut pas ouvrir deux conversations en parallèle', function () {
    $cases = [];
    $jobs = [];
    for ($i = 0; $i < CONCURRENCY_ROUNDS; $i++) {
        [$a, $ta] = concurrencyMember();
        [$b] = concurrencyMember();
        [$c] = concurrencyMember();
        concurrencyCredits($a, 1);
        $cases[] = [$a, $b, $c];
        $jobs[] = concurrencyOpen($ta, $b);
        $jobs[] = concurrencyOpen($ta, $c);
    }

    $results = concurrencyRun($jobs);

    foreach ($cases as $i => [$a]) {
        $statuses = [$results[2 * $i]['status'], $results[2 * $i + 1]['status']];
        sort($statuses);

        $this->assertSame([201, 402], $statuses, "tour $i : une ouverture, un refus faute de crédit ".concurrencyTrace($results, $i));
        $this->assertSame(1, DB::table('conversations')->where('initiated_by', $a->id)->count(), "tour $i : une conversation");
        $this->assertSame(0, concurrencyBalance($a), "tour $i : solde à zéro, jamais négatif");
    }
});

it('le plafond de nouvelles conversations par jour tient sous des ouvertures parallèles', function () {
    [$a, $ta] = concurrencyMember();
    concurrencyCredits($a, 6);
    // Huit ouvertures déjà comptées aujourd'hui sur dix permises : sur six demandes simultanées, deux passent.
    DB::table('daily_counters')->insert(['user_id' => $a->id, 'day' => now()->toDateString(), 'kind' => 'new_conversations', 'count' => 8]);
    $jobs = [];
    for ($i = 0; $i < 6; $i++) {
        [$target] = concurrencyMember();
        $jobs[] = concurrencyOpen($ta, $target);
    }

    $results = concurrencyRun($jobs);

    $statuses = array_column($results, 'status');
    sort($statuses);
    expect($statuses)->toBe([201, 201, 429, 429, 429, 429])
        ->and(DB::table('conversations')->where('initiated_by', $a->id)->count())->toBe(2)
        ->and((int) DB::table('daily_counters')->where(['user_id' => $a->id, 'kind' => 'new_conversations'])->value('count'))->toBe(10)
        ->and(concurrencyBalance($a))->toBe(4);
});
