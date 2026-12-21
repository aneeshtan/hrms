<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Money boxes (x-hr.money-input) show amounts with thousands separators, such as 1,250.00, and list their field
 * names in _money[]. Those fields reach the controller as plain numbers (1250.00); no other field is touched.
 */
class ReadsPlainMoneyAmounts
{
    public function handle(Request $request, Closure $next): Response
    {
        $fields = $request->input('_money');

        if (is_array($fields)) {
            $input = $request->request->all();

            foreach ($fields as $field) {
                if (! is_string($field)) {
                    continue;
                }

                $path = $this->dotted($field);
                $value = data_get($input, $path);

                if (is_string($value)) {
                    data_set($input, $path, str_replace([',', ' ', '$'], '', $value));
                }
            }

            unset($input['_money']);
            $request->request->replace($input);
        }

        return $next($request);
    }

    /**
     * rates[3][7][per_diem] becomes rates.3.7.per_diem.
     */
    private function dotted(string $field): string
    {
        return trim(str_replace(['[', ']'], ['.', ''], $field), '.');
    }
}
