<?php

namespace App\Http\Controllers;

use App\Documents\DocumentStore;
use App\Models\Document;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DocumentDownloadController extends Controller
{
    public function __invoke(Request $request, Document $document, DocumentStore $documents): StreamedResponse
    {
        Gate::authorize('view-document', $document);

        return $documents->download($document, $request->user());
    }
}
