<?php

namespace App\Services\Admin;

use App\Models\StaffUser;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Attribution des médias à modérer : « Prendre », « Libérer », reprise par l'administrateur, comme pour les signalements
 * (ReportAssignment, même durée de verrou `admin.assignment_ttl_minutes`). Un média pris par une personne ne peut être approuvé ou
 * refusé que par elle (MediaModeration) tant que le verrou n'a pas expiré ; l'aperçu, lui, reste ouvert à tous. Chaque changement est tracé.
 */
class MediaAssignment extends AdminService
{
    /** Verrou en vigueur : le média est pris par une autre personne que $staffId, et le verrou n'a pas expiré. */
    public static function lockedByOther(object $media, string $staffId): bool
    {
        return $media->assigned_to !== null && $media->assigned_to !== $staffId && $media->assigned_at !== null
            && CarbonImmutable::parse($media->assigned_at)->addMinutes(ReportAssignment::ttlMinutes())->isFuture();
    }

    /**
     * Prend un média en attente (ou renouvelle son propre verrou). Pris par une autre personne : refusé tant que son verrou n'a pas
     * expiré, sauf reprise (`$force`, réservée à l'administrateur).
     */
    public function claim(StaffUser $actor, string $mediaId, bool $force = false): void
    {
        if ($force) {
            Permissions::authorize($actor, Permissions::USERS_MANAGE);
        }

        $this->audited($actor, Permissions::MEDIA_MODERATE, $force ? 'media.takeover' : 'media.claim', 'media', $mediaId, function () use ($actor, $mediaId, $force) {
            $media = $this->pending($mediaId);
            if (! $force && self::lockedByOther($media, $actor->id)) {
                $holder = DB::table('staff_users')->where('id', $media->assigned_to)->value('email');
                throw new DomainException('Ce média est pris en charge par '.($holder ?? 'un autre membre du personnel').'.');
            }

            DB::table('media')->where('id', $mediaId)->update(['assigned_to' => $actor->id, 'assigned_at' => now(), 'updated_at' => now()]);

            return new Change(null, ['assigned_to' => $media->assigned_to], ['assigned_to' => $actor->id]);
        });
    }

    /** Libère un média : la personne qui l'a pris ou l'administrateur. */
    public function release(StaffUser $actor, string $mediaId): void
    {
        $this->audited($actor, Permissions::MEDIA_MODERATE, 'media.release', 'media', $mediaId, function () use ($actor, $mediaId) {
            $media = $this->pending($mediaId);
            if ($media->assigned_to === null) {
                throw new DomainException("Ce média n'est pas pris en charge.");
            }
            if ($media->assigned_to !== $actor->id && ! Permissions::can($actor, Permissions::USERS_MANAGE)) {
                throw new DomainException("Seule la personne qui l'a pris ou un administrateur peut le libérer.");
            }

            DB::table('media')->where('id', $mediaId)->update(['assigned_to' => null, 'assigned_at' => null, 'updated_at' => now()]);

            return new Change(null, ['assigned_to' => $media->assigned_to], ['assigned_to' => null]);
        });
    }

    /** Média verrouillé en base, encore à modérer. Les selfies de vérification ont leur propre file et ne s'attribuent pas ici. */
    private function pending(string $mediaId): object
    {
        $media = DB::table('media')->where('id', $mediaId)->lockForUpdate()->first();
        if ($media === null || $media->status !== 'processing') {
            throw new DomainException("Ce média n'est plus en attente de modération.");
        }
        if ($media->kind === 'verification_selfie') {
            throw new DomainException('Les selfies de vérification se traitent dans la file Vérifications.');
        }

        return $media;
    }
}
