<?php

namespace App\Support\Cip;

use App\Models\CipApplication;
use App\Models\CipDocument;
use App\Models\CipDocumentRequirement;
use App\Models\CipPerson;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The document checklist templates (section 12), and putting them onto people.
 *
 * A template is a sentence about a kind of person, "every dependent under 16
 * owes a birth certificate". A slot, one `cip_documents` row, is that sentence
 * about one person, plus the file that answered it once there is one.
 * Materialising is the step between the two, and the only thing that opens or
 * closes a slot from a template.
 *
 * **Templates move forward, never backward.** A checklist already being worked
 * on gains whatever the templates have added since; it never loses an answer.
 * Withdrawing a requirement today does not unfile the passport somebody
 * scanned last week, that slot keeps its file, its version history and its
 * permissions, and merely stops being demanded. Only an *empty* slot for a
 * requirement that no longer applies is taken away, because an empty slot is a
 * question, and a question nobody is asking any more is noise on a reviewer's
 * screen and a false red mark on the applicant's.
 *
 * That one rule covers two things that look different and are not: a template
 * being retired, and a person moving out of the bracket that asked for it —
 * a dependant has a birthday mid-application, or a date of birth is corrected,
 * and they are suddenly a `dependent_16_over`. Both mean "this person no
 * longer owes this", and both are settled the same way.
 *
 * **Only while the application is open.** Once a file has gone to the Unit,
 * what was filed is what was filed; see {@see self::isOpen()}.
 */
class Requirements
{
    /** @var Collection<int, CipDocumentRequirement>|null */
    private static ?Collection $active = null;

    /**
     * Catalogues already worked out, by everything one depends on.
     *
     * @var array<string, list<CipDocumentRequirement>>
     */
    private static array $catalogues = [];

    /** Drop the in-process catalogue. Template edits and tests must see the new rows. */
    public static function flush(): void
    {
        self::$active = null;
        self::$catalogues = [];
    }

    /**
     * Active templates, loaded once per process until {@see flush()}.
     *
     * @return Collection<int, CipDocumentRequirement>
     */
    private static function activeTemplates(): Collection
    {
        return self::$active ??= CipDocumentRequirement::query()->active()->get();
    }

    /**
     * The active templates for one applicant type, in the order they are
     * asked for, which is {@see CipDocumentRequirement::scopeActive()}'s
     * order, not a second opinion about it.
     *
     * @return Collection<int, CipDocumentRequirement>
     */
    public static function forType(string $applicantType): Collection
    {
        return self::forPhase($applicantType, Phase::PRE_APPROVAL);
    }

    /**
     * Active templates for one applicant type in a workflow lane.
     *
     * Pre-approval lists requirements flagged for that lane. Add-On lists
     * the Add-On tick, so a spouse paper can be asked on a family file and
     * not on an Add-On (or the other way around) without a second row.
     * Post-approval lists post-only requirements plus any pre-approval row
     * marked to carry forward without re-uploading the file. Once a file is
     * in post-approval, only packs that stage has reached are opened — COR
     * at Post-Approval (and at intake, where there is no file yet), NIC
     * after the COR received date, Passport after the NIC received date.
     *
     * @return Collection<int, CipDocumentRequirement>
     */
    public static function forPhase(
        string $applicantType,
        string $phase,
        ?CipApplication $application = null,
        ?CipPerson $person = null,
    ): Collection {
        $templates = self::catalogue($applicantType, $phase, $application, $person);

        if ($phase === Phase::POST_APPROVAL) {
            // No application yet is the intake wizard: Stage 1 COR only.
            // NIC slots wait until the COR received date is on the file.
            $open = $application ? Pack::openFor($application, $person) : [Pack::COR];
            $templates = $templates->filter(
                fn (CipDocumentRequirement $row) => in_array(Pack::of($row), $open, true),
            );
        }

        return $templates->values();
    }

    /**
     * Post-approval templates that must stay on the person, including packs
     * not yet opened, so a carried birth certificate is not withdrawn while
     * the file is still collecting COR.
     *
     * @return Collection<int, CipDocumentRequirement>
     */
    public static function retainPhase(
        string $applicantType,
        string $phase,
        ?CipApplication $application = null,
        ?CipPerson $person = null,
    ): Collection {
        $templates = self::catalogue($applicantType, $phase, $application, $person);

        if ($phase === Phase::POST_APPROVAL && $application) {
            $keep = array_merge(Pack::openFor($application, $person), Pack::upcomingFor($application, $person));
            $templates = $templates->filter(
                fn (CipDocumentRequirement $row) => in_array(Pack::of($row), $keep, true),
            );
        }

        return $templates->values();
    }

