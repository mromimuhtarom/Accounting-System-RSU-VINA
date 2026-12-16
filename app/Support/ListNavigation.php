<?php

namespace App\Support;

use Illuminate\Http\RedirectResponse;

class ListNavigation
{
    private const LISTS = [
        'accounting.receipts.index', 'cashier.receipts.index', 'insurance.receipts.index',
        'accounting.pengeluaran.index', 'cashier.expenses.index', 'accounting.referrals.index',
        'accounting.referral-recipients.index', 'accounting.master.index', 'cashier.patients.index',
        'insurance.index', 'assets.index', 'it.users.index', 'reports.monthly.detail',
        'reports.financial-source-transactions', 'accounting.jurnal.index', 'accounting.bpjs.index',
        'opening-balances.index', 'accounting.workspace', 'reports.financial-sources',
    ];

    private const PATH_PARAMETERS = ['accounting.master.index' => 'type', 'reports.financial-source-transactions' => 'kind'];

    public static function action(string $route, mixed $parameters = []): string
    {
        $context = self::context();
        $current = request()->route()?->getName();

        if ($context === null && in_array($current, self::LISTS, true)) {
            $query = self::filters(request()->query());
            if ($query !== [] || in_array($current, ['assets.index', 'accounting.referral-recipients.index'], true)
                || str_ends_with($route, '.create') || str_ends_with($route, '.excel-import') || str_ends_with($route, '.import')
                || !str_starts_with($route, substr($current, 0, strrpos($current, '.') + 1))) {
                $context = ['route' => $current, 'query' => $query];
                if ($parameter = self::PATH_PARAMETERS[$current] ?? null) {
                    $context[$parameter] = request()->route($parameter);
                }
            }
        }

        $parameters = is_array($parameters) ? $parameters : [$parameters];

        return route($route, $context === null ? $parameters : $parameters + ['_list' => $context]);
    }

    public static function url(string $default, mixed $parameters = []): string
    {
        $context = self::context();
        if ($context === null) {
            return route($default, $parameters);
        }

        $parameter = self::PATH_PARAMETERS[$context['route']] ?? null;
        $pathParameters = $parameter === null ? [] : [$parameter => $context[$parameter]];

        return route($context['route'], $pathParameters + $context['query']);
    }

    public static function redirect(string $default, mixed $parameters = []): RedirectResponse
    {
        return redirect()->to(self::url($default, $parameters));
    }

    public static function context(): ?array
    {
        $context = request()->query('_list');
        if (!is_array($context) || !in_array($context['route'] ?? null, self::LISTS, true)) {
            return null;
        }

        $result = ['route' => $context['route'], 'query' => self::filters($context['query'] ?? [])];
        if ($parameter = self::PATH_PARAMETERS[$context['route']] ?? null) {
            $value = $context[$parameter] ?? null;
            if (!is_string($value) || !preg_match('/^[a-z-]+$/D', $value)) {
                return null;
            }
            $result[$parameter] = $value;
        }

        return $result;
    }

    private static function filters(mixed $values): array
    {
        if (!is_array($values)) {
            return [];
        }

        // Edit selection and navigation metadata are local to the originating request.
        return array_filter(array_diff_key($values, ['edit' => true, '_list' => true]),
            static fn ($value, $key) => is_string($key) && preg_match('/^[a-z][a-z0-9_-]*$/iD', $key)
                && is_scalar($value), ARRAY_FILTER_USE_BOTH);
    }
}
