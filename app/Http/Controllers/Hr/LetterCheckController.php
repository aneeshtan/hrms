<?php

namespace App\Http\Controllers\Hr;

use App\Audit\AuditLogger;
use App\Hr\Letters;
use App\Http\Controllers\Controller;
use App\Security\PublicDomain;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The public page where a bank or an embassy checks that an HR letter is genuine, without a sign-in. It answers only
 * on the public domain (PublicDomain): with none set the page does not exist, and on the staff address it is sent
 * on to the public domain. It shows who the letter was issued to, its kind, reference and date, never its text.
 */
class LetterCheckController extends Controller
{
    public function __invoke(Request $request, Letters $letters, AuditLogger $audit, ?string $code = null): Response
    {
        abort_if(PublicDomain::host() === null, 404);

        $code = trim((string) ($code ?? $request->query('code', '')));
        $letter = $code === '' ? null : $letters->verify($code);

        if ($letter !== null) {
            $audit->record('hr_letter_checked', null, 'hr_letter', $letter->id, context: ['reference' => $letter->reference]);
        }

        // The page is about one person: never cached, never indexed, and no address is passed on to other sites.
        return response()->view('hr.letter-check', [
            'asked' => $code !== '',
            'letter' => $letter,
        ])->withHeaders([
            'Cache-Control' => 'no-store, private',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }
}
