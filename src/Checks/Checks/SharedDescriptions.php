<?php

namespace Inly\CoreWeb\Checks\Checks;

use Inly\CoreWeb\Checks\Check;
use Inly\CoreWeb\Checks\ContentWalk;
use Inly\CoreWeb\Checks\Finding;
use Inly\CoreWeb\Seo\Seo;
use Statamic\Contracts\Entries\Entry as EntryContract;

/** Different pages with one and the same meta description. See docs/content-checks.md. */
class SharedDescriptions extends Check
{
    /** The pages a finding lists: every one of them would grow the stored findings with the square of the group. */
    private const EXAMPLES = 5;

    public function key(): string
    {
        return 'shared-descriptions';
    }

    public function description(): string
    {
        return 'Published pages with the same meta description as another page.';
    }

    public function detect(): iterable
    {
        $field = (string) config('core-web.checks.seo.description', 'seo_description');

        $groups = collect(ContentWalk::pages(config('core-web.checks.descriptions.collections')))
            ->reject(fn (EntryContract $entry) => Seo::noindex($entry))
            ->groupBy(fn (EntryContract $entry) => $this->normalised($entry->value($field)))
            ->forget('');

        foreach ($groups as $entries) {
            // A translation that shares its own original's description is one page, not two.
            $pages = $entries->groupBy(fn (EntryContract $entry) => $entry->root()->id());
            $count = $pages->count() - 1;

            if ($count === 0) {
                continue;
            }

            // One more than is named, so each page's own can go.
            $examples = $pages->take(self::EXAMPLES + 1)->map->first();

            foreach ($entries as $entry) {
                $others = $examples->except($entry->root()->id())->take(self::EXAMPLES);

                yield new Finding(
                    check: $this->key(),
                    subject: 'entry:'.$entry->id(),
                    path: $field,
                    message: 'The same meta description as '.$count.' other '.($count === 1 ? 'page' : 'pages').', such as '.$others->first()->url().'.',
                    site: $entry->locale(),
                    label: (string) $entry->value('title'),
                    cpUrl: $entry->editUrl(),
                    details: ['shared_with' => $others->map(fn (EntryContract $other) => (string) $other->id())->values()->all()],
                );
            }
        }
    }

    private function normalised(mixed $description): string
    {
        return is_scalar($description) ? mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', (string) $description))) : '';
    }
}
