<?php

/**
 * Processus enfant des essais de concurrence réelle (voir ConcurrentRequests).
 *
 * Il démarre l'application, réchauffe sa connexion PostgreSQL, annonce qu'il est prêt (fichier `ready-N`), attend le fichier
 * `go`, joue UNE requête HTTP par le noyau de l'application, puis écrit son résultat (`result-N.json`). Il tourne hors de
 * PHPUnit : aucune transaction de test, chaque processus a sa propre connexion, donc les verrous et les index uniques se
 * comportent comme en production. Tout passe par des fichiers : sous Windows, les tubes de proc_open ne se lisent pas sans bloquer.
 */

use App\Events\MatchCreated;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

require __DIR__.'/../../vendor/autoload.php';

$dir = (string) getenv('CONCURRENCY_DIR');
$index = (int) getenv('CONCURRENCY_INDEX');
$job = json_decode((string) file_get_contents("$dir/job-$index.json"), true, 512, JSON_THROW_ON_ERROR);

$app = require __DIR__.'/../../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

$matchEvents = 0;
Event::listen(MatchCreated::class, function () use (&$matchEvents): void {
    $matchEvents++;
});

// Réchauffement : chargement des classes, des routes et d'une connexion, pour que la vraie requête soit courte et que les
// processus se chevauchent vraiment une fois libérés.
$kernel->handle(Request::create('/api/v1/health', 'GET'));
DB::select('select 1');
$app['auth']->forgetGuards();

file_put_contents("$dir/ready-$index", '1');
$deadline = microtime(true) + 90;
while (! file_exists("$dir/go")) {
    if (microtime(true) > $deadline) {
        fwrite(STDERR, "Signal de départ jamais reçu.\n");
        exit(2);
    }
    clearstatcache(true, "$dir/go");
    usleep(100);
}

$request = Request::create(
    $job['uri'],
    $job['method'],
    [],
    [],
    [],
    ['HTTP_AUTHORIZATION' => 'Bearer '.$job['token'], 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => '127.0.0.1'],
    json_encode($job['body'] ?? new stdClass)
);

$startedAt = microtime(true);
$response = $kernel->handle($request);

// Écriture puis renommage : le parent ne lit jamais un résultat à moitié écrit.
file_put_contents("$dir/result-$index.tmp", json_encode([
    'status' => $response->getStatusCode(),
    'body' => json_decode((string) $response->getContent(), true),
    'retry_after' => $response->headers->get('Retry-After'),
    'match_events' => $matchEvents,
    'ms' => round((microtime(true) - $startedAt) * 1000, 1),
]));
rename("$dir/result-$index.tmp", "$dir/result-$index.json");
