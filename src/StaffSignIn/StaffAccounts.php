<?php

namespace Inly\CoreWeb\StaffSignIn;

use Illuminate\Database\Eloquent\Model;
use Inly\CoreWeb\CmsSignIn\CmsUsers;
use Statamic\Contracts\Auth\User as UserContract;
use Statamic\Facades\User;
use Statamic\Statamic;

/**
 * Which CP account an Inly person signs into. On Statamic Pro each gets an
 * account of their own, a super, stamped with their core-auth subject; on
 * Solo, which allows one account, everyone signs into the site's one
 * account, and only a site with none gets one made for them. An account
 * staff sign-in did not make is never changed, and on Pro never signed into.
 */
class StaffAccounts
{
    /** The core-auth subject (`staff:<id>`) of the person an account was made for. */
    public const MARKER = 'core_web_staff_sub';

    /** When it was last signed into, for the idle sweep. */
    public const SIGNED_IN_AT = 'core_web_staff_signed_in_at';

    /** The model of the CP guard's users, whose table holds the accounts when users live in the database. */
    public static function userModel(): ?Model
    {
        $guard = config('statamic.users.guards.cp', 'web');
        $class = config('auth.providers.'.config("auth.guards.{$guard}.provider").'.model');

        return is_string($class) && is_subclass_of($class, Model::class) ? new $class : null;
    }

    public static function isStaffAccount(UserContract $user): bool
    {
        return filled($user->get(self::MARKER));
    }

    /**
     * Null when the person may not be signed in here: on Pro, their address
     * belongs to an account staff sign-in did not make, or that another
     * person's sign-in made; on Solo, the site holds more than one account.
     *
     * @param  array{sub: string, email: string, name: string}  $person
     */
    public function accountFor(array $person): ?UserContract
    {
        return Statamic::pro() ? $this->ownAccount($person) : $this->soloAccount($person);
    }

    /** @param array{sub: string, email: string, name: string} $person */
    private function ownAccount(array $person): ?UserContract
    {
        $mine = User::all()->first(fn (UserContract $user): bool => (string) $user->get(self::MARKER) === $person['sub']);
        $sameAddress = app(CmsUsers::class)->withEmail($person['email'])
            ->reject(fn (UserContract $user): bool => $mine !== null && $user->id() === $mine->id());

        // Another account at the address is the client's, or another person's: never taken over.
        if ($sameAddress->isNotEmpty()) {
            return null;
        }

        $user = $mine ?? User::make();
        $user->email($person['email']);
        $user->set('name', $person['name'] !== '' ? $person['name'] : $person['email']);
        $user->set(self::MARKER, $person['sub']);
        $user->makeSuper();
        CmsUsers::clearPassword($user);

        return $this->touched($user);
    }

    /** @param array{sub: string, email: string, name: string} $person */
    private function soloAccount(array $person): ?UserContract
    {
        $users = User::all();

        if ($users->count() > 1) {
            return null;
        }

        $only = $users->first();

        if ($only === null) {
            $only = User::make()->email($person['email']);
            $only->set('name', $person['name'] !== '' ? $person['name'] : $person['email']);
            $only->set(self::MARKER, $person['sub']);
            $only->makeSuper();
            CmsUsers::clearPassword($only);
        }

        // The site's own account is signed into as it is; only one staff sign-in made is kept from the sweep.
        return self::isStaffAccount($only) ? $this->touched($only) : $only;
    }

    private function touched(UserContract $user): UserContract
    {
        $user->set(self::SIGNED_IN_AT, now()->getTimestamp());
        $user->save();

        return $user;
    }

    /**
     * Deletes the accounts staff sign-in made that nobody has signed into for
     * `idle_hours`. Returns how many it deleted.
     */
    public function prune(): int
    {
        $cutoff = now()->subHours(max(1, (int) config('core-web.staff_sign_in.idle_hours', 24)))->getTimestamp();
        $idle = User::all()->filter(fn (UserContract $user): bool => self::isStaffAccount($user)
            && (int) $user->get(self::SIGNED_IN_AT) < $cutoff);

        $idle->each(fn (UserContract $user) => $user->delete());

        return $idle->count();
    }
}
