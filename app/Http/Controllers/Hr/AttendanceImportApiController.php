<?php

namespace App\Http\Controllers\Hr;

use App\Hr\Attendance\AttendanceImports;
use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateMachineToken;
use App\Models\HrAttendanceImport;
use App\Models\MachineApiToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Machine import of the door scanner's Daily report. A bot exports the file from the BioStar console on the
 * office network and posts it here a few times a day with a token holding the attendance_import ability. It is read
 * exactly as an upload on the Attendance page, so posting the same file again changes nothing.
 */
class AttendanceImportApiController extends Controller
{
    public function __construct(private readonly AttendanceImports $imports) {}

    public function store(Request $request): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:5120', 'extensions:csv,txt']]);

        $file = $request->file('file');
        $token = $request->attributes->get(AuthenticateMachineToken::TOKEN_ATTRIBUTE);
        $import = $this->imports->import(
            (string) file_get_contents((string) $file->getRealPath()),
            $file->getClientOriginalName(),
            HrAttendanceImport::API,
            $request->user(),
            $token instanceof MachineApiToken ? $token : null,
        );

        return response()->json([
            'import_id' => $import->id,
            'rows_read' => $import->rows_read,
            'created' => $import->rows_created,
            'updated' => $import->rows_updated,
            'unchanged' => $import->rows_unchanged,
            'rejected' => $import->rows_rejected,
            'unmatched_scanner_ids' => array_map('strval', array_keys($import->unmatched())),
            'notes' => array_values($import->error_report['notes'] ?? []),
        ]);
    }
}
