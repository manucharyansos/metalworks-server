<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Lang;
use Illuminate\Validation\ValidationException;

class LocalizeApiMessages
{
    public function handle(Request $request, Closure $next)
    {
        if (!$request->is('api/*')) return $next($request);

        $requested = $request->header('X-Locale') ?: $request->query('locale') ?: $request->query('lang');
        $locale = is_string($requested) ? strtolower(explode('-', $requested)[0]) : null;
        if (!in_array($locale, ['hy', 'ru', 'en'], true)) return $next($request);

        $request->attributes->set('requested_message_locale', $locale);
        app()->setLocale($locale);
        $response = $next($request);
        if (!$response instanceof JsonResponse) return $response;
        $response->headers->set('Content-Language', $locale);
        $response->setVary('X-Locale', false);
        $payload = $response->getOriginalContent();
        if (!is_array($payload) || !array_intersect(['message', 'error', 'errors'], array_keys($payload))) return $response;

        // Exact application phrases only. Employee notes, record names and machine codes remain data.
        $catalog = Lang::getLoader()->load($locale, '*', '*');
        $localized = $payload;
        foreach (['message', 'error'] as $field) {
            if (is_string($payload[$field] ?? null)) {
                $localized[$field] = $catalog[$payload[$field]] ?? $payload[$field];
            }
        }
        if (is_array($localized['errors'] ?? null)) {
            array_walk_recursive($localized['errors'], static function (&$value) use ($catalog) {
                if (is_string($value)) $value = $catalog[$value] ?? $value;
            });
            if ($response->exception instanceof ValidationException) {
                $errors = Arr::flatten($localized['errors']);
                if ($errors) {
                    $count = count($errors) - 1;
                    $suffix = $count === 1 ? '(and :count more error)' : '(and :count more errors)';
                    $localized['message'] = $errors[0] . ($count ? ' ' . __($suffix, ['count' => $count]) : '');
                }
            }
        }
        return $localized === $payload ? $response : $response->setData($localized);
    }
}
