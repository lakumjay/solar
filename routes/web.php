<?php

use App\Http\Controllers\ActivityController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\AttendanceReportController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CompanyController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\EmployeeController;
use App\Http\Controllers\HolidayController;
use App\Http\Controllers\ImportController;
use App\Http\Controllers\InverterController;
use App\Http\Controllers\ISolarCloudController;
use App\Http\Controllers\LeaveController;
use App\Http\Controllers\PlantPhotoController;
use App\Http\Controllers\ReadingController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\SalaryController;
use App\Http\Controllers\SharedExpenseController;
use App\Http\Controllers\SolarCurtailmentController;
use App\Http\Controllers\EmployeeLocationController;
use App\Http\Controllers\PushNotificationController;
use App\Http\Controllers\StockBorrowingController;
use App\Http\Controllers\StockItemController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

Route::get('/', function (\Illuminate\Http\Request $request) {
    if ($request->filled('code')) {
        return app(ISolarCloudController::class)->callback($request);
    }
    return view('welcome');
})->name('login');

Route::get('/login', function () {
    return redirect('/');
});

Route::match(['get', 'post'], '/callback', [ISolarCloudController::class, 'callback'])->name('isolarcloud.callback');

Route::prefix('api')->group(function () {
    Route::get('csrf-token', fn () => response()->json(['csrf_token' => csrf_token()]));
    Route::match(['get', 'post'], 'isolarcloud/callback', [ISolarCloudController::class, 'callback']);
    Route::match(['get', 'post'], 'ai-help-center/webhook-deploy', [\App\Http\Controllers\AiHelpCenterController::class, 'webhookDeploy']);
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:10,1');
    Route::middleware('auth')->group(function () {
        Route::get('ai-help-center/status', [\App\Http\Controllers\AiHelpCenterController::class, 'status']);
        Route::post('ai-help-center/heal', [\App\Http\Controllers\AiHelpCenterController::class, 'heal']);
        Route::post('ai-help-center/git-sync', [\App\Http\Controllers\AiHelpCenterController::class, 'gitSync']);
        Route::post('ai-help-center/rollback', [\App\Http\Controllers\AiHelpCenterController::class, 'rollback']);
        Route::post('ai-help-center/chat', [\App\Http\Controllers\AiHelpCenterController::class, 'chat']);
        Route::post('ai-help-center/auto-report', [\App\Http\Controllers\AiHelpCenterController::class, 'autoReportError']);
        Route::match(['get', 'post'], 'voice-agent/tts', [\App\Http\Controllers\Api\VoiceAgentController::class, 'tts']);
        Route::post('voice-agent/chat', [\App\Http\Controllers\Api\VoiceAgentController::class, 'chat']);
        Route::match(['get', 'post'], 'voice-agent/config', [\App\Http\Controllers\Api\VoiceAgentController::class, 'config']);
        Route::post('voice-agent/execute-tool', [\App\Http\Controllers\Api\VoiceAgentController::class, 'executeTool']);
        Route::post('voice-agent/voice-action', [\App\Http\Controllers\Api\VoiceAgentController::class, 'voiceAction']);
        Route::post('voice-agent/test-emergency-call', [\App\Http\Controllers\Api\VoiceAgentController::class, 'testEmergencyCall']);
        Route::get('voice-agent/emergency-status', [\App\Http\Controllers\Api\VoiceAgentController::class, 'emergencyStatus']);
        Route::post('voice-agent/dismiss-emergency', [\App\Http\Controllers\Api\VoiceAgentController::class, 'dismissEmergency']);
        Route::get('voice-agent/call-settings', [\App\Http\Controllers\Api\VoiceAgentController::class, 'getCallSettings']);
        Route::post('voice-agent/call-settings', [\App\Http\Controllers\Api\VoiceAgentController::class, 'updateCallSettings']);
        Route::get('me', [AuthController::class, 'me']);
        Route::post('logout', [AuthController::class, 'logout']);
        Route::get('dashboard/live-solar', [ISolarCloudController::class, 'liveDashboard']);
        Route::post('dashboard/plant-location', [ISolarCloudController::class, 'updatePlantLocation']);
        Route::post('plant-location', [ISolarCloudController::class, 'updatePlantLocation']);
        Route::get('isolarcloud/status', [ISolarCloudController::class, 'status']);
        Route::get('isolarcloud/auth-url', [ISolarCloudController::class, 'authUrl']);
        Route::post('isolarcloud/manual-token', [ISolarCloudController::class, 'manualToken']);
        Route::get('isolarcloud/live', [ISolarCloudController::class, 'liveData']);
        Route::post('isolarcloud/sync', [ISolarCloudController::class, 'sync']);
        Route::get('curtailments', [SolarCurtailmentController::class, 'index']);
        Route::get('curtailments/loss-analytics', [SolarCurtailmentController::class, 'lossAnalytics']);
        Route::post('curtailments', [SolarCurtailmentController::class, 'store']);
        Route::post('curtailments/restore-all', [SolarCurtailmentController::class, 'restoreAll']);
        Route::delete('curtailments/{curtailment}', [SolarCurtailmentController::class, 'destroy']);
        Route::post('inverters/maintenance/fan-cleaned', [ISolarCloudController::class, 'recordFanCleaned']);
        Route::post('isolarcloud/sync-daily', [ISolarCloudController::class, 'sync']);
        Route::get('plant-photos/tasks', [PlantPhotoController::class, 'tasks']);
        Route::post('plant-photos/tasks', [PlantPhotoController::class, 'saveTask']);
        Route::delete('plant-photos/tasks/{task}', [PlantPhotoController::class, 'deleteTask']);
        Route::post('plant-photos/upload', [PlantPhotoController::class, 'upload']);
        Route::delete('plant-photos/{photo}', [PlantPhotoController::class, 'deletePhoto']);
        Route::get('plant-photos/{photo}/image', [PlantPhotoController::class, 'image'])->name('plant-photos.image');
        Route::get('companies', [CompanyController::class, 'index']);
        Route::post('companies', [CompanyController::class, 'store']);
        Route::get('companies/{company}/logo', [CompanyController::class, 'logo'])->name('companies.logo');
        Route::get('companies/{company}/owner-photo', [CompanyController::class, 'ownerPhoto'])->name('companies.owner-photo');
        Route::post('inverters', [InverterController::class, 'store']);
        Route::get('users', [UserController::class, 'index']);
        Route::post('users', [UserController::class, 'store']);
        Route::get('dashboard', [DashboardController::class, 'show']);
        Route::get('readings', [ReadingController::class, 'index']);
        Route::post('readings', [ReadingController::class, 'store']);
        Route::delete('readings/{reading}', fn () => abort(404));
        Route::get('report', [ReportController::class, 'show']);
        Route::get('report/export/excel', [ReportController::class, 'excel']);
        Route::get('report/export/daily-ss-excel', [ReportController::class, 'dailySsExcel']);
        Route::get('report/export/company-excel', [ReportController::class, 'companyExcel']);
        Route::get('report/export/pdf', [ReportController::class, 'pdf']);
        Route::get('report/weather-issue', [ReportController::class, 'weatherIssueReport']);
        Route::get('report/export/weather-issue-pdf', [ReportController::class, 'weatherIssuePdf']);
        Route::post('import/excel', [ImportController::class, 'store']);
        Route::get('activity', [ActivityController::class, 'index']);
        Route::get('activity/active-sessions', [ActivityController::class, 'activeSessions']);
        Route::post('activity/revoke-session', [ActivityController::class, 'revokeSession']);
        Route::get('employees', [EmployeeController::class, 'index']);
        Route::post('employees', [EmployeeController::class, 'store']);
        Route::get('employees/{employee}/photo', [EmployeeController::class, 'photo'])->name('employees.photo');
        Route::get('attendance/today', [AttendanceController::class, 'today']);
        Route::get('attendance/mine', [AttendanceController::class, 'mine']);
        Route::post('attendance/clock-in', [AttendanceController::class, 'clockIn']);
        Route::post('attendance/clock-out', [AttendanceController::class, 'clockOut']);
        Route::post('attendance/break-in', [AttendanceController::class, 'startBreak']);
        Route::post('attendance/break-out', [AttendanceController::class, 'endBreak']);
        Route::post('attendance/breaks/{attendanceBreak}/waive', [AttendanceController::class, 'waiveBreak']);
        Route::post('attendance/manual', [AttendanceController::class, 'manual']);
        Route::post('attendance/quick-mark', [AttendanceController::class, 'quickMark']);
        Route::get('attendance/family-today', [AttendanceController::class, 'familyToday']);
        Route::post('attendance/family-today', [AttendanceController::class, 'familySave']);
        Route::get('attendance/breaks/{attendanceBreak}/selfie', [AttendanceController::class, 'breakSelfie'])->name('attendance.break-selfie');
        Route::get('attendance/breaks/{attendanceBreak}/out-selfie', [AttendanceController::class, 'breakOutSelfie'])->name('attendance.break-out-selfie');
        Route::get('attendance', [AttendanceController::class, 'index']);
        Route::post('attendance/{attendanceRecord}/correct', [AttendanceController::class, 'correct']);
        Route::get('attendance/{attendanceRecord}/selfie', [AttendanceController::class, 'selfie'])->name('attendance.selfie');
        Route::post('employee-locations/ping', [EmployeeLocationController::class, 'ping']);
        Route::get('employee-locations/live', [EmployeeLocationController::class, 'live']);
        Route::get('push-notifications/public-key', [PushNotificationController::class, 'publicKey']);
        Route::post('push-notifications/subscribe', [PushNotificationController::class, 'subscribe']);
        Route::post('push-notifications/send-test', [PushNotificationController::class, 'sendTest']);
        Route::post('push-notifications/broadcast', [PushNotificationController::class, 'broadcast']);
        Route::get('holidays', [HolidayController::class, 'index']);
        Route::post('holidays', [HolidayController::class, 'store']);
        Route::get('leave-types', [LeaveController::class, 'types']);
        Route::get('leaves/mine', [LeaveController::class, 'mine']);
        Route::post('leaves', [LeaveController::class, 'store']);
        Route::get('leaves', [LeaveController::class, 'index']);
        Route::post('leaves/{leaveRequest}/review', [LeaveController::class, 'review']);
        Route::get('attendance-report', [AttendanceReportController::class, 'show']);
        Route::get('attendance-report/export/excel', [AttendanceReportController::class, 'excel']);
        Route::get('attendance-report/export/pdf', [AttendanceReportController::class, 'pdf']);
        Route::get('salaries', [SalaryController::class, 'index']);
        Route::get('salaries/export/excel', [SalaryController::class, 'excel']);
        Route::get('my-salary', [SalaryController::class, 'mine']);
        Route::get('employees/{employee}/salary-rates', [SalaryController::class, 'rates']);
        Route::post('employees/{employee}/salary-rates', [SalaryController::class, 'storeRate']);
        Route::post('salary-adjustments', [SalaryController::class, 'storeAdjustment']);
        Route::post('salary-adjustments/{adjustment}/cancel', [SalaryController::class, 'cancelAdjustment']);
        Route::get('stock/items', [StockItemController::class, 'index']);
        Route::post('stock/items', [StockItemController::class, 'store']);
        Route::post('stock/items/{stockItem}/add', [StockItemController::class, 'add']);
        Route::post('stock/items/{stockItem}/use', [StockItemController::class, 'useStock']);
        Route::get('stock/items/{stockItem}/image', [StockItemController::class, 'image'])->name('stock.items.image');
        Route::get('stock/borrowings', [StockBorrowingController::class, 'index']);
        Route::post('stock/borrowings', [StockBorrowingController::class, 'store']);
        Route::post('stock/borrowings/{stockBorrowing}/returns', [StockBorrowingController::class, 'receive']);
        Route::get('stock/people', [StockBorrowingController::class, 'people']);
        Route::get('expenses', [SharedExpenseController::class, 'index']);
        Route::get('expenses/export/excel', [SharedExpenseController::class, 'excel']);
        Route::get('expenses/export/pdf', [SharedExpenseController::class, 'pdf']);
        Route::post('expense-percentages', [SharedExpenseController::class, 'percentages']);
        Route::post('expenses', [SharedExpenseController::class, 'store']);
        Route::post('expenses/{expense}', [SharedExpenseController::class, 'update']);
        Route::post('expenses/{expense}/cancel', [SharedExpenseController::class, 'cancel']);
        Route::post('expenses/{expense}/reverse', [SharedExpenseController::class, 'reverse']);
        Route::post('expense-settlements', [SharedExpenseController::class, 'settle']);
        Route::get('expenses/{expense}/receipt', [SharedExpenseController::class, 'receipt'])->name('expenses.receipt');

        // RNSK Expenses Isolated Routes
        Route::get('rnsk-expenses', [\App\Http\Controllers\RnskExpenseController::class, 'index']);
        Route::get('rnsk-expenses/export/pdf', [\App\Http\Controllers\RnskExpenseController::class, 'pdf']);
        Route::post('rnsk-expense-percentages', [\App\Http\Controllers\RnskExpenseController::class, 'percentages']);
        Route::post('rnsk-expenses', [\App\Http\Controllers\RnskExpenseController::class, 'store']);
        Route::post('rnsk-expenses/{expense}', [\App\Http\Controllers\RnskExpenseController::class, 'update']);
        Route::post('rnsk-expenses/{expense}/cancel', [\App\Http\Controllers\RnskExpenseController::class, 'cancel']);
        Route::post('rnsk-expenses/{expense}/reverse', [\App\Http\Controllers\RnskExpenseController::class, 'reverse']);
        Route::post('rnsk-expense-settlements', [\App\Http\Controllers\RnskExpenseController::class, 'settle']);
        Route::get('rnsk-expenses/{expense}/receipt', [\App\Http\Controllers\RnskExpenseController::class, 'receipt'])->name('rnsk-expenses.receipt');

        // Solar Billing Module Routes
        Route::get('billing/bills', [\App\Http\Controllers\SolarBillingController::class, 'index']);
        Route::post('billing/bills', [\App\Http\Controllers\SolarBillingController::class, 'store']);
        Route::post('billing/bills/{id}/toggle-paid', [\App\Http\Controllers\SolarBillingController::class, 'togglePaid']);
        Route::post('billing/bills/{id}/void', [\App\Http\Controllers\SolarBillingController::class, 'voidBill']);
        Route::get('billing/companies', [\App\Http\Controllers\SolarBillingController::class, 'companies']);
        Route::post('billing/companies', [\App\Http\Controllers\SolarBillingController::class, 'saveCompany']);
        Route::post('billing/companies/{id}', [\App\Http\Controllers\SolarBillingController::class, 'saveCompany']);
        Route::get('billing/settings', [\App\Http\Controllers\SolarBillingController::class, 'settings']);
        Route::post('billing/settings', [\App\Http\Controllers\SolarBillingController::class, 'saveSettings']);
        Route::get('billing/bills/{id}/pdf', [\App\Http\Controllers\SolarBillingController::class, 'downloadPdf']);
        Route::get('billing/bills/{bill}/statement', [\App\Http\Controllers\SolarBillingController::class, 'downloadStatement']);
        Route::get('billing/months', [\App\Http\Controllers\SolarBillingController::class, 'billMonths']);
        Route::delete('billing/companies/{id}', [\App\Http\Controllers\SolarBillingController::class, 'destroyCompany']);
        Route::get('billing/pending/{companyId}', [\App\Http\Controllers\SolarBillingController::class, 'pendingBalance']);
        Route::get('billing/reconciliation', [\App\Http\Controllers\SolarBillingController::class, 'reconciliation']);
        Route::post('billing/bills/{id}/waive-interest', [\App\Http\Controllers\SolarBillingController::class, 'waiveInterest']);
        Route::get('billing/charges', [\App\Http\Controllers\SolarBillingController::class, 'charges']);
        Route::post('billing/charges', [\App\Http\Controllers\SolarBillingController::class, 'saveCharge']);
        Route::post('billing/charges/{id}', [\App\Http\Controllers\SolarBillingController::class, 'saveCharge']);
        Route::post('billing/charges/{id}/toggle', [\App\Http\Controllers\SolarBillingController::class, 'toggleCharge']);
        Route::delete('billing/charges/{id}', [\App\Http\Controllers\SolarBillingController::class, 'destroyCharge']);
        Route::get('billing/today-loss-report', [\App\Http\Controllers\SolarBillingController::class, 'todayLossReport']);
        Route::get('billing/companies/{id}/signature', [\App\Http\Controllers\SolarBillingController::class, 'companySignature']);
        Route::get('billing/settings/signature', [\App\Http\Controllers\SolarBillingController::class, 'globalSignature']);
    });
});

// Also allow direct image requests for signatures (e.g. standalone print view or PDF rendering)
Route::middleware(['web'])->group(function () {
    Route::get('billing/companies/{id}/signature', [\App\Http\Controllers\SolarBillingController::class, 'companySignature']);
    Route::get('billing/settings/signature', [\App\Http\Controllers\SolarBillingController::class, 'globalSignature']);
});

Route::fallback(function () {
    return view('welcome');
});
