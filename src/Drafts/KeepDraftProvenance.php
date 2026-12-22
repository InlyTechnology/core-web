<?php

namespace Inly\CoreWeb\Drafts;

use Statamic\Events\RevisionSaving;
use Statamic\Facades\Revision;
use Statamic\Facades\User;
use Statamic\Revisions\Revision as SavedRevision;

/**
 * A working copy a source drafted stays marked as one when an editor saves it
 * in the CP: the CP builds every save's working copy afresh, without the
 * draft's provenance or message, so both are carried over from the copy it
 * replaces, marked as edited when someone else saves it. A restored revision
 * brings its own provenance and user, whoever restored it, so it is marked by
 * who is signed in. Publishing or discarding the copy ends it.
 */
class KeepDraftProvenance
{
    public function handle(RevisionSaving $event): void
    {
        $revision = $event->revision;

        if ($revision->action() !== 'working') {
            return;
        }

        if ($own = DraftProvenance::of($revision)) {
            if (self::savedForAnother($revision)) {
                DraftProvenance::stamp($revision, [...$own, DraftProvenance::EDITED => '1']);
            }

            return;
        }

        $previous = Revision::findWorkingCopyByKey($revision->key());
        $provenance = DraftProvenance::of($previous);

        if ($provenance === null) {
            return;
        }

        if (DraftProvenance::savedBy($revision) !== DraftProvenance::savedBy($previous)) {
            $provenance[DraftProvenance::EDITED] = '1';
        }

        DraftProvenance::stamp($revision, $provenance);

        if (blank($revision->message())) {
            $revision->message($previous->message());
        }
    }

    private static function savedForAnother(SavedRevision $revision): bool
    {
        $current = User::current();

        return $current !== null && (string) $current->id() !== DraftProvenance::savedBy($revision);
    }
}
