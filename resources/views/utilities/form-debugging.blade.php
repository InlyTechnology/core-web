{{-- Statamic compiles a utility's HTML as a Vue template, so every stored value sits in v-pre elements. --}}
<ui-header title="{{ __('Form debugging') }}" icon="mail-check"></ui-header>

@if (! $active)
    <ui-panel>
        <ui-card>
            <ui-description>{{ __('This site sends form emails with a job of its own (statamic.forms.send_email_job), so the addresses below are not used.') }}</ui-description>
        </ui-card>
    </ui-panel>
@endif

@if (! $ready)
    <ui-panel>
        <ui-card>
            <ui-description>{{ __('Form debugging is not set up yet: run php artisan migrate.') }}</ui-description>
        </ui-card>
    </ui-panel>
@else

<ui-panel heading="{{ __('Addresses') }}">
    <ui-card>
        <ui-description class="mb-3">{{ __('A form submission whose email address is listed here is mailed to that address alone, never to the form\'s recipients. The submission is still stored under Forms.') }}</ui-description>

        @if ($addresses === [])
            <ui-description>{{ __('No addresses: every submission goes to the form\'s recipients.') }}</ui-description>
        @else
            <table class="w-full text-sm">
                <thead>
                    <tr class="text-left">
                        <th class="py-1 pr-3">{{ __('Address') }}</th>
                        <th class="py-1 pr-3">{{ __('Added by') }}</th>
                        <th class="py-1 pr-3">{{ __('Added') }}</th>
                        <th class="py-1"></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($addresses as $row)
                        <tr class="border-t border-gray-200 dark:border-gray-800">
                            <td class="py-1 pr-3 font-mono" v-pre>{{ $row['address'] }}</td>
                            <td class="py-1 pr-3" v-pre>{{ $row['added_by'] ?? '' }}</td>
                            <td class="py-1 pr-3" v-pre>{{ $row['added_at'] ?? '' }}</td>
                            <td class="py-1 text-right">
                                <form method="POST" action="{{ $remove($row['id']) }}">
                                    <input type="hidden" name="_token" value="{{ csrf_token() }}">
                                    <input type="hidden" name="_method" value="DELETE">
                                    <ui-button type="submit" size="sm" variant="ghost" icon="trash" text="{{ __('Remove') }}"></ui-button>
                                </form>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif

        <form method="POST" action="{{ $add }}" class="flex flex-wrap items-center gap-2 mt-4">
            <input type="hidden" name="_token" value="{{ csrf_token() }}">
            <input type="email" name="address" value="{{ old('address') }}" placeholder="name@inly.se" required class="input-text flex-1 min-w-64 text-sm" v-pre>
            <ui-button type="submit" text="{{ __('Add address') }}"></ui-button>
        </form>
        @if ($errors->has('address'))
            <ui-description class="mt-2 text-red-600"><span v-pre>{{ $errors->first('address') }}</span></ui-description>
        @endif
    </ui-card>
</ui-panel>

@if ($configured !== [])
    <ui-panel heading="{{ __('Set in code') }}">
        <ui-card>
            <ui-description class="mb-2">{{ __('These count too, from core-web.mail.test_senders in config/core-web.php:') }}</ui-description>
            <ul class="text-sm font-mono" v-pre>
                @foreach ($configured as $sender)
                    <li>{{ $sender }}</li>
                @endforeach
            </ul>
        </ui-card>
    </ui-panel>
@endif

@endif
