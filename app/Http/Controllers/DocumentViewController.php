<?php

namespace App\Http\Controllers;

use App\Documents\DocumentStore;
use App\Models\Document;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A document shown inside a page of ours (a document viewer), to whoever may open it. Only PDFs and
 * pictures are shown; anything else is downloaded instead.
 */
class DocumentViewController extends Controller
{
    public const VIEWABLE = ['application/pdf', 'image/jpeg', 'image/png'];

    public function __invoke(Request $request, Document $document, DocumentStore $documents): StreamedResponse
    {
        Gate::authorize('view-document', $document);
        abort_unless(in_array($document->mime_type, self::VIEWABLE, true), 415, 'This file cannot be shown here. Download it instead.');

        return $documents->inline($document, $request->user());
    }
}
