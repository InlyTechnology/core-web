@extends('statamic::layout')
@section('title', $title)

@section('content')
    {{-- Statamic compiles this page as a Vue template, so source-written text sits in v-pre elements. --}}
    <ui-header title="{{ $title }}" icon="git"></ui-header>

    @if ($proposals === [])
        <ui-card>
            <ui-description>{{ __('No open proposals. Changes to navigations, page trees, globals, terms and asset details that agents and pushes suggest show up here for you to apply.') }}</ui-description>
        </ui-card>
    @else
        @php($applicable = array_values(array_filter(array_map(fn (array $row) => $row['proposal']['stale'] ? null : $row['proposal']['id'], $proposals))))
        {{-- One form for the batch; a row's own Apply posts the same form to that proposal's route, which reads no ticks. --}}
        <form method="POST" action="{{ cp_route('core-web.proposals.apply-many') }}">
            @csrf
            @foreach ($applicable as $id)
                <input type="hidden" name="listed[]" value="{{ $id }}">
            @endforeach

            @if ($total > count($proposals))
                <ui-description class="mb-2">{{ __('Showing :shown of :total proposals: apply or discard these to see the rest.', ['shown' => count($proposals), 'total' => $total]) }}</ui-description>
            @endif
            @if ($applicable !== [])
                <div class="mb-4 flex flex-wrap items-center justify-end gap-2">
                    <ui-button type="submit" text="{{ __('Apply selected') }}"></ui-button>
                    <ui-button type="submit" variant="primary" name="all" value="1" text="{{ __('Apply all (:count)', ['count' => count($applicable)]) }}"></ui-button>
                </div>
            @endif

            @foreach ($proposals as $row)
                @php($proposal = $row['proposal'])
                <ui-card class="mb-4">
                    <div class="flex items-start gap-3">
                        @unless ($proposal['stale'])
                            <input type="checkbox" name="ids[]" value="{{ $proposal['id'] }}" class="mt-1 size-4 shrink-0" aria-label="{{ __('Select :label', ['label' => $proposal['label']]) }}">
                        @endunless
                        <div class="min-w-0 flex-1 space-y-0.5 text-sm">
                            <div class="flex flex-wrap items-baseline gap-x-2">
                                <a href="{{ $proposal['cp_url'] }}" class="font-medium" v-pre>{{ $proposal['label'] }}</a>
                                @if ($proposal['stale'])
                                    <ui-badge size="sm" color="amber" text="{{ __('Changed since') }}"></ui-badge>
                                @endif
                            </div>
                            <div class="text-gray-600 dark:text-gray-400" v-pre>{{ $proposal['by']['name'] ?? $proposal['by']['email'] ?? '' }}@if (filled($proposal['message'])) · {{ $proposal['message'] }}@endif</div>
                        </div>
                        <div class="flex shrink-0 gap-2">
                            <ui-button size="sm" href="{{ $proposal['cp_url'] }}" text="{{ __('Review') }}"></ui-button>
                            @unless ($proposal['stale'])
                                <ui-button size="sm" type="submit" variant="primary" formaction="{{ cp_route('core-web.proposals.apply', $proposal['id']) }}" text="{{ __('Apply') }}"></ui-button>
                            @endunless
                        </div>
                    </div>
                    <details class="mt-4" @if ($openDiffs) open @endif>
                        <summary class="cursor-pointer text-sm text-gray-600 dark:text-gray-400">{{ __('Changes') }}</summary>
                        <div class="mt-3">
                            @include('core-web::proposals.diff', ['proposal' => $proposal, 'changes' => $row['changes'], 'groups' => $row['groups'], 'tree' => $row['tree'], 'before' => $row['before']])
                        </div>
                    </details>
                </ui-card>
            @endforeach
        </form>
    @endif

    @if ($applied !== [])
        <ui-card-panel heading="{{ __('Recently applied') }}" class="mt-6">
            <ui-description class="mb-2">{{ __('Navigations, page trees, globals and terms keep no revisions, so each applied proposal can be undone here until the same thing changes again.') }}</ui-description>
            <table class="data-table w-full">
                <thead>
                    <tr>
                        <th class="text-start">{{ __('Change to') }}</th>
                        <th class="text-start">{{ __('Applied by') }}</th>
                        <th class="text-start">{{ __('Applied') }}</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($applied as $proposal)
                        <tr>
                            <td><a href="{{ $proposal['cp_url'] }}" v-pre>{{ $proposal['label'] }}</a></td>
                            <td v-pre>{{ $proposal['decided_by']['name'] ?? $proposal['decided_by']['email'] ?? '' }}</td>
                            <td class="text-sm text-gray-600 dark:text-gray-400" v-pre>{{ $proposal['decided_at'] }}</td>
                            <td class="text-end">
                                <form method="POST" action="{{ cp_route('core-web.proposals.undo', $proposal['id']) }}" class="inline">
                                    @csrf
                                    <ui-button size="sm" type="submit" text="{{ __('Undo') }}"></ui-button>
                                </form>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </ui-card-panel>
    @endif
@endsection