    /**
     * @return Collection<int, CipDocumentRequirement>
     */
    private static function catalogue(
        string $applicantType,
        string $phase,
        ?CipApplication $application = null,
        ?CipPerson $person = null,
    ): Collection {
        /*
         * Worked out once for each kind of asker, not once per person.
         *
         * The answer turns on four things: the applicant type, the lane,
         * whether the file is a real-estate one, and whether the person is a
         * woman. A table page asks it for every member of every family on it,
         * and filtering the whole catalogue afresh each time was the largest
         * single cost of drawing the applications table: a third of a
         * millisecond a person, several hundred people a page.
         */
        $withoutRealEstateOnly = $application && $application->investment_type !== InvestmentType::REAL_ESTATE;
        $withoutFemaleOnly = $person !== null && strcasecmp((string) $person->gender, 'Female') !== 0;
        $key = $applicantType.'|'.$phase.'|'.(int) $withoutRealEstateOnly.'|'.(int) $withoutFemaleOnly;

        if (! isset(self::$catalogues[$key])) {
            self::$catalogues[$key] = self::activeTemplates()
                ->where('applicant_type', $applicantType)
                ->filter(function (CipDocumentRequirement $row) use ($phase) {
                    if ($phase === Phase::POST_APPROVAL) {
                        return $row->at_post_approval
                            || ($row->at_pre_approval && $row->carry_forward);
                    }

                    if ($phase === Phase::ADD_ON) {
                        return (bool) $row->at_add_on;
                    }

                    return (bool) $row->at_pre_approval;
                })
                ->reject(fn (CipDocumentRequirement $row) => $withoutRealEstateOnly && $row->real_estate_only)
                ->reject(fn (CipDocumentRequirement $row) => $withoutFemaleOnly && $row->female_only)
                ->values()
                ->all();
        }

        // A collection of its own each time, so a caller that filters or
        // sorts what it is handed cannot reach the copy that is kept.
        return new Collection(self::$catalogues[$key]);
    }

    /**
     * Open every slot this person's applicant type calls for, and close the
     * ones it no longer does.
     *
     * Idempotent, and cheap enough to call on every read: a run with nothing
     * to change writes nothing at all. That matters more than it looks, a
     * document slot touches its application, and the offline sync cursor asks
     * "which applications have moved since?" of `cip_applications.updated_at`.
     * A materialise that re-saved unchanged rows would report every open
     * application as moved every time anybody opened one.
     *
     * A person with no templates for their type gets an empty checklist. That
     * is an answer, not a failure: the templates are administrator-maintained
     * and a type nobody has written requirements for yet simply owes nothing.
     *
     * @return Collection<int, CipDocument> the whole checklist, re-read
     */
    public static function materialise(CipPerson $person): Collection
    {
        self::settleChecklist($person);

        // Re-read rather than handing back what was just built: the row the
        // database holds carries the column defaults, a new slot's
        // `pending_upload` status among them, and the caller is entitled to
        // the checklist as it actually stands.
        return $person->documents()->get();
    }

    /**
     * Settle the person's checklist against the templates, and say nothing.
     *
     * The body of {@see self::materialise()} without its closing re-read, for
     * callers settling a whole family: opening an application settles every
     * member, and the list each one returns is discarded. On a file of six
     * that was six queries paid for nothing.
     */
    /**
     * @param  Collection<int, CipDocument>|null  $slots  the person's slots with
     *                                                    their files, when the caller has just read them for the whole family
     */
    public static function settleChecklist(CipPerson $person, ?Collection $slots = null): void
    {
        $person->loadMissing('application');

        if (! self::isOpen($person->application) && ! self::isOpenForDependant($person)) {
            return;
        }

        $phase = $person->application->phase ?? Phase::PRE_APPROVAL;
        $applicantType = ApplicantType::for($person);
        $templates = self::forPhase($applicantType, $phase, $person->application, $person);
        $keep = self::retainPhase($applicantType, $phase, $person->application, $person);

        // One transaction: a half-applied template change would leave a
        // checklist that is neither the old one nor the new one, and the next
        // reviewer to open it would have no way of telling.
        DB::transaction(function () use ($person, $templates, $keep, $slots) {
            /*
             * The person's slots are read ONCE and handed down.
             *
             * openSlot used to look its own row up, which is a query per
             * template, and materialising an application runs it for every
             * person on it, so a family of six against seven requirements was
             * forty-two round trips to settle a checklist that had not
             * changed. One read, keyed by the slug the template is keyed on.
             */
            /*
             * With each slot's file. Settling asks every filled slot whether
             * its file is still there ({@see CipDocument::isFilled()}), and
             * unloaded that is a query per document: opening one application
             * with a hundred papers on it was a hundred round trips to learn
             * that nothing had changed.
             */
            $existing = ($slots ?? $person->documents()->with('file')->get())->keyBy('type');

            foreach ($templates as $template) {
                self::openSlot($person, $template, $existing->get($template->key));
            }

            // Anything still pointing at a template outside that list is a
            // requirement this person has stopped owing. Slots with no
            // requirement_id are left alone, see {@see self::openSlot()}.
            // Read off the same rows: openSlot writes through the instances it
            // is handed, and a slot it has just opened is by construction on
            // the list, so there is nothing a second query could add.
            $kept = $keep->pluck('id')->map(fn ($id) => (int) $id)->all();

            $existing
                ->filter(fn (CipDocument $slot) => $slot->requirement_id !== null
                    && ! in_array((int) $slot->requirement_id, $kept, true))
                ->each(fn (CipDocument $slot) => self::withdraw($slot));
        });
    }

