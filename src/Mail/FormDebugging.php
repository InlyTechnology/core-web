<?php

namespace Inly\CoreWeb\Mail;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * The addresses whose form submissions are mailed back to them alone, kept in the CP's Utilities > Form debugging,
 * beside core-web.mail.test_senders. Every read degrades to "none listed": a missing table or a database outage
 * must leave the form's own recipients, never fail its email.
 */
final class FormDebugging
{
    public const TABLE = 'core_web_form_debug_addresses';

    public static function ready(): bool
    {
        try {
            return Schema::hasTable(self::TABLE);
        } catch (Throwable) {
            return false;
        }
    }

    public static function lists(string $address): bool
    {
        // Checked first: a failed query on a missing table aborts an open Postgres transaction, even when caught.
        if (! self::ready()) {
            return false;
        }

        try {
            return DB::table(self::TABLE)->where('address', mb_strtolower($address))->exists();
        } catch (Throwable) {
            return false;
        }
    }

    /** @return list<array{id: int, address: string, added_by: ?string, added_at: ?string}> */
    public static function all(): array
    {
        if (! self::ready()) {
            return [];
        }

        return DB::table(self::TABLE)->orderBy('address')->get()
            ->map(fn (object $row): array => [
                'id' => (int) $row->id,
                'address' => (string) $row->address,
                'added_by' => $row->added_by,
                'added_at' => $row->created_at,
            ])
            ->values()->all();
    }

    /** Adds a plain address once; false for anything else. */
    public static function add(string $address, ?string $addedBy): bool
    {
        $address = mb_strtolower(trim($address));

        if (! TestSenderEmail::isPlainAddress($address)) {
            return false;
        }

        $now = now();
        DB::table(self::TABLE)->insertOrIgnore(['address' => $address, 'added_by' => $addedBy, 'created_at' => $now, 'updated_at' => $now]);

        return true;
    }

    public static function remove(int $id): void
    {
        DB::table(self::TABLE)->where('id', $id)->delete();
    }
}
