<?php

namespace App\Services;

use App\Exceptions\ContentNotAllowed;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Filtre de texte fr / en (FR-I-10) : refuse les insultes, propos haineux et menaces ({@see self::assertAllowed()}) et note, sans
 * bloquer, l'âge de mineur évoqué, la sollicitation sexuelle tarifée, les coordonnées hors application et les liens externes
 * ({@see self::note()}). Les listes sont dans config/text_filter.php. La détection des demandes d'argent reste dans MessageSafety.
 *
 * Contournements gérés : majuscules, accents, lettres répétées, lettres séparées (« c.o.n.n.a.r.d »), chiffres et symboles à
 * la place des lettres (« sal0pe », « conn@rd »). Les mots ne sont reconnus qu'entiers. Jamais de texte dans les notes.
 */
class TextFilter
{
    /** @var array<string, string> expressions compilées, par empreinte de la liste */
    private static array $compiled = [];

    public function isBlocked(string $text): bool
    {
        $joined = $this->joinSpacedLetters($this->plain($text));
        $pattern = $this->blockedPattern();

        return preg_match($pattern, $joined) === 1
            || preg_match($pattern, strtr($joined, ['0' => 'o', '1' => 'i', '3' => 'e', '4' => 'a', '5' => 's', '7' => 't', '@' => 'a', '$' => 's'])) === 1;
    }

    /** @return list<string> signaux détectés, dans l'ordre de config/text_filter.php */
    public function signals(string $text): array
    {
        $plain = $this->plain($text);
        $found = [];
        foreach ((array) config('text_filter.signals') as $name => $signal) {
            foreach ($signal['patterns'] as $pattern) {
                if (preg_match($pattern, $plain) === 1) {
                    $found[] = (string) $name;

                    break;
                }
            }
        }

        return $found;
    }

    /**
     * @param  array<string, mixed>  $fields  champ => texte ; un champ absent ou vide est ignoré
     *
     * @throws ContentNotAllowed au premier texte refusé
     */
    public function assertAllowed(array $fields): void
    {
        foreach ($fields as $field => $text) {
            if (is_string($text) && $text !== '' && $this->isBlocked($text)) {
                throw new ContentNotAllowed($field);
            }
        }
    }

    /**
     * Note les signaux d'un texte dans la fiche du membre : au plus une note par signal et par jour, sans le texte (seulement la
     * surface : message, bio ou nom).
     */
    public function note(string $userId, string $text, string $surface): void
    {
        foreach ($this->signals($text) as $signal) {
            $weight = (int) config("text_filter.signals.$signal.weight");
            $already = DB::table('risk_events')->where('user_id', $userId)->where('signal', $signal)->where('created_at', '>=', now()->startOfDay())->exists();
            if ($already) {
                continue;
            }
            DB::table('risk_events')->insert([
                'id' => (string) Str::uuid(), 'user_id' => $userId, 'signal' => $signal, 'weight' => $weight,
                'details' => json_encode(['surface' => $surface]), 'created_at' => now(),
            ]);
            DB::table('users')->where('id', $userId)->update(['risk_score' => DB::raw('least(100, risk_score + '.$weight.')')]);
        }
    }

    /** Minuscules, sans accent ni caractère invisible ; apostrophes typographiques ramenées à « ' ». */
    private function plain(string $text): string
    {
        return Str::lower(Str::ascii(preg_replace('/\p{Cf}/u', '', $text) ?? $text));
    }

    /** « c.o.n.n.a.r.d » et « s a l o p e » deviennent un seul mot (au moins quatre caractères isolés). */
    private function joinSpacedLetters(string $text): string
    {
        return preg_replace_callback(
            '/(?<![a-z0-9])(?:[a-z0-9][\s.\-_*]){3,}[a-z0-9](?![a-z0-9])/',
            fn (array $m): string => preg_replace('/[\s.\-_*]/', '', $m[0]) ?? $m[0],
            $text,
        ) ?? $text;
    }

    private function blockedPattern(): string
    {
        $terms = array_values(array_unique(array_merge(...array_values((array) config('text_filter.blocked')))));
        $key = md5(implode('|', $terms));

        return self::$compiled[$key] ??= '/(?<![a-z0-9])(?:'.implode('|', array_map($this->termPattern(...), $terms)).')(?![a-z0-9])/';
    }

    /** Une lettre peut être répétée, un espace vaut « un ou plusieurs », l'apostrophe est facultative, le pluriel accepté. */
    private function termPattern(string $term): string
    {
        $out = '';
        foreach (mb_str_split($term) as $char) {
            $out .= match (true) {
                $char === ' ' => '\s+',
                $char === "'" => "'?",
                ctype_alnum($char) => $char.'+',
                default => preg_quote($char, '/'),
            };
        }

        return $out.'(?:e?s)?';
    }
}