    /**
     * Settle every checklist on one application.
     *
     * The application is handed to each person rather than looked up again:
     * a dependant's bracket is decided against the application's created_at,
     * so a family of five would otherwise fetch the same row five times.
     */
    public static function materialiseApplication(CipApplication $application): void
    {
        $application->loadMissing('people');

        // A filed application is not settled at all, so it is not read either.
        if (! self::isOpen($application) || $application->people->isEmpty()) {
            return;
        }

        /*
         * The whole family's slots in one read, with their files in a second,
         * rather than two reads a person and one more for every filled slot.
         * This runs on every open of an application, and each of those was a
         * round trip.
         */
        $slots = CipDocument::query()
            ->whereIn('person_id', $application->people->pluck('id'))
            ->with('file')
            ->orderBy('id')
            ->get()
            ->groupBy('person_id');

        foreach ($application->people as $person) {
            $person->setRelation('application', $application);
            // Settle the checklist, but do not pay for the re-read:
            // materialise() hands back the whole list because most callers
            // want it, and this one throws it away once per person.
            self::settleChecklist($person, $slots->get($person->id) ?? (new CipDocument)->newCollection());
        }
    }

    /**
     * Withdraw a template.
     *
     * Both the flag and the soft delete: `active` is what a listing filters
     * on, and the row staying addressable is what lets a filled slot still say
     * what it was for. The template row itself is never hard-deleted, filled
     * slots hold a foreign key to it, and what was asked at the time is part
     * of the record of how the application was handled.
     *
     * The checklists are settled in the same transaction, so a requirement is
     * never withdrawn from the templates while still being demanded of people.
     */
    public static function retire(CipDocumentRequirement $requirement): CipDocumentRequirement
    {
        return DB::transaction(function () use ($requirement) {
            $requirement->forceFill(['active' => false])->save();
            $requirement->delete();

            self::settle($requirement);

            return $requirement;
        });
    }

    /**
     * Put a retired template back, and re-open the slots it had.
     *
     * There is nothing to undelete: the empty slots were removed outright, not
     * parked, so who owes this has to be worked out from the templates again.
     * That is the sweep below, and it deliberately runs the same call every
     * other path runs, bringing one requirement back also settles whatever
     * else the templates have changed in the meantime, which is what this
     * class promises everywhere else rather than a special case here.
     */
    public static function restore(CipDocumentRequirement $requirement): CipDocumentRequirement
    {
        return DB::transaction(function () use ($requirement) {
            $requirement->restore();
            $requirement->forceFill(['active' => true])->save();

            self::resettleOpenApplications();

            return $requirement;
        });
    }

    /**
     * This person's slot for one template, created if it is not there, and
     * brought into line with the template if it is.
     *
     * `status` is never written from here. It belongs to the review
     * conversation (section 12), not to the template: re-wording a label must not
     * throw a document in Update required back to Pending upload.
     */
    private static function openSlot(
        CipPerson $person,
        CipDocumentRequirement $template,
        ?CipDocument $slot = null,
    ): void {
        // Handed in by the caller, which read them all at once. Looked up here
        // only when somebody calls this with one template in hand.
        $slot ??= CipDocument::query()
            ->where('person_id', $person->id)
            ->where('type', $template->key)
            ->first();

        if (! $slot) {
            (new CipDocument)->forceFill([
                'application_id' => $person->application_id,
                'person_id' => $person->id,
                'type' => $template->key,
                'requirement_id' => $template->id,
                'label' => $template->label,
                'required' => (bool) $template->required,
            ])->save();

            return;
        }

        $changed = [];

        /*
         * The link is adopted whatever state the slot is in. An intake slot
         * ({@see DocumentSlots::open()}) predates this table and carries no
         * requirement_id at all, and finding it by the same slug the template
         * is keyed on is what lets the passport bio page somebody uploaded on
         * day one go on answering the same question.
         *
         * Cast on both sides before comparing: PDO hands bigint columns back
         * as strings on Postgres and as integers on SQLite, so a strict
         * comparison would find a difference on every run under Postgres and
         * re-save a row nothing had touched, the exact churn this method is
         * written to avoid.
         */
        if ((int) $slot->requirement_id !== (int) $template->id) {
            $changed['requirement_id'] = $template->id;
        }

        /*
         * The wording is not adopted so freely. {@see CipDocument::requirement()}
         * keeps `label` on the slot precisely so a requirement reworded in
         * March does not restate what was filed in January. So an answered
         * slot keeps the words it was answered under, and only one still
         * waiting is brought up to date, a question that is still being asked
         * ought to be asked in the words the firm uses now.
         */
        if (! $slot->isFilled()) {
            if ($slot->label !== $template->label) {
                $changed['label'] = $template->label;
            }

            if ((bool) $slot->required !== (bool) $template->required) {
                $changed['required'] = (bool) $template->required;
            }
        }

        if ($changed !== []) {
            $slot->forceFill($changed)->save();
        }
    }

