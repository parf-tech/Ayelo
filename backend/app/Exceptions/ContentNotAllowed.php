<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Texte refusé par le filtre (App\Services\TextFilter) : rendu en 422 `content_not_allowed` avec le champ en cause
 * (bootstrap/app.php). Refus attendu, pas un incident : jamais rapporté.
 */
class ContentNotAllowed extends RuntimeException
{
    public function __construct(public readonly string $field)
    {
        parent::__construct("Texte refusé par le filtre ($field).");
    }
}
