<?php

namespace Inly\CoreWeb\CmsSignIn;

use Illuminate\Auth\Events\Logout;
use Statamic\Contracts\Auth\User as UserContract;

/**
 * The Core person whose CP session this request ended, caught as Statamic logs
 * them out: RedirectCpLoginToCore runs ahead of the session and cannot read
 * them before, and they are gone after. See docs/cms-sign-in.md.
 */
class SignOutFromCore
{
    private ?string $coreUserId = null;

    public function remember(Logout $event): void
    {
        $id = $event->user instanceof UserContract ? (string) $event->user->get(CmsUsers::MARKER) : '';

        if ($id !== '') {
            $this->coreUserId = $id;
        }
    }

    public function coreUserId(): ?string
    {
        return $this->coreUserId;
    }
}
