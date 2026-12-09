<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\ClientController;
use App\Http\Controllers\ContabilidadController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\PeriodController;
use App\Http\Controllers\ReconciliationController;
use App\Http\Controllers\ActivityCalendarController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\SatController;
use App\Http\Controllers\StatementController;
use App\Http\Controllers\AccountController;
use App\Http\Controllers\InvoiceViewController;
use App\Http\Controllers\InvoiceClassificationController;
use App\Http\Controllers\GlobalCatalogController;
use App\Http\Controllers\PolizaController;
use App\Http\Controllers\PreferenceController;
use App\Http\Controllers\ContextController;
use App\Http\Controllers\ProvisionEgresosController;
use Illuminate\Support\Facades\Route;
/*
|--------------------------------------------------------------------------
| Web routes
|--------------------------------------------------------------------------
| Phase 0: authentication, the multi-client dashboard, client CRUD, and
| period selection. The 'firebase' middleware alias maps to
| App\Http\Middleware\VerifyFirebaseToken (registered in bootstrap/app.php).
*/

// Public auth screens
Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
Route::post('/auth/session', [AuthController::class, 'session'])->name('auth.session');
Route::post('/auth/logout', [AuthController::class, 'logout'])->name('auth.logout');

Route::middleware('firebase')->group(function () {

    Route::get('/', fn() => redirect()->route('dashboard'));
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

    // Clients
    Route::resource('clients', ClientController::class);
    Route::post('/clients/{client}/activate', [ClientController::class, 'activate'])->name('clients.activate');

    // Periods
    Route::post('/clients/{client}/periods/open', [PeriodController::class, 'open'])->name('periods.open');
    Route::post('/periods/{period}/activate', [PeriodController::class, 'activate'])->name('periods.activate');

    // Invoices (Phase 1) — operate on the active client + period
    Route::get('/invoices', [InvoiceController::class, 'index'])->name('invoices.index');
    Route::post('/invoices/upload', [InvoiceController::class, 'upload'])->name('invoices.upload');
    Route::get('/invoices/uploads/{upload}/status', [InvoiceController::class, 'status'])->name('invoices.status');
    Route::get('/invoices/{invoice}/xml', [InvoiceController::class, 'xml'])->name('invoices.xml');

    // Block B filtered views — constrained wildcard, declared AFTER the literal
    // and {invoice}/xml routes so it can never shadow them.
    Route::get('/invoices/{view}', [InvoiceViewController::class, 'show'])
        ->whereIn('view', ['ingreso', 'gasto', 'nomina', 'pago_emitido', 'pago_recibido'])
        ->name('invoices.view');
    Route::get('/invoices/{invoice}', [InvoiceController::class, 'show'])->name('invoices.show');
    Route::get('/invoices/{invoice}/classify', [InvoiceClassificationController::class, 'edit'])
        ->whereNumber('invoice')->name('invoices.classify.edit');
    Route::post('/invoices/{invoice}/classify', [InvoiceClassificationController::class, 'update'])
        ->whereNumber('invoice')->name('invoices.classify.update');
    Route::post('/invoices/{invoice}/provision', [PolizaController::class, 'provision'])
        ->whereNumber('invoice')->name('invoices.provision');
    Route::post('/invoices/{invoice}/cobro', [PolizaController::class, 'cobro'])
        ->whereNumber('invoice')->name('invoices.cobro');
    Route::get('/invoices/{invoice}/cobro-candidates', [PolizaController::class, 'cobroCandidates'])
        ->whereNumber('invoice')->name('invoices.cobro.candidates');

    // Bank statements (Phase 2) — AI extraction + balance gate
    Route::get('/statements', [StatementController::class, 'index'])->name('statements.index');
    Route::post('/statements/upload', [StatementController::class, 'upload'])->name('statements.upload');
    Route::get('/statements/{statement}/status', [StatementController::class, 'status'])->name('statements.status');
    Route::get('/statements/{statement}', [StatementController::class, 'show'])->name('statements.show');
    Route::post('/statements/{statement}/reextract', [StatementController::class, 'reextract'])->name('statements.reextract');
    Route::delete('/statements/{statement}', [StatementController::class, 'destroy'])->name('statements.destroy');

    // Reconciliation (Phase 3) — the matching engine + review UI
    Route::get('/reconciliation', [ReconciliationController::class, 'index'])->name('reconciliation.index');
    Route::post('/reconciliation/run', [ReconciliationController::class, 'run'])->name('reconciliation.run');
    Route::post('/reconciliation/matches/{match}/confirm', [ReconciliationController::class, 'confirm'])->name('reconciliation.confirm');
    Route::post('/reconciliation/matches/{match}/reject', [ReconciliationController::class, 'reject'])->name('reconciliation.reject');
    Route::post('/reconciliation/link', [ReconciliationController::class, 'link'])->name('reconciliation.link');
    Route::post('/reconciliation/movements/{movement}/account', [ReconciliationController::class, 'assignAccount'])->name('reconciliation.account');
    Route::get('/reconciliation/questions', [ReconciliationController::class, 'questions'])->name('reconciliation.questions');

    // Calendario de actividades — per-client, per-period semáforo board
    Route::get('/calendario', [ActivityCalendarController::class, 'index'])->name('calendario.index');
    Route::put('/calendario/{activityKey}/status', [ActivityCalendarController::class, 'updateStatus'])->name('calendario.status');
    Route::put('/calendario/{activityKey}/toggle', [ActivityCalendarController::class, 'toggleEnabled'])->name('calendario.toggle');

    // Reports (Phase 4)
    Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
    Route::get('/reports/polizas', [ReportController::class, 'polizas'])->name('reports.polizas');
    Route::get('/reports/income-expense', [ReportController::class, 'incomeExpense'])->name('reports.income_expense');
    Route::get('/reports/polizas/export', [ReportController::class, 'exportPolizas'])->name('reports.polizas.export');
    Route::get('/reports/income-expense/export', [ReportController::class, 'exportIncomeExpense'])->name('reports.income_expense.export');
    Route::get('/reports/balanza', [ReportController::class, 'balanza'])->name('reports.balanza');
    Route::get('/reports/balanza/export', [ReportController::class, 'exportBalanza'])->name('reports.balanza.export');

    // Contabilidad electrónica (Phase 5) — SAT XML generation
    Route::get('/contabilidad', [ContabilidadController::class, 'index'])->name('contabilidad.index');
    Route::get('/contabilidad/preview/{type}', [ContabilidadController::class, 'preview'])->name('contabilidad.preview');
    Route::get('/contabilidad/download/{type}', [ContabilidadController::class, 'download'])->name('contabilidad.download');
    Route::get('/contabilidad/zip', [ContabilidadController::class, 'downloadZip'])->name('contabilidad.zip');

    // SAT Descarga Masiva (Phase 6) — e.firma credentials + automated CFDI download
    Route::get('/sat', [SatController::class, 'index'])->name('sat.index');
    Route::post('/sat/clients/{client}/credential', [SatController::class, 'storeCredential'])->name('sat.credential.store');
    Route::delete('/sat/clients/{client}/credential', [SatController::class, 'destroyCredential'])->name('sat.credential.destroy');
    Route::post('/sat/clients/{client}/download', [SatController::class, 'requestDownload'])->name('sat.download.request');
    Route::get('/sat/requests/{satRequest}/status', [SatController::class, 'status'])->name('sat.request.status');

    Route::get('/accounts', [AccountController::class, 'index'])->name('accounts.index');
    Route::post('/accounts/import', [AccountController::class, 'import'])->name('accounts.import');
    Route::get('/accounts/next-code', [AccountController::class, 'nextCode'])->name('accounts.next-code');
    Route::post('/accounts/import-saldos/preview', [AccountController::class, 'importSaldosPreview'])->name('accounts.import-saldos.preview');
    Route::post('/accounts/import-saldos/commit', [AccountController::class, 'importSaldosCommit'])->name('accounts.import-saldos.commit');
    Route::post('/accounts/bulk-toggle', [AccountController::class, 'bulkToggle'])->name('accounts.bulk-toggle');
    Route::post('/accounts/{account}/toggle', [AccountController::class, 'toggle'])->name('accounts.toggle');
    Route::put('/accounts/{account}', [AccountController::class, 'update'])->name('accounts.update');

    Route::get('/catalogo-global', [GlobalCatalogController::class, 'index'])->name('catalog.index');
    Route::post('/catalogo-global/import', [GlobalCatalogController::class, 'import'])->name('catalog.import');

    Route::post('/preferences', [PreferenceController::class, 'update'])->name('preferences.update');

    Route::get('/context/clients', [ContextController::class, 'clients'])->name('context.clients');
    Route::get('/context/periods/{client}', [ContextController::class, 'periods'])->name('context.periods');
    Route::post('/context/switch', [ContextController::class, 'switch'])->name('context.switch');
    Route::post('/context/switch-period', [ContextController::class, 'switchPeriod'])->name('context.switch_period');

    Route::post('/accounts', [AccountController::class, 'store'])->name('accounts.store');
    Route::post('/catalogo-global/accounts', [GlobalCatalogController::class, 'store'])->name('catalog.store');
    Route::get('/provision-ingresos', [\App\Http\Controllers\ProvisionIngresosController::class, 'index'])
        ->name('provision-ingresos.index');

    Route::get('/calendario/solicitud/form', [\App\Http\Controllers\ActivityCalendarController::class, 'solicitudForm'])->name('calendario.solicitud.form');
    Route::post('/calendario/solicitud/send', [\App\Http\Controllers\ActivityCalendarController::class, 'sendSolicitud'])->name('calendario.solicitud.send');
    Route::get('/calendario/expediente/preview', [\App\Http\Controllers\ActivityCalendarController::class, 'expedientePreview'])->name('calendario.expediente.preview');
    Route::post('/calendario/expediente/send', [\App\Http\Controllers\ActivityCalendarController::class, 'sendExpediente'])->name('calendario.expediente.send');
    Route::post('/calendario/{activityKey}/upload', [\App\Http\Controllers\ActivityCalendarController::class, 'upload'])->name('calendario.upload');
    Route::get('/calendario/{activityKey}/document', [\App\Http\Controllers\ActivityCalendarController::class, 'document'])->name('calendario.document');
    Route::get('/asientos', [\App\Http\Controllers\PolizaSummaryController::class, 'index'])->name('asientos.index');
    // Manual capture (pólizas de diario). Declared before the {poliza} wildcard
    // so '/asientos/nueva' isn't captured as a póliza id.
    Route::get('/asientos/nueva', [\App\Http\Controllers\PolizaManualController::class, 'create'])->name('asientos.create');
    Route::post('/asientos', [\App\Http\Controllers\PolizaManualController::class, 'store'])->name('asientos.store');
    Route::get('/asientos/{poliza}/editar', [\App\Http\Controllers\PolizaManualController::class, 'edit'])->name('asientos.edit');
    Route::get('/asientos/{poliza}/pdf', [\App\Http\Controllers\PolizaManualController::class, 'pdf'])->name('asientos.pdf');
    Route::put('/asientos/{poliza}', [\App\Http\Controllers\PolizaManualController::class, 'update'])->name('asientos.update');
    Route::post('/asientos/{poliza}/cancelar', [\App\Http\Controllers\PolizaManualController::class, 'cancel'])->name('asientos.cancelar');
    Route::delete('/asientos/{poliza}', [\App\Http\Controllers\PolizaManualController::class, 'destroy'])->name('asientos.destroy');
    Route::get('/asientos/{poliza}', [\App\Http\Controllers\PolizaSummaryController::class, 'show'])->name('asientos.show');


    // KEEP (the wide table's Provisión/Pago buttons hit these):
    Route::post('/provision-egresos/{invoice}/provision', [ProvisionEgresosController::class, 'provision'])->name('provision-egresos.provision');
    Route::post('/provision-egresos/{invoice}/pago', [ProvisionEgresosController::class, 'pago'])->name('provision-egresos.pago');
});
