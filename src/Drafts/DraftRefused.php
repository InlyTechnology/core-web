<?php

namespace Inly\CoreWeb\Drafts;

use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use RuntimeException;
use Statamic\Contracts\Auth\User;

/**
 * A draft the site will not write or publish, and why: a 409 (403 for a
 * person who may not write it) with a machine `error`, a sentence for the
 * person, and what it is about. The sentences are translations
 * (core-web::drafts), so a site words them for its own editors.
 */
class DraftRefused extends RuntimeException
{
    /** @param  array<string, mixed>  $details */
    public function __construct(public readonly string $error, string $message, public readonly array $details = [], public readonly int $status = 409)
    {
        parent::__construct($message);
    }

    public static function notPermitted(string $name): self
    {
        return new self('not_permitted', __('core-web::drafts.not_permitted', ['name' => $name]), status: 403);
    }

    public static function notPermittedToPublish(string $name): self
    {
        return new self('not_permitted', __('core-web::drafts.not_permitted_to_publish', ['name' => $name]), status: 403);
    }

    public static function nothingToPublish(): self
    {
        return new self('nothing_to_publish', __('core-web::drafts.nothing_to_publish'));
    }

    public static function imageRequired(string $field): self
    {
        return new self('image_required', __('core-web::drafts.image_required', ['field' => $field]), ['fields' => [$field]]);
    }

    public static function notSaved(): self
    {
        return new self('not_saved', __('core-web::drafts.not_saved'), status: 500);
    }

    /**
     * @param  bool  $workingCopy  a published entry's working copy, or else an unpublished entry's last save
     * @param  ?string  $leftBy  whose push left it, when content:push --take-over may take it over
     */
    public static function heldBy(?User $user, ?CarbonInterface $since, bool $workingCopy, ?string $leftBy = null): self
    {
        $replace = [
            'who' => $user === null ? '' : self::who($user),
            'by' => (string) $leftBy,
            'when' => $since === null ? __('core-web::drafts.earlier') : $since->copy()->utc()->toIso8601String().' ('.$since->diffForHumans().')',
        ];

        $sentence = match (true) {
            $leftBy !== null => 'held_left_push',
            $user === null => 'held_left',
            $workingCopy => 'held_working_copy',
            default => 'held_draft_entry',
        };

        return new self('held', __("core-web::drafts.{$sentence}", $replace), [
            'held_by' => DraftPerson::of($user),
            'since' => $since?->copy()->utc()->toIso8601String(),
        ]);
    }

    /** @param  ?string  $leftBy  whose push left it, when content:push --take-over may replace it */
    public static function proposalHeld(?User $user, CarbonInterface $since, ?string $leftBy = null): self
    {
        $sentence = match (true) {
            $leftBy !== null => 'held_left_push_proposal',
            $user === null => 'held_left_proposal',
            default => 'held_proposal',
        };

        return new self('held', __("core-web::drafts.{$sentence}", [
            'who' => $user === null ? '' : self::who($user),
            'by' => (string) $leftBy,
            'when' => $since->copy()->utc()->toIso8601String(),
        ]), [
            'held_by' => DraftPerson::of($user),
            'since' => $since->copy()->utc()->toIso8601String(),
        ]);
    }

    private static function who(User $user): string
    {
        $name = $user->name() ?: $user->email();

        return trim("{$name} <{$user->email()}>");
    }

    /** @param  list<string>  $fields */
    public static function restate(array $fields): self
    {
        return new self('restate', __('core-web::drafts.restate', ['fields' => implode(', ', $fields)]), ['fields' => $fields]);
    }

    public static function baseChanged(string $current): self
    {
        return new self('base_changed', __('core-web::drafts.base_changed'), ['content_hash' => $current]);
    }

    public static function notFound(): self
    {
        return new self('not_found', __('core-web::drafts.no_draft'), status: 404);
    }

    public static function revisionsOff(): self
    {
        return new self('revisions_off', __('core-web::drafts.revisions_off'));
    }

    public function render(): JsonResponse
    {
        return response()->json(['error' => $this->error, 'message' => $this->getMessage(), ...$this->details], $this->status);
    }
}
