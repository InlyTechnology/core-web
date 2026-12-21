<?php

namespace Inly\CoreWeb\Checks\Checks;

use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Inly\CoreWeb\Checks\Check;
use Inly\CoreWeb\Checks\ContentWalk;
use Inly\CoreWeb\Checks\Finding;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Facades\Collection as Collections;
use Statamic\Fields\Field;
use Statamic\Fieldtypes\Replicator;

/**
 * Live pages with nothing on them but a title. What counts as content is read from the blueprint, and a doubtful
 * block counts: docs/content-checks.md#pages-without-content-or-a-main-heading.
 */
class EmptyPages extends Check
{
    private const PROSE = ['bard', 'markdown', 'textarea'];

    private const CONTAINERS = ['replicator', 'grid', 'group'];

    /** Fieldtypes that set how something looks or behaves, never content of their own. */
    private const SETTINGS = [
        'button_group', 'checkboxes', 'color', 'date', 'float', 'hidden', 'html', 'icon', 'integer', 'radio', 'range', 'revealer',
        'section', 'select', 'sites', 'slug', 'spacer', 'template', 'time', 'toggle', 'width',
    ];

    /** Content inside a block (a list of people), but only facts about the page beside its title (its author, its topics). */
    private const REFERENCES = ['collections', 'entries', 'link', 'navs', 'structures', 'taxonomies', 'terms', 'user_groups', 'user_roles', 'users'];

    /** The page's own title and its search settings, by handle. */
    private const NOT_BODY = '/^(?:title|slug|(?:seo|og|twitter|schema|sitemap)_.+)$/';

    public function key(): string
    {
        return 'empty-pages';
    }

    public function description(): string
    {
        return 'Published pages with no text, pictures or other content besides a title.';
    }

    public function detect(): iterable
    {
        // A collection's listing is drawn by its template, from the entries.
        $listings = Collections::all()->map(fn ($collection) => $collection->mount()?->root()->id())->filter()->all();

        foreach (ContentWalk::pages(config('core-web.checks.body.collections')) as $entry) {
            if (filled($entry->value('template')) || in_array($entry->root()->id(), $listings, true)) {
                continue;
            }

            $fields = $entry->blueprint()->fields()->all()->reject(fn (Field $field) => preg_match(self::NOT_BODY, $field->handle()) === 1);
            $body = $fields->first(fn (Field $field) => in_array($field->type(), ['replicator', 'bard', 'markdown'], true));

            // No field for a body: the template builds the page.
            if ($body === null || $this->anyFilled($fields, $entry->values()->all(), page: true) || $this->lines($fields, $entry->values()->all()) > 0) {
                continue;
            }

            yield $this->finding($entry, $body->handle());
        }
    }

    private function finding(EntryContract $entry, string $path): Finding
    {
        return new Finding(
            check: $this->key(),
            subject: 'entry:'.$entry->id(),
            path: $path,
            message: 'The page is live with nothing on it but its title.',
            site: $entry->locale(),
            label: (string) $entry->value('title'),
            cpUrl: $entry->editUrl(),
        );
    }

    /**
     * @param  Collection<string, Field>  $fields
     * @param  array<string, mixed>  $values
     */
    private function anyFilled(Collection $fields, array $values, bool $page = false, bool $hero = false): bool
    {
        return $fields->contains(fn (Field $field) => $this->isFilled($field, $values[$field->handle()] ?? null, $page, $hero));
    }

    private function isFilled(Field $field, mixed $value, bool $page, bool $hero): bool
    {
        $type = $field->type();

        // A line of text is a heading or a label until what holds it says otherwise (blockHasContent, itemHasContent).
        if ($type === 'text' || in_array($type, self::SETTINGS, true) || blank($value)) {
            return false;
        }

        return match (true) {
            in_array($type, self::REFERENCES, true) => ! $page && ! $hero,
            $type === 'assets', $type === 'video' => ! $hero,
            $type === 'bard' => is_array($value) ? $this->nodesHaveContent($field, $value, $hero) : $this->textHasContent((string) $value),
            in_array($type, self::PROSE, true) => is_scalar($value) && $this->textHasContent((string) $value),
            $type === 'replicator' => collect((array) $value)->contains(fn ($set) => is_array($set) && ($set['enabled'] ?? true) !== false && $this->setHasContent($field, $set, item: ! $page, hero: $hero)),
            $type === 'grid' => collect((array) $value)->contains(fn ($row) => is_array($row) && $this->itemHasContent($field->fieldtype()->fields()->all(), $row, $hero)),
            $type === 'group' => $hero
                ? $this->itemHasContent($field->fieldtype()->fields()->all(), (array) $value, hero: true)
                : $this->blockHasContent($field->handle(), $field->fieldtype()->fields()->all(), (array) $value),
            is_array($value) => collect(Arr::flatten($value))->contains(fn ($leaf) => filled($leaf)),
            default => true,
        };
    }

