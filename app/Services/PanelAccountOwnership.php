<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class PanelAccountOwnership
{
    public static function owner(string $email): ?object
    {
        $parts = explode('@', strtolower(trim($email)), 2);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') return null;

        $codes = array_filter(array_unique([$parts[0], explode('.', $parts[1], 2)[0]]), fn ($code) => $code !== '');
        $available = Schema::getColumnListing('panel_users');
        if (array_diff(['id', 'role', 'code'], $available)) return null;
        $columns = array_intersect(['id', 'role', 'subscription_theme'], $available);

        $owners = DB::table('panel_users')->whereIn(DB::raw('LOWER(TRIM(code))'), $codes)
            ->limit(2)->get($columns);

        return $owners->count() === 1 ? $owners->first() : null;
    }

    public static function matches(string $email, string $code): bool
    {
        $email = strtolower(trim($email));
        $code = strtolower(trim($code));
        if ($code === '' || !str_contains($email, '@')) return false;
        [$local, $domain] = explode('@', $email, 2);
        return $local === $code || explode('.', $domain)[0] === $code;
    }

    public static function unambiguous(string $email, object $owner): bool
    {
        if (!self::matches($email, (string) ($owner->code ?? ''))) return false;
        [$local, $domain] = explode('@', strtolower(trim($email)), 2);
        return !\Illuminate\Support\Facades\DB::table('panel_users')->where('id', '!=', $owner->id)
            ->whereIn(\Illuminate\Support\Facades\DB::raw('LOWER(TRIM(code))'), [$local, explode('.', $domain)[0]])->exists();
    }

    public static function scope(Builder $query, string $code, string $column = 'email'): Builder
    {
        // Column is a server-owned identifier, never request input.
        $code = strtolower(trim($code));
        if ($code === '') return $query->whereRaw('1 = 0');
        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $code);
        return $query->where(function (Builder $where) use ($column, $escaped, $code) {
            $where->whereRaw("LOWER(TRIM({$column})) LIKE ? ESCAPE '!'", [$escaped . '@%']);
            if (str_contains($code, '.')) return;
            $where->orWhereRaw("LOWER(TRIM({$column})) LIKE ? ESCAPE '!'", ['%@' . $escaped . '.%'])
                ->orWhereRaw("LOWER(TRIM({$column})) LIKE ? ESCAPE '!'", ['%@' . $escaped]);
        });
    }
}
