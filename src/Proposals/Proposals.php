<?php

namespace Inly\CoreWeb\Proposals;

use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inly\CoreWeb\Drafts\DraftAuthor;
use Inly\CoreWeb\Drafts\DraftPerson;
use Inly\CoreWeb\Drafts\DraftProvenance;
use Inly\CoreWeb\Drafts\DraftRefused;
use Inly\CoreWeb\Proposals\Targets\DataTarget;
use Inly\CoreWeb\Support\Fingerprint;
use InvalidArgumentException;
use Statamic\Contracts\Auth\User as UserContract;
use Statamic\Facades\User;

/**
 * Staged changes to content Statamic keeps no revisions of, the way a draft
 * is for an entry: a source proposes the target's whole new value against
 * the fingerprint of the value it read, and an editor applies or discards it
 * in the CP. One open proposal per target: its author's next one replaces
 * it, anyone else's is refused until it is decided. A proposal whose target
 * changed since is never applied over the change.
 */
class Proposals
{
    public function __construct(private ProposalStore $store) {}

    /** The fingerprint a proposal names as its base: of the target's value now. */
    public static function base(ProposalTarget $target): string
    {
        return Fingerprint::of($target->current());
    }

    /**
     * The target's open proposal when a new one replaces it: the author's
     * own, or with `$takeOver` one a push from their address left whose
     * account is gone. Anyone else's could hold changes the new value lacks.
     *
     * @throws DraftRefused when someone else holds an open proposal on it
     */
    private function assertNotHeld(DraftAuthor $author, ProposalTarget $target, bool $takeOver): ?Proposal
    {
        $open = $this->store->openFor($target->key());

        if ($open === null || $open->userId === (string) $author->user->id()) {
            return $open;
        }

        $holder = User::find($open->userId);
        $by = $open->provenance['by'] ?? '';
        $left = $holder === null && $open->userId !== '' && ($open->provenance['via'] ?? null) === DraftProvenance::CONTENT_PUSH
            && $by !== '' && strcasecmp($by, (string) $author->user->email()) === 0;

        if ($left && $takeOver) {
            return $open;
        }

        throw DraftRefused::proposalHeld($holder, $open->createdAt, $left ? $by : null);
    }

    /**
     * @param  array<mixed>  $value  the target's whole new value
     * @return array<string, mixed>
     *
     * @throws DraftRefused|ValidationException
     */
    public function propose(DraftAuthor $author, ProposalTarget $target, array $value, mixed $base, bool $dryRun = false, bool $takeOver = false): array
    {
        if (! $target->mayEdit($author->user)) {
            throw DraftRefused::notPermitted($author->name);
        }

        if (blank($base) || ! is_string($base)) {
            throw ValidationException::withMessages(['base' => __('core-web::drafts.base_required')]);
        }

        if (! hash_equals($current = self::base($target), $base)) {
            throw DraftRefused::baseChanged($current);
        }

        $value = $target->validate($value);

        if (Fingerprint::of($value) === $current) {
            throw new DraftRefused('unchanged', __('core-web::drafts.unchanged'));
        }

        $open = $this->assertNotHeld($author, $target, $takeOver);
        $tookOver = $open !== null && $open->userId !== (string) $author->user->id() ? ['took_over' => $open->provenance['by']] : [];

        $changed = $this->changes($target, $target->current(), $value);

        if ($dryRun) {
            return ['dry_run' => true, 'target' => $target->key(), 'changed' => $changed, ...$tookOver];
        }

        $proposal = new Proposal((string) Str::uuid(), $target->key(), $value, $current, (string) $author->user->id(), $author->provenance, $author->message, CarbonImmutable::instance(Carbon::now()));

        if ($open !== null) {
            $this->store->save($open->decide(Proposal::REPLACED, (string) $author->user->id()));
        }

        $this->store->save($proposal);

        return [...$this->describe($proposal), 'changed' => $changed, ...$tookOver];
    }

    /**
     * Applies an open proposal as the editor, when its target still holds the
     * value it was made from.
     *
     * @throws DraftRefused
     */
    public function apply(string $id, UserContract $user): Proposal
    {
        [$proposal, $target] = $this->decidable($id, $user);

        if (! hash_equals(self::base($target), $proposal->base)) {
            throw DraftRefused::baseChanged(self::base($target));
        }

        $replaced = $target->current();
        $target->apply($proposal->value, $user);
        $this->store->save($proposal->applied($replaced, self::base($target), (string) $user->id()));

        return $proposal;
    }

