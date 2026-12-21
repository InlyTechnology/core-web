<?php

namespace Inly\CoreWeb\Checks\Checks;

use Inly\CoreWeb\Checks\Check;
use Inly\CoreWeb\Checks\ContentWalk;
use Inly\CoreWeb\Checks\Finding;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Fields\Field;

/**
 * Block-built pages none of whose blocks prints the main heading. Which blocks do is the site's to say
 * (core-web.checks.headings.blocks); without that the check finds nothing.
 * See docs/content-checks.md#pages-without-content-or-a-main-heading.
 */
class MissingHeadings extends Check
{
    public function key(): string
    {
        return 'missing-headings';
    }

    public function description(): string
    {
        return 'Published pages without a main heading (H1).';
    }

    public function detect(): iterable
    {
        $blocks = $this->blocks();

        if ($blocks === []) {
            return;
        }

        foreach (ContentWalk::pages(config('core-web.checks.headings.collections')) as $entry) {
            $field = filled($entry->value('template')) ? null : $this->blockField($entry, $blocks);

            if ($field === null || $this->hasHeading($entry->values()->all(), $blocks)) {
                continue;
            }

            yield new Finding(
                check: $this->key(),
                subject: 'entry:'.$entry->id(),
                path: $field->handle(),
                message: 'No main heading (H1): add a block that has one, or a level-1 heading in a text.',
                site: $entry->locale(),
                label: (string) $entry->value('title'),
                cpUrl: $entry->editUrl(),
            );
        }
    }

    /** @return array<string, ?string> block handle => the field that must be filled for its heading, null when it always prints one */
    private function blocks(): array
    {
        return collect((array) config('core-web.checks.headings.blocks', []))
            ->mapWithKeys(fn ($field, $block) => is_int($block) ? [(string) $field => null] : [$block => $field])
            ->all();
    }

    /**
     * The page's field that can hold one of the blocks; a page without one gets its heading from its template.
     *
     * @param  array<string, ?string>  $blocks
     */
    private function blockField(EntryContract $entry, array $blocks): ?Field
    {
        return $entry->blueprint()->fields()->all()->first(
            fn (Field $field) => in_array($field->type(), ['replicator', 'bard'], true) && array_intersect_key($blocks, collect($field->fieldtype()->flattenedSetsConfig())->all()) !== [],
        );
    }

    /** @param  array<string, ?string>  $blocks */
    private function hasHeading(mixed $value, array $blocks): bool
    {
        if (is_string($value)) {
            return preg_match('~<h1\b[^>]*>(?!\s*</h1)|^\s{0,3}#\s+\S~im', $value) === 1;
        }

        if (! is_array($value) || ($value['enabled'] ?? true) === false) {
            return false;
        }

        $type = $value['type'] ?? null;

        if ($type === 'heading' && (int) data_get($value, 'attrs.level') === 1 && ! empty($value['content'])) {
            return true;
        }

        if (is_string($type) && array_key_exists($type, $blocks) && ($blocks[$type] === null || filled($value[$blocks[$type]] ?? null))) {
            return true;
        }

        return collect($value)->contains(fn ($child) => $this->hasHeading($child, $blocks));
    }
}
