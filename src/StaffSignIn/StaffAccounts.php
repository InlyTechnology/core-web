<?php

namespace Inly\CoreWeb\StaffSignIn;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Inly\CoreWeb\CmsSignIn\CmsUsers;
use Ramsey\Uuid\Uuid;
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

    /** The namespace account ids are made in. Never change it: every account made again would get another id and lose its drafts. */
    private const ID_NAMESPACE = 'ab0bb6c7-d80e-4cb6-9403-e5768a111927';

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

        $user = $mine ?? self::make($person['sub']);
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
            $only = self::make($person['sub'])->email($person['email']);
            $only->set('name', $person['name'] !== '' ? $person['name'] : $person['email']);
            $only->set(self::MARKER, $person['sub']);
            $only->makeSuper();
            CmsUsers::clearPassword($only);
        }

        // The site's own account is signed into as it is; only one staff sign-in made is kept from the sweep.
        return self::isStaffAccount($only) ? $this->touched($only) : $only;
    }

    /**
     * A new account with the id every account made for this subject gets, so
     * what the last one left behind (drafts, proposals) is still its person's.
     * On Solo too: an id shared by everyone would give a new person's account
     * the passkeys the last one registered, which the database keeps when an
     * account is deleted. A users table whose ids are no uuids gives the
     * account an id of its own.
     */
    private static function make(string $sub): UserContract
    {
        $user = User::make();
        $id = (string) Uuid::uuid5(self::ID_NAMESPACE, $sub);

        return self::takesUuids($user) && User::find($id) === null ? $user->id($id) : $user;
    }

    /** Whether the account's own id is a uuid, as in a user file; a model can also keep one in a second column. */
    private static function takesUuids(UserContract $user): bool
    {
        if (! method_exists($user, 'model')) {
            return true;
        }

        $model = $user->model();

        return in_array($model->getKeyName(), $model->uniqueIds(), true) && Str::isUuid($model->newUniqueId());
    }

    private function touched(UserContract $user): UserContract
    {
        $user->set(self::SIGNED_IN_AT, now()->getTimestamp());
        $user->save();

        return $user;
    }

    /**
     * When what a person signed in through staff sign-in was given must end:
     * `idle_hours` after they signed in, as their account does. Null for a
     * session and an account staff sign-in has nothing to do with. The
     * earliest of what is known: the staff session's sign-in (Solo's one
     * account and an impersonated user carry no mark of their own), the
     * account's, and that of the account behind an impersonation, since one
     * signed into with a passkey leaves no staff session.
     */
    public static function accessEnds(?UserContract $user, Session $session): ?CarbonImmutable
    {
        $signedIn = $session->get(StaffSignInController::SESSION_SIGNED_IN);
        $impersonator = (string) $session->get('statamic_impersonated_by');

        return collect([
            is_array($signedIn) ? self::endOf((int) ($signedIn['at'] ?? 0)) : null,
            self::accountEnds($user),
            $impersonator === '' ? null : self::accountEnds(User::find($impersonator)),
        ])->filter()->min();
    }

    /** Null for an account staff sign-in did not make. */
    private static function accountEnds(?UserContract $user): ?CarbonImmutable
    {
        return $user !== null && self::isStaffAccount($user) ? self::endOf((int) $user->get(self::SIGNED_IN_AT)) : null;
    }

    private static function endOf(int $signedInAt): CarbonImmutable
    {
        return CarbonImmutable::createFromTimestamp($signedInAt)->addHours(self::idleHours());
    }

    private static function idleHours(): int
    {
        return max(1, (int) config('core-web.staff_sign_in.idle_hours', 24));
    }

    /**
     * Deletes the accounts staff sign-in made that nobody has signed into for
     * `idle_hours`. Returns how many it deleted.
     */
    public function prune(): int
    {
        $cutoff = now()->subHours(self::idleHours())->getTimestamp();
        $idle = User::all()->filter(fn (UserContract $user): bool => self::isStaffAccount($user)
            && (int) $user->get(self::SIGNED_IN_AT) < $cutoff);

        $idle->each(fn (UserContract $user) => $user->delete());

        return $idle->count();
    }
}
