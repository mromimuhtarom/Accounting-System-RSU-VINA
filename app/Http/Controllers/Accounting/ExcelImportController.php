<?php

namespace App\Http\Controllers\Accounting;

use App\Http\Controllers\Controller;
use App\Models\Expense;
use App\Models\Receipt;
use App\Services\AutomaticJournalService;
use App\Services\InsuranceExcel;
use App\Services\SmartExcelImport;
use App\Support\ListNavigation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ExcelImportController extends Controller
{
    private const PREVIEW_PER_PAGE = 20;
    private const EXPENSE_DRAFT_HOURS = 24;

    public function handle(Request $request, string $module, SmartExcelImport $service)
    {
        abort_unless(in_array($module, ['receipts', 'expenses', 'referrals'], true), 404);
        $scope = $request->routeIs('insurance.receipts.*') ? 'insurance' : ($request->routeIs('cashier.*') ? 'cashier' : 'accounting');
        abort_if($scope === 'insurance' && $module !== 'receipts', 403);
        $returnRoute = $module === 'referrals' ? 'accounting.referrals.index' : match ($scope) {
            'insurance' => 'insurance.receipts.index',
            'cashier' => $module === 'receipts' ? 'cashier.receipts.index' : 'cashier.expenses.index',
            default => $module === 'receipts' ? 'accounting.receipts.index' : 'accounting.pengeluaran.index',
        };
        $paged = $module !== 'referrals';
        $fields = $service->fields($module);
        if ($request->isMethod('get') && $request->boolean('template')) {
            if ($module !== 'referrals' && !$request->boolean('flat')) {
                return $service->groupedTemplate($module);
            }
            return InsuranceExcel::download('template-'.$module.'.xlsx', array_keys($fields), [], 'Template Import: isi mulai baris 5; master menggunakan ID, kode, atau nama.');
        }
        $preview = [];
        $rows = [];
        $headers = [];
        $mapping = [];
        $overrides = [];
        $token = null;
        $result = null;
        $importBusy = false;
        $sources = $ignoredSheets = [];
        $defaults = [];
        $visiblePreview = $skipped = [];
        $masters = [];
        $previewPage = $lastPreviewPage = 1;
        $store = Cache::store('file');
        $draftKey = $module === 'expenses' ? "excel-import-draft:{$scope}:".$request->user()->id : null;
        $draftToken = $draftKey && $request->isMethod('get') ? $store->get($draftKey) : null;
        if ($draftKey && $request->isMethod('get') && $request->boolean('resume')) {
            $batch = $draftToken ? $store->get('excel-import:'.$draftToken) : null;
            if (!$batch || $batch['user'] !== $request->user()->id || $batch['module'] !== $module || ($batch['scope'] ?? null) !== $scope) {
                return redirect()->to($request->fullUrlWithoutQuery('resume'))->with('import_notice', 'Draf impor tidak tersedia atau sudah kedaluwarsa. Silakan unggah Excel kembali.');
            }
            if (ListNavigation::context() === null && isset($batch['listContext'])) {
                $request->query->set('_list', $batch['listContext']);
            }
            $action = 'resume';
            $token = $draftToken;
            $rows = $batch['rows'];
            $headers = $batch['headers'];
            $mapping = $batch['mapping'];
            $sources = $batch['sources'] ?? [];
            $ignoredSheets = $batch['ignoredSheets'] ?? [];
            $defaults = $batch['defaults'] ?? [];
            $overrides = $batch['overrides'] ?? [];
            $skipped = $batch['skipped'] ?? [];
            $previewPage = $batch['previewPage'] ?? 1;
        } elseif ($request->isMethod('post')) {
            $action = $request->validate(['action' => 'required|in:upload,preview,page,confirm'])['action'];
            abort_if($action === 'page' && !$paged, 422);
            if ($action === 'upload') {
                $options = $request->validate([
                    'file' => 'required|file|extensions:xlsx,xls|max:10240',
                    'header_row' => 'nullable|integer|min:1|max:30',
                    'worksheet' => 'nullable|string|max:31',
                    'default_payment' => 'nullable|in:CASH,TRANSFER,QRIS,CARD',
                    'default_bank' => 'nullable|integer',
                ]);
                $grouped = null;
                $path = $options['file']->getRealPath();
                if ($module === 'expenses') {
                    $defaults = [
                        'payment_method' => $options['default_payment'] ?? null,
                        'cash_bank_account_id' => $options['default_bank'] ?? null,
                    ];
                }
                if ($module !== 'referrals' && !$request->filled('header_row')) {
                    $sheets = $service->read($path, multiple: true, sheet: $options['worksheet'] ?? null);
                    $grouped = $service->groupedRows($sheets, $module);
                    $all = reset($sheets);
                } else {
                    $all = $service->read($path, sheet: $options['worksheet'] ?? null);
                }
                $headerIndex = $request->filled('header_row') ? $request->integer('header_row') - 1 : 0;
                if (!$grouped && ! $request->filled('header_row')) {
                    $best = 0;
                    foreach (array_slice($all, 0, 30, true) as $i => $candidate) {
                        $score = count($service->mapping($candidate, $module));
                        if ($score > $best) {
                            $best = $score;
                            $headerIndex = $i;
                        }
                    }
                }
                $headers = $grouped['headers'] ?? $all[$headerIndex] ?? [];
                $rows = $grouped['rows'] ?? array_slice($all, $headerIndex + 1, null, true);
                $sources = $grouped['sources'] ?? [];
                $ignoredSheets = $grouped['ignoredSheets'] ?? [];
                if (count($rows) > SmartExcelImport::MAX_ROWS || ! $headers || ! $rows) {
                    throw ValidationException::withMessages(['file' => 'File kosong atau melebihi 5.000 baris.']);
                }
                $mapping = $service->infer($headers, $rows, $module);
                $token = (string) Str::uuid();
                $batch = ['user' => $request->user()->id, 'module' => $module, 'scope' => $scope, 'rows' => $rows, 'headers' => $headers, 'mapping' => $mapping, 'sources' => $sources, 'ignoredSheets' => $ignoredSheets, 'defaults' => $defaults,
                    'listContext' => ListNavigation::context()];
            } else {
                // Keep large previews below PHP's max_input_vars limit.
                foreach (['overrides', 'skip'] as $field) {
                    if ($request->filled($field.'_json')) {
                        $decoded = json_decode($request->input($field.'_json'), true);
                        abort_unless(is_array($decoded), 422, 'Data koreksi tidak valid.');
                        $request->merge([$field => $decoded]);
                    }
                }
                $request->validate([
                    'token' => 'required|uuid',
                    'mapping' => 'required|array',
                    'mapping.*' => 'nullable|string',
                    'overrides' => 'nullable|array',
                    'overrides.*' => 'array',
                    'overrides.*.*' => Rule::forEach(function ($value, $attribute) use ($module) {
                        $field = Str::afterLast($attribute, '.');
                        return match (true) {
                            $module === 'receipts' && $field === 'service_type' => ['nullable', 'string', Rule::in(array_keys(Receipt::SERVICE_TYPES))],
                            $module !== 'referrals' && !in_array($field, ['chart_account_id', 'cash_bank_account_id', 'guarantor_id'], true) => ['nullable', 'string', 'max:2000'],
                            default => ['nullable', 'integer'],
                        };
                    }),
                    'skip' => 'nullable|array',
                    'skip.*' => 'integer',
                    'preview_from' => 'nullable|integer|between:1,250',
                    'preview_page' => 'nullable|integer|between:1,250',
                ]);
                $token = $request->string('token')->toString();
                $batch = $store->get('excel-import:'.$token);
                abort_unless($batch && $batch['user'] === $request->user()->id && $batch['module'] === $module && ($batch['scope'] ?? null) === $scope, 419, 'Sesi impor kedaluwarsa. Unggah kembali.');
                if (ListNavigation::context() === null && isset($batch['listContext'])) {
                    $request->query->set('_list', $batch['listContext']);
                }
                $rows = $batch['rows'];
                $headers = $batch['headers'];
                $sources = $batch['sources'] ?? [];
                $ignoredSheets = $batch['ignoredSheets'] ?? [];
                $defaults = $batch['defaults'] ?? [];
                $mapping = $request->input('mapping', []);
                $overrides = $request->input('overrides') ?? [];
                $skipped = $request->input('skip') ?? [];
                if ($paged) {
                    if ($request->filled('preview_from')) {
                        $visible = array_slice($batch['preview'] ?? [], ($request->integer('preview_from') - 1) * self::PREVIEW_PER_PAGE,
                            self::PREVIEW_PER_PAGE, true);
                        $overrides = array_intersect_key($overrides, $visible);
                        $skipped = array_values(array_unique(array_merge(
                            array_diff($batch['skipped'] ?? [], array_keys($visible)),
                            array_intersect($skipped, array_keys($visible)),
                        )));
                    }
                    $overrides = array_replace_recursive($batch['overrides'] ?? [], $overrides);
                }
                $signature = $this->signature($mapping, $overrides, $paged);
                if ($action === 'confirm') {
                    // Only confirm the exact server-side preview reviewed by this user.
                    abort_unless(($batch['signature'] ?? null) === $signature, 422, 'Mapping berubah. Jalankan preview kembali.');
                    $result = $this->tryImportWrite(function () use ($store, $token, $request, $service, $module, $rows, $mapping, $overrides, $defaults, $skipped, $draftKey, $sources) {
                        abort_unless($store->has('excel-import:'.$token), 419);
                        $result = ['success' => 0, 'failed' => 0, 'skipped' => 0];
                        try {
                            DB::transaction(function () use (&$result, $service, $module, $rows, $mapping, $overrides, $request, $defaults, $skipped, $sources) {
                                $checked = $service->preview($rows, $mapping, $module, $request, $overrides, $defaults, $sources, skipped: $skipped);
                                $skip = array_fill_keys($skipped, true);
                                foreach ($checked as $i => $row) {
                                    if (isset($skip[$i]) || $row['status'] === 'Duplicate') {
                                        $result['skipped']++;

                                        continue;
                                    }
                                    if ($row['status'] === 'Error') {
                                        $result['failed']++;

                                        continue;
                                    }
                                    $data = $row['data'];
                                    if ($module === 'referrals' && $service->duplicateReferral($data)) {
                                        $result['skipped']++;

                                        continue;
                                    }
                                    $data['status'] = 'ACTIVE';
                                    if ($module === 'receipts') {
                                        $data['transaction_no'] = $data['transaction_no'] ?? 'RCV-IMP-'.Str::uuid();
                                        $data['cashier_id'] = $request->user()->id;
                                        $record = Receipt::create($data);
                                        app(AutomaticJournalService::class)->receipt($record, $request->user()->id);
                                    } elseif ($module === 'referrals') {
                                        $referralRequest = Request::create('/accounting/referrals', 'POST', $data);
                                        $referralRequest->setUserResolver(fn () => $request->user());
                                        app(ReferralExpenseController::class)->store($referralRequest);
                                    } else {
                                        $data['expense_no'] = $data['expense_no'] ?? 'EXP-IMP-'.Str::uuid();
                                        $data['expense_type'] = 'GENERAL';
                                        $data['created_by'] = $request->user()->id;
                                        Expense::create($data);
                                    }
                                    $result['success']++;
                                }
                            });
                        } catch (\Throwable $e) {
                            report($e);
                            throw ValidationException::withMessages(['import' => 'Import dibatalkan seluruhnya; tidak ada transaksi tersimpan. Periksa pemetaan dan coba kembali.']);
                        }
                        $store->forget('excel-import:'.$token);
                        if ($draftKey && $store->get($draftKey) === $token) {
                            $store->forget($draftKey);
                        }

                        return $result;
                    });
                    if ($result === null) {
                        $importBusy = true;
                        $action = 'busy';
                    }
                }
            }
        }
        if ($result !== null && ListNavigation::context() !== null) {
            $message = sprintf('Impor selesai. %d tersimpan, %d gagal validasi, %d dilewati atau duplikat.',
                $result['success'], $result['failed'], $result['skipped']);

            return ListNavigation::redirect($returnRoute)->with($result['failed'] ? 'import_warning' : 'success', $message);
        }

        if ($token && !$result) {
            $masters = $service->masters($module);
            $signature ??= $this->signature($mapping, $overrides, $paged);
            $preview = in_array($action, ['page', 'resume', 'busy'], true) && ($batch['signature'] ?? null) === $signature && isset($batch['preview']) && ($module !== 'receipts' || ($batch['skipped'] ?? []) === $skipped)
                ? $batch['preview']
                : $service->preview($rows, $mapping, $module, $request, $overrides, $defaults, $sources, $masters, $skipped);
            $batch['signature'] = $signature;
            $visiblePreview = $preview;
            $expiry = now()->addMinutes(30);
            if ($paged) {
                $batch['preview'] = $preview;
                $batch['mapping'] = $mapping;
                $batch['overrides'] = $overrides;
                $batch['skipped'] = $skipped;
                $lastPreviewPage = max(1, (int) ceil(count($preview) / self::PREVIEW_PER_PAGE));
                $previewPage = max(1, min($lastPreviewPage, $request->integer('preview_page', $request->integer('preview_from', $previewPage))));
                $batch['previewPage'] = $previewPage;
                $visiblePreview = array_slice($preview, ($previewPage - 1) * self::PREVIEW_PER_PAGE, self::PREVIEW_PER_PAGE, true);
            }
            if ($draftKey) {
                $expiry = now()->addHours(self::EXPENSE_DRAFT_HOURS);
            }
            if (!in_array($action, ['resume', 'busy'], true)) {
                $store->put('excel-import:'.$token, $batch, $expiry);
                if ($draftKey) {
                    $store->put($draftKey, $token, $expiry);
                }
            }
        } elseif (!$result && $module === 'expenses') {
            $masters = $service->masters($module);
        }

        return response()->view('accounting.imports.excel', compact('module', 'fields', 'headers', 'mapping', 'preview', 'token', 'result', 'overrides', 'returnRoute', 'sources', 'ignoredSheets', 'visiblePreview', 'previewPage', 'lastPreviewPage', 'skipped', 'draftToken', 'masters', 'importBusy'), $importBusy ? 409 : 200);
    }

    private function tryImportWrite(callable $write): ?array
    {
        // The OS releases this lock when the worker closes the file or exits.
        $handle = @fopen(storage_path('framework/cache/excel-import-write.lock'), 'c');
        if ($handle === false) {
            report(new \RuntimeException('File kunci konfirmasi impor Excel tidak dapat dibuka.'));

            return null;
        }

        try {
            if (!flock($handle, LOCK_EX | LOCK_NB)) {
                return null;
            }

            return $write();
        } finally {
            fclose($handle);
        }
    }

    private function signature(array $mapping, array $overrides, bool $preserveEmpty): string
    {
        $mapping = array_filter($mapping, fn ($v) => $v !== null && $v !== '');
        foreach ($overrides as $i => $values) {
            $overrides[$i] = $preserveEmpty ? $values : array_filter($values, fn ($v) => $v !== null && $v !== '');
            ksort($overrides[$i]);
        }
        $overrides = array_filter($overrides);
        ksort($mapping);
        ksort($overrides);

        return hash('sha256',json_encode([$mapping, $overrides]));
    }
}
