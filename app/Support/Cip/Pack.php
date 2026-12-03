<?php

namespace App\Support\Cip;

use App\Models\CipApplication;
use App\Models\CipDocumentRequirement;
use App\Models\CipPerson;

/**
 * Which post-approval document pack a file is collecting, and which packs
 * have already been opened.
 *
 * COR slots appear when the file enters post-approval. NIC slots wait until
 * the COR received date has been recorded (brief section 7). Passport slots wait
 * until the NIC received date (brief section 9). A later pack must not be judged
 * as part of the earlier one: leftover NIC blanks would otherwise block
 * Apply for COR, leftover passport blanks would block Apply for NIC, and a
 * confirmed COR tree must not freeze NIC or passport uploads.
 */
class Pack
{
    public const COR = 'COR';

    public const NIC = 'NIC';

    public const PASSPORT = 'Passport';

    /**
     * Packs whose slots should be on the checklist right now.
     *
     * @return list<string>
     */
    public static function open(?CipApplication $application): array
    {
        if ($application === null || ($application->phase ?? Phase::PRE_APPROVAL) !== Phase::POST_APPROVAL) {
            return [];
        }

        $open = [self::COR];

        if (self::hasReachedNic($application)) {
            $open[] = self::NIC;
        }

        if (self::hasReachedPassport($application)) {
            $open[] = self::PASSPORT;
        }

        return $open;
    }

    /**
     * Packs on one person's checklist.
     *
     * The file's own, and the passport pack as well for a person whose NIC
     * was recorded as received on their own: passports are applied for per
     * person, and somebody whose NIC is in should not wait on the rest of
     * the family for the slots to file their passport papers in. The file's
     * own judgement is untouched, {@see current()} still reads the pack the
     * application is collecting, so one person's early passport slots can
     * neither hold nor hurry the family's NIC step.
     *
     * @return list<string>
     */
    public static function openFor(?CipApplication $application, ?CipPerson $person): array
    {
        $open = self::open($application);

        // A dependant's packs follow their own steps, not the main applicant's
        // file: NIC on their own COR received, passport on their own NIC
        // received (or their passport started straight from the COR).
        if ($open !== [] && $person !== null && PersonStatus::isIndependent($person)) {
            return array_values(array_filter([
                self::COR,
                PersonStatus::hasOwnCor($person) ? self::NIC : null,
                PersonStatus::hasOwnPassportStart($person) ? self::PASSPORT : null,
            ]));
        }

        if ($open === [] || $person === null || in_array(self::PASSPORT, $open, true)) {
            return $open;
        }

        if (! PersonStatus::hasOwnNic($person)) {
            return $open;
        }

        return array_values(array_unique([...$open, self::NIC, self::PASSPORT]));
    }

    /**
     * The packs still to come for one person: the complement of
     * {@see openFor()}, the way {@see upcoming()} is of {@see open()}.
     *
     * @return list<string>
     */
    public static function upcomingFor(?CipApplication $application, ?CipPerson $person): array
    {
        if ($application === null || ($application->phase ?? Phase::PRE_APPROVAL) !== Phase::POST_APPROVAL) {
            return [];
        }

        return array_values(array_diff(
            [self::NIC, self::PASSPORT],
            self::openFor($application, $person),
        ));
    }

    /**
     * Packs that will open later, so materialise does not withdraw their
     * carried-forward slots while the file is still on an earlier stage.
     *
     * @return list<string>
     */
    public static function upcoming(?CipApplication $application): array
    {
        if ($application === null || ($application->phase ?? Phase::PRE_APPROVAL) !== Phase::POST_APPROVAL) {
            return [];
        }

        $upcoming = [];

        if (! self::hasReachedNic($application)) {
            $upcoming[] = self::NIC;
        }

        if (! self::hasReachedPassport($application)) {
            $upcoming[] = self::PASSPORT;
        }

        return $upcoming;
    }

    /** The pack Review is judging for Updates Required / Apply for … */
    public static function current(?CipApplication $application): ?string
    {
        if ($application === null || ($application->phase ?? Phase::PRE_APPROVAL) !== Phase::POST_APPROVAL) {
            return null;
        }

        if (self::hasReachedPassport($application)) {
            return self::PASSPORT;
        }

        return self::hasReachedNic($application) ? self::NIC : self::COR;
    }

    public static function of(CipDocumentRequirement $row): ?string
    {
        $folder = trim((string) $row->folder);

        if (PassportRequirements::owns($row->key)
            && ! NicRequirements::owns($row->key)
            && ! CorRequirements::owns($row->key)) {
            return self::PASSPORT;
        }

        if (NicRequirements::owns($row->key) && ! CorRequirements::owns($row->key)) {
            return self::NIC;
        }

        if (CorRequirements::owns($row->key)) {
            return self::COR;
        }

        // Folder names only classify custom post-approval rows. A pre-approval
        // template an administrator filed under "Passport" is a named drawer,
        // not Stage 3.
        if ($row->at_post_approval) {
            if ($folder === PassportRequirements::FOLDER) {
                return self::PASSPORT;
            }

            if ($folder === NicRequirements::FOLDER) {
                return self::NIC;
            }

            if ($folder === CorRequirements::FOLDER) {
                return self::COR;
            }

            return self::COR;
        }

        if ($row->carry_forward) {
            return self::COR;
        }

        return null;
    }

    /**
     * NIC and Passport drawers stay writable after the COR package is
     * confirmed. COR drawers freeze.
     */
    public static function staysOpenAfterCorLock(?CipDocumentRequirement $row): bool
    {
        $pack = $row ? self::of($row) : null;

        return in_array($pack, [self::NIC, self::PASSPORT], true);
    }

    /**
     * @return list<string>
     */
    public static function keys(string $pack): array
    {
        return match ($pack) {
            self::PASSPORT => PassportRequirements::keys(),
            self::NIC => NicRequirements::keys(),
            default => CorRequirements::keys(),
        };
    }

    public static function folder(string $pack): string
    {
        return match ($pack) {
            self::PASSPORT => PassportRequirements::FOLDER,
            self::NIC => NicRequirements::FOLDER,
            default => CorRequirements::FOLDER,
        };
    }

    public static function hasReachedNic(CipApplication $application): bool
    {
        if ($application->cor_received_at !== null) {
            return true;
        }

        return in_array($application->status, [
            Status::COR_RECEIVED,
            Status::APPLY_FOR_NIC,
            Status::PENDING_NIC,
            Status::NIC_RECEIVED,
            Status::APPLY_FOR_PASSPORT,
            Status::PENDING_PASSPORT,
            Status::PASSPORT_RECEIVED,
            Status::PASSPORT_DELIVERED,
            Status::READY_FOR_DELIVERY,
            Status::CLOSED,
        ], true);
    }

    public static function hasReachedPassport(CipApplication $application): bool
    {
        if ($application->nic_received_at !== null) {
            return true;
        }

        return in_array($application->status, [
            Status::NIC_RECEIVED,
            Status::APPLY_FOR_PASSPORT,
            Status::PENDING_PASSPORT,
            Status::PASSPORT_RECEIVED,
            Status::PASSPORT_DELIVERED,
            Status::READY_FOR_DELIVERY,
            Status::CLOSED,
        ], true);
    }
}