    /**
     * Puts back the value an applied proposal replaced, when the target still
     * holds what applying it left: content without revisions gets one step back.
     *
     * @throws DraftRefused
     */
    public function undo(string $id, UserContract $user): Proposal
    {
        $proposal = $this->store->find($id);
        $target = $proposal ? $this->target($proposal) : null;

        abort_if($proposal === null || $target === null, 404);

        if ($proposal->status !== Proposal::APPLIED || $proposal->replaced === null || $proposal->appliedAs === null) {
            throw new DraftRefused('not_undoable', __('core-web::drafts.not_undoable'));
        }

        if (! $target->mayEdit($user)) {
            throw DraftRefused::notPermitted((string) ($user->name() ?: $user->email()));
        }

        if (! hash_equals(self::base($target), $proposal->appliedAs)) {
            throw new DraftRefused('changed_since_applied', __('core-web::drafts.changed_since_applied'));
        }

        // The target's own stored value, not a source's input: validating it again would refuse what the CP itself saved.
        $target->apply($proposal->replaced, $user);
        $this->store->save($proposal->undone((string) $user->id()));

        return $proposal;
    }

    /** Whether undo() would put the replaced value back now (permission aside). */
    public function undoable(Proposal $proposal): bool
    {
        $target = $proposal->status === Proposal::APPLIED && $proposal->replaced !== null && $proposal->appliedAs !== null ? $this->target($proposal) : null;

        return $target !== null && hash_equals(self::base($target), $proposal->appliedAs);
    }

    /**
     * The applied proposals that can still be undone, newest first.
     *
     * @return list<Proposal>
     */
    public function undoableApplied(int $limit = 20): array
    {
        return collect($this->store->latestApplied())
            ->filter(fn (Proposal $proposal) => $this->undoable($proposal))
            ->take($limit)
            ->values()
            ->all();
    }

    /** @throws DraftRefused */
    public function discard(string $id, UserContract $user): Proposal
    {
        [$proposal] = $this->decidable($id, $user);

        $this->store->save($proposal->decide(Proposal::DISCARDED, (string) $user->id()));

        return $proposal;
    }

    public function find(string $id): ?Proposal
    {
        return $this->store->find($id);
    }

    /** @return list<Proposal> */
    public function open(): array
    {
        return $this->store->open();
    }

    /**
     * A proposal as a source reads it back.
     *
     * @return array<string, mixed>
     */
    public function describe(Proposal $proposal, ?bool $undoable = null): array
    {
        $target = $this->target($proposal);

        return [
            'id' => $proposal->id,
            'target' => $proposal->target,
            'label' => $target?->label(),
            'status' => $proposal->status,
            'stale' => $proposal->open() && $target !== null && ! hash_equals(self::base($target), $proposal->base),
            'by' => DraftPerson::of(User::find($proposal->userId)),
            'via' => $proposal->provenance['via'] ?? null,
            'message' => $proposal->message,
            'created_at' => $proposal->createdAt->utc()->toIso8601String(),
            'decided_by' => DraftPerson::of($proposal->decidedBy ? User::find($proposal->decidedBy) : null),
            'decided_at' => $proposal->decidedAt?->utc()->toIso8601String(),
            'undoable' => $undoable ?? $this->undoable($proposal),
            'undone_by' => DraftPerson::of($proposal->undoneBy ? User::find($proposal->undoneBy) : null),
            'undone_at' => $proposal->undoneAt?->utc()->toIso8601String(),
            'cp_url' => cp_route('core-web.proposals.show', $proposal->id),
        ];
    }

    /**
     * The lines a proposal changes, keyed by where each sits.
     *
     * @param  array<mixed>  $from
     * @param  array<mixed>  $to
     * @return array<string, array{from: ?string, to: ?string}>
     */
    public function changes(ProposalTarget $target, array $from, array $to): array
    {
        if ($target instanceof DataTarget) {
            return $target->changes($from, $to);
        }

        $a = $target->outline($from);
        $b = $target->outline($to);

        return collect(array_keys($a + $b))
            ->filter(fn (string $key) => ($a[$key] ?? null) !== ($b[$key] ?? null))
            ->mapWithKeys(fn (string $key) => [$key => ['from' => $a[$key] ?? null, 'to' => $b[$key] ?? null]])
            ->all();
    }

    public function target(Proposal $proposal): ?ProposalTarget
    {
        return self::resolve($proposal->target);
    }

    /** How many open proposals the user may apply, read without opening one: the CP nav shows it on every page. */
    public function openCountFor(UserContract $user): int
    {
        return collect($this->store->openTargets())
            ->filter(fn (string $key): bool => self::resolve($key)?->mayEdit($user) ?? false)
            ->count();
    }

    private static function resolve(string $key): ?ProposalTarget
    {
        try {
            return ProposalTargets::resolve($key);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * @return array{0: Proposal, 1: ProposalTarget}
     *
     * @throws DraftRefused
     */
    private function decidable(string $id, UserContract $user): array
    {
        $proposal = $this->store->find($id);
        $target = $proposal ? $this->target($proposal) : null;

        abort_if($proposal === null || $target === null, 404);

        if (! $proposal->open()) {
            throw new DraftRefused('decided', __('core-web::drafts.decided', ['status' => $proposal->status]));
        }

        if (! $target->mayEdit($user)) {
            throw DraftRefused::notPermitted((string) ($user->name() ?: $user->email()));
        }

        return [$proposal, $target];
    }
}
