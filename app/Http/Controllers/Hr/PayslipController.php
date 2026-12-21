<?php

namespace App\Http\Controllers\Hr;

use App\Branding\Branding;
use App\Hr\Payroll\Payslips;
use App\Http\Controllers\Controller;
use App\Models\HrPayrollRunLine;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * A payslip, ready to print: the person's own once their run is paid, or anyone's in scope for HR who works with their
 * pay. Nobody else opens it.
 */
class PayslipController extends Controller
{
    public function __construct(private readonly Payslips $payslips) {}

    public function show(Request $request, HrPayrollRunLine $line): View
    {
        $this->payslips->authorizeView($line, $request->user());

        $line->load(['run.company', 'user.employeeProfile.company', 'user.employeeProfile.costCentre', 'costCentre']);
        $result = $line->calculationResult();
        abort_if($result === null, 404);

        return view('hr.payroll.payslip', [
            'line' => $line,
            'run' => $line->run,
            'result' => $result,
            'ytd' => $this->payslips->yearToDate($line),
            'released' => Payslips::isReleased($line),
            'own' => $line->user_id === $request->user()->id,
            'brand' => app(Branding::class),
        ]);
    }
}
