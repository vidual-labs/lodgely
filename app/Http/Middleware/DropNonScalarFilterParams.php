<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Drops inbox filter query params that arrive as arrays (`?status[]=new`).
 *
 * The inbox filters are typed `string` Livewire `#[Url]` properties and the
 * export casts them with `(string)`, so an array value threw a TypeError or
 * "Array to string conversion" and the page answered 500. An array is never
 * a value the UI sends, so it is treated as if the param were absent.
 */
class DropNonScalarFilterParams
{
    public const KEYS = ['q', 'status', 'priority', 'source', 'client', 'outreach', 'sort', 'format'];

    public function handle(Request $request, Closure $next): Response
    {
        foreach (self::KEYS as $key) {
            if (is_array($request->query->all()[$key] ?? null)) {
                $request->query->remove($key);
            }
        }

        return $next($request);
    }
}
