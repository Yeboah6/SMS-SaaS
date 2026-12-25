<?php

namespace App\Http\Controllers\School\Finance;

use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\People\Student;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Finds a student for a finance or sales form: name, admission number and current class only. Open to anyone who
 * bills, takes payments, sells or awards reductions, so they can pick the student without the wider student records.
 */
class StudentLookupController extends Controller
{
    public const PERMISSIONS = [
        Permission::FinancePaymentsRecord, Permission::FinanceInvoicesManage, Permission::InventorySalesManage,
        Permission::FinanceDiscountsManage, Permission::FinanceScholarshipsManage, Permission::FinanceFeeStructuresManage,
        Permission::FinanceInvoicesView, Permission::FinancePaymentsView,
    ];

    public function __invoke(Request $request): JsonResponse
    {
        abort_unless(collect(self::PERMISSIONS)->contains(fn (Permission $p) => $request->user()->hasPermissionTo($p->value)), 403);
        $q = trim((string) $request->validate(['q' => ['required', 'string', 'min:2', 'max:100']])['q']);
        $like = '%'.addcslashes($q, '%_\\').'%';

        $students = Student::query()
            ->where(fn ($w) => $w->where('admission_number', 'like', $like)->orWhere('first_name', 'like', $like)->orWhere('last_name', 'like', $like)
                ->orWhereRaw("CONCAT_WS(' ', first_name, last_name) like ?", [$like]))
            ->with(['currentEnrolment.schoolClass:id,name', 'currentEnrolment.stream:id,name'])
            ->orderBy('last_name')->orderBy('first_name')->limit(15)->get();

        return response()->json(['results' => $students->map(fn (Student $s) => [
            'id' => $s->public_id,
            'name' => $s->full_name,
            'admissionNumber' => $s->admission_number,
            'status' => $s->status?->value,
            'class' => $s->currentEnrolment ? trim(($s->currentEnrolment->schoolClass?->name ?? '').' '.($s->currentEnrolment->stream?->name ?? '')) : null,
        ])->all()]);
    }
}