    /**
     * @param  array<string, mixed>  $set
     * @param  bool  $item  whether the set is an item of a block's list rather than a block
     */
    private function setHasContent(Field $field, array $set, bool $item, bool $hero): bool
    {
        /** @var Replicator $fieldtype */
        $fieldtype = $field->fieldtype();
        $handle = (string) ($set['type'] ?? '');

        // A block the blueprint no longer has cannot be judged.
        if (! isset($fieldtype->flattenedSetsConfig()[$handle])) {
            return true;
        }

        $fields = $fieldtype->fields($handle)->all();

        if (($item || $hero) && $this->itemHasContent($fields, $set, $hero)) {
            return true;
        }

        // In a hero a reference is a button's, so a set of nothing else brings no content.
        return $hero ? $this->bringsOwnContent($handle, $fields, ['text']) : $this->blockHasContent($handle, $fields, $set);
    }

    /**
     * @param  Collection<string, Field>  $fields
     * @param  array<string, mixed>  $values
     */
    private function blockHasContent(string $handle, Collection $fields, array $values): bool
    {
        if (in_array($handle, (array) config('core-web.checks.body.heroes', []), true)) {
            return $this->isOwnContent($handle) || $this->anyFilled($fields, $values, hero: true);
        }

        if ($this->bringsOwnContent($handle, $fields, ['text', ...self::REFERENCES]) || $this->anyFilled($fields, $values)) {
            return true;
        }

        // Beside a text of its own a line of text is that text's heading; alone it is what the block shows.
        return $this->types($fields)->intersect([...self::PROSE, ...self::CONTAINERS])->isEmpty() && $this->lines($fields, $values) > 0;
    }

    /**
     * Whether a block draws its content from elsewhere, such as the latest news: named by the site, or with no more to
     * fill in than the given fieldtypes.
     *
     * @param  Collection<string, Field>  $fields
     * @param  list<string>  $types
     */
    private function bringsOwnContent(string $handle, Collection $fields, array $types): bool
    {
        return $this->isOwnContent($handle) || $this->types($fields)->diff($types)->isEmpty();
    }

    private function isOwnContent(string $handle): bool
    {
        return in_array($handle, (array) config('core-web.checks.body.own_content', []), true);
    }

    /**
     * @param  Collection<string, Field>  $fields
     * @return Collection<string, string> the fieldtypes there is content to fill in with
     */
    private function types(Collection $fields): Collection
    {
        return $fields->map(fn (Field $field) => $field->type())->reject(fn (string $type) => in_array($type, self::SETTINGS, true));
    }

    /**
     * An item in a list, whose lines of text are its content. In a hero a single line beside a link is a button's label.
     *
     * @param  Collection<string, Field>  $fields
     * @param  array<string, mixed>  $values
     */
    private function itemHasContent(Collection $fields, array $values, bool $hero): bool
    {
        if ($this->anyFilled($fields, $values, hero: $hero)) {
            return true;
        }

        $links = $hero && $fields->contains(fn (Field $field) => in_array($field->type(), self::REFERENCES, true) && filled($values[$field->handle()] ?? null));

        return $this->lines($fields, $values) > ($links ? 1 : 0);
    }

    /**
     * @param  Collection<string, Field>  $fields
     * @param  array<string, mixed>  $values
     * @return int the filled lines of text
     */
    private function lines(Collection $fields, array $values): int
    {
        return $fields->filter(fn (Field $field) => $field->type() === 'text' && filled($values[$field->handle()] ?? null))->count();
    }

    /** @param  array<mixed>  $nodes */
    private function nodesHaveContent(Field $field, array $nodes, bool $hero): bool
    {
        return collect($nodes)->contains(fn ($node) => is_array($node) && match ($node['type'] ?? null) {
            'heading', 'hardBreak', 'horizontalRule' => false,
            'text' => $this->textHasContent((string) ($node['text'] ?? '')),
            'set' => ($node['attrs']['enabled'] ?? true) !== false && $this->setHasContent($field, (array) ($node['attrs']['values'] ?? []), item: false, hero: $hero),
            'paragraph', 'codeBlock' => $this->nodesHaveContent($field, (array) ($node['content'] ?? []), $hero),
            // A node that holds no others is something put in the text, such as an image or a video.
            default => ! isset($node['content']) || $this->nodesHaveContent($field, (array) $node['content'], $hero),
        });
    }

    private function textHasContent(string $text): bool
    {
        if (preg_match('/<(?:img|picture|video|iframe|embed|object|svg)\b|!\[/i', $text) === 1) {
            return true;
        }

        $text = (string) preg_replace(['~<h([1-6])\b[^>]*>.*?</h\1>~is', '/^\s{0,3}#{1,6}\s.*$/m'], '', $text);

        return preg_match('/[\p{L}\p{N}]/u', html_entity_decode(strip_tags($text))) === 1;
    }
}