    /**
     * A slot for something this person no longer owes.
     *
     * Filled, it stays. The file was uploaded in good faith, it is a real
     * document in the library with its own history and permissions, and a
     * checklist that deleted answers whenever the questions changed would lose
     * work nobody agreed to lose. It stops being required instead, which is
     * what takes it off {@see DocumentSlots::outstanding()} while leaving it
     * on the file.
     *
     * Empty, it goes, and goes properly, rather than into the soft-deleted
     * tail. `cip_documents` carries a plain unique index on (person_id, type)
     * that counts trashed rows, so a tombstone there would make the slot
     * impossible to re-open if the requirement ever came back.
     */
    private static function withdraw(CipDocument $slot): void
    {
        if (! $slot->isFilled()) {
            $slot->forceDelete();

            return;
        }

        if ($slot->required) {
            $slot->forceFill(['required' => false])->save();
        }
    }

    /**
     * Take a retired requirement off the checklists that still carry it.
     *
     * Chunked rather than loaded whole, this walks every checklist in the
     * module, and chunked by id specifically, because the walk deletes rows
     * and an offset-paged one would step straight over whatever moved up.
     */
    private static function settle(CipDocumentRequirement $requirement): void
    {
        CipDocument::query()
            ->where('requirement_id', $requirement->id)
            ->with('application')
            ->chunkById(200, function (Collection $slots) {
                foreach ($slots as $slot) {
                    if (self::isOpen($slot->application)) {
                        self::withdraw($slot);
                    }
                }
            });
    }

    /**
     * Re-materialise every application still open.
     *
     * Broad by nature and rare by design: templates are edited by an
     * administrator now and then, not by the caseload. Chunked so a module
     * holding thousands of live applications settles them a page at a time
     * instead of loading the lot into memory.
     */
    private static function resettleOpenApplications(): void
    {
        CipApplication::query()
            ->whereNull('locked_at')
            ->whereNotIn('status', Status::TERMINAL)
            ->with('people')
            ->chunkById(50, function (Collection $applications) {
                foreach ($applications as $application) {
                    self::materialiseApplication($application);
                }
            });
    }

    /**
     * A checklist changes only while its application can.
     *
     * Confirm submission freezes the original package, not the questions the
     * post-approval lane still has to ask. A locked file that has moved into
     * Post-Approval still opens COR slots; after the COR package is confirmed
     * it still opens NIC slots. Closed and denied files do not grow.
     */
    /**
     * A dependant's checklist in post-approval stays open on their own
     * status, whatever the main applicant's file has reached.
     */
    private static function isOpenForDependant(CipPerson $person): bool
    {
        $application = $person->application;

        if ($application === null || $application->phase !== Phase::POST_APPROVAL
            || $application->status === Status::DENIED || ! PersonStatus::isIndependent($person)) {
            return false;
        }

        return ! in_array(PersonStatus::current($person), [PersonStatus::CLOSED, PersonStatus::POST_DENIED, PersonStatus::PASSPORT_DELIVERED], true);
    }

    private static function isOpen(?CipApplication $application): bool
    {
        if ($application === null) {
            return false;
        }

        // A client profile has no application checklist.
        if ($application->isClientProfile()) {
            return false;
        }

        if ($application->phase === Phase::POST_APPROVAL) {
            return ! in_array($application->status, [Status::CLOSED, Status::PASSPORT_DELIVERED, Status::DENIED], true);
        }

        if ($application->isLocked()) {
            return false;
        }

        return ! Status::isTerminal($application->status);
    }
}
