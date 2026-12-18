<?php

namespace Inly\CoreWeb\Proposals;

use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inly\CoreWeb\Drafts\DraftRefused;
use Inly\CoreWeb\Proposals\Targets\DataTarget;
use Inly\CoreWeb\Proposals\Targets\TreeTarget;
use Statamic\Facades\User;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** The CP's Proposals: the open ones, each with what it changes, applied or discarded by an editor who may edit its target, and the applied ones that can still be undone. */
class ProposalsController
{
    /** The most proposals the list shows and one batch applies, so the page and the request stay small. */
    private const MAX_BATCH = 100;

    /** Up to this many proposals the list shows each one's changes unfolded. */
    private const OPEN_DIFFS = 20;

    public function index(Proposals $proposals): View
    {
        $user = User::current();
        $open = collect($proposals->open())
            ->filter(fn (Proposal $proposal) => $proposals->target($proposal)?->mayEdit($user))
            ->values();
        $rows = $open->take(self::MAX_BATCH)
            ->map(fn (Proposal $proposal): array => ['proposal' => $proposals->describe($proposal)] + $this->review($proposal, $proposals))
            ->all();

        $applied = collect($proposals->undoableApplied())
            ->filter(fn (Proposal $proposal) => $proposals->target($proposal)?->mayEdit($user))
            ->map(fn (Proposal $proposal) => $proposals->describe($proposal, undoable: true))
            ->values()
            ->all();

        return view('core-web::proposals.index', [
            'proposals' => $rows,
            'total' => $open->count(),
            'openDiffs' => count($rows) <= self::OPEN_DIFFS,
            'applied' => $applied,
            'title' => __('Proposals'),
        ]);
    }

    public function show(string $id, Proposals $proposals): View
    {
        $proposal = $proposals->find($id);
        $target = $proposal ? $proposals->target($proposal) : null;

        abort_if($proposal === null || $target === null || ! $target->mayEdit(User::current()), 404);

        return view('core-web::proposals.show', [
            'proposal' => $proposals->describe($proposal),
            ...$this->review($proposal, $proposals),
            'targetUrl' => $target->cpUrl(),
            'proposedAt' => $proposal->createdAt->setTimezone(config('app.timezone'))->format('Y-m-d H:i'),
            'title' => __('Proposal'),
        ]);
    }

    /**
     * What the proposal changes, as the diff partial shows it.
     *
     * @return array{changes: array<mixed>, groups: ?array<mixed>, tree: ?array<mixed>, before: bool}
     */
    private function review(Proposal $proposal, Proposals $proposals): array
    {
        $target = $proposals->target($proposal);
        $from = $proposal->open() ? $target->current() : ($proposal->replaced ?? []);

        return [
            'changes' => $target instanceof DataTarget || $target instanceof TreeTarget ? [] : $proposals->changes($target, $from, $proposal->value),
            'groups' => $target instanceof DataTarget ? $target->review($from, $proposal->value) : null,
            'tree' => $target instanceof TreeTarget ? $target->review($from, $proposal->value) : null,
            'before' => $proposal->open() || $proposal->replaced !== null,
        ];
    }

    public function apply(string $id, Proposals $proposals): RedirectResponse
    {
        try {
            $proposals->apply($id, User::current());
        } catch (DraftRefused $refused) {
            return back()->with('error', $refused->getMessage());
        }

        return redirect(cp_route('core-web.proposals.index'))->with('success', __('Proposal applied'));
    }

    /** Applies the proposals ticked on the list, or every one it showed; each is applied on its own, so one that is refused leaves the rest applied. */
    public function applyMany(Request $request, Proposals $proposals): RedirectResponse
    {
        $ids = $request->boolean('all') ? $request->input('listed', []) : $request->input('ids', []);
        $ids = array_slice(array_unique(array_filter((array) $ids, fn ($id) => is_string($id) && preg_match('/^[0-9a-f-]{36}$/', $id) === 1)), 0, self::MAX_BATCH);

        if ($ids === []) {
            return back()->with('error', __('Select the proposals to apply.'));
        }

        $applied = 0;
        $refused = [];

        foreach ($ids as $id) {
            $proposal = $proposals->find($id);
            $target = $proposal ? $proposals->target($proposal) : null;
            // Named only to an editor who may edit it, as its own page is.
            $label = $target?->mayEdit(User::current()) ? $target->label() : $id;

            try {
                abort_if($proposal === null, 404);
                $proposals->apply($id, User::current());
                $applied++;
            } catch (DraftRefused $refusal) {
                $refused[] = $label.': '.$refusal->getMessage();
            } catch (HttpException) {
                $refused[] = $label.': '.__('No longer exists.');
            }
        }

        $redirect = redirect(cp_route('core-web.proposals.index'));

        if ($applied > 0) {
            $redirect->with('success', trans_choice(':count proposal applied|:count proposals applied', $applied, ['count' => $applied]));
        }

        return $refused === [] ? $redirect : $redirect->with('error', __('Not applied: :list', ['list' => implode(' · ', $refused)]));
    }

    public function undo(string $id, Proposals $proposals): RedirectResponse
    {
        try {
            $proposals->undo($id, User::current());
        } catch (DraftRefused $refused) {
            return back()->with('error', $refused->getMessage());
        }

        return redirect(cp_route('core-web.proposals.index'))->with('success', __('Proposal undone'));
    }

    public function discard(string $id, Proposals $proposals): RedirectResponse
    {
        try {
            $proposals->discard($id, User::current());
        } catch (DraftRefused $refused) {
            return back()->with('error', $refused->getMessage());
        }

        return redirect(cp_route('core-web.proposals.index'))->with('success', __('Proposal discarded'));
    }
}
