<?php

namespace Inly\CoreWeb\Mail;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Statamic\Facades\User;

/** The CP's Utilities > Form debugging: the addresses whose form submissions are mailed back to them. */
class FormDebuggingController
{
    /** @return array<string, mixed> */
    public static function data(Request $request): array
    {
        return [
            'ready' => FormDebugging::ready(),
            'addresses' => FormDebugging::all(),
            'configured' => TestSenderEmail::configuredSenders(),
            'active' => TestSenderEmail::active(),
            'add' => cp_route('utilities.form-debugging.add'),
            'remove' => fn (int $id): string => cp_route('utilities.form-debugging.remove', ['id' => $id]),
        ];
    }

    public function add(Request $request): RedirectResponse
    {
        abort_unless(FormDebugging::ready(), 404);

        if (! FormDebugging::add((string) $request->input('address', ''), User::current()?->email())) {
            return back()->withErrors(['address' => __('Enter one plain email address, such as name@inly.se.')])->withInput();
        }

        return back()->with('success', __('Address added.'));
    }

    public function remove(int $id): RedirectResponse
    {
        abort_unless(FormDebugging::ready(), 404);
        FormDebugging::remove($id);

        return back()->with('success', __('Address removed.'));
    }
}
