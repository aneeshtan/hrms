<?php

namespace App\Demo;

use Illuminate\Http\Request;

/**
 * The request for an address under /demo/HRMS (public/index.php), which is routed as if the app were installed there.
 *
 * With cached routes Laravel matches a copy of the request with the closing slash taken off its address. For the
 * demo's front page that leaves "/demo/HRMS", which Symfony no longer recognises as the folder itself, so the page was
 * answered as "method not allowed". The folder is named here for that one address.
 */
final class HrmsDemoRequest extends Request
{
    protected function prepareBaseUrl(): string
    {
        $baseUrl = parent::prepareBaseUrl();
        if ($baseUrl !== '') {
            return $baseUrl;
        }

        $path = explode('?', (string) $this->server->get('REQUEST_URI'), 2)[0];

        return preg_match('#^/demo/hrms$#i', $path) === 1 ? $path : '';
    }
}
