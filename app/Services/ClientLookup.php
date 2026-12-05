<?php

namespace App\Services;

use App\Models\Client;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Customer lists for the sale / quotation forms.
 *
 * The forms used to receive every customer in their bootstrap call
 * (sales/create, sales/{id}/edit, quotations/create, …). They now search on
 * the server (search_clients) and only need the walk-in/default customer and
 * the document's own customer; they ask for that with `clients=selected`.
 * Without the flag the full list is returned exactly as before, so any older
 * consumer keeps working.
 */
class ClientLookup
{
    public const SEARCH_LIMIT = 30;

    public static function formList(Request $request, $selectedId = null): Collection
    {
        if ($request->query('clients') !== 'selected') {
            return Client::where('deleted_at', '=', null)->get(['id', 'name']);
        }

        $defaultId = (int) (Setting::whereNull('deleted_at')->value('client_id') ?? 0);
        $ids = array_values(array_unique(array_filter([$defaultId, (int) $selectedId])));
        if (! $ids) {
            return collect();
        }

        return Client::whereNull('deleted_at')->whereIn('id', $ids)->get(['id', 'name', 'phone'])
            ->map(fn ($c) => ['id' => $c->id, 'name' => $c->name, 'phone' => $c->phone, 'is_default' => (int) $c->id === $defaultId])
            ->sortByDesc('is_default')
            ->values();
    }

    /**
     * Name / phone / code search; an exact phone or code ranks first.
     */
    public static function search(string $search, int $limit = self::SEARCH_LIMIT): Collection
    {
        $limit = $limit > 0 ? min($limit, 100) : self::SEARCH_LIMIT;
        $search = trim($search);
        $defaultId = (int) (Setting::whereNull('deleted_at')->value('client_id') ?? 0);

        $query = Client::whereNull('deleted_at');
        if ($search !== '') {
            $like = '%'.addcslashes($search, '\\%_').'%';
            $query->where(function ($q) use ($like) {
                $q->where('name', 'like', $like)
                    ->orWhere('phone', 'like', $like)
                    ->orWhere('code', 'like', $like);
            })->orderByRaw('CASE WHEN phone = ? OR code = ? THEN 0 ELSE 1 END', [$search, $search]);
        } else {
            // Empty search (dropdown just opened): walk-in customer first.
            $query->orderByRaw('CASE WHEN id = ? THEN 0 ELSE 1 END', [$defaultId]);
        }

        return $query->orderBy('name')->orderBy('id')->limit($limit)->get(['id', 'name', 'phone', 'code'])
            ->map(fn ($c) => [
                'id' => $c->id, 'name' => $c->name, 'phone' => $c->phone, 'code' => $c->code,
                'is_default' => (int) $c->id === $defaultId,
            ]);
    }
}
