<?php

namespace App\Services;

use App\Models\Setting;
use Carbon\CarbonImmutable;
use Google\Client;
use Google\Service\Sheets;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class CustomerDebtSheetService
{
    public const PAYMENT_TABS = ['Dongtienhoatdong', 'TKCNMBBDUE', 'TKCTVCB', 'TKCTBIDV', 'TKCTVPB'];

    public const SETTLEMENT_TABS = ['nhatkybanhang', ...self::PAYMENT_TABS];

    public const PAYMENT_SHEET_IDS = ['nhatkybanhang' => 438108508, 'Dongtienhoatdong' => 241453650, 'TKCNMBBDUE' => 612096373, 'TKCTVCB' => 940352522, 'TKCTBIDV' => 1358852522, 'TKCTVPB' => 46388864];

    private const FILE = 'customer-debt/snapshot.json';

    private const PENDING_FILE = 'customer-debt/pending-google-update.json';

    public function snapshot(): ?array
    {
        $disk = Storage::disk('local');

        if (! $disk->exists(self::FILE)) {
            return null;
        }

        $snapshot = json_decode($disk->get(self::FILE), true, 512, JSON_THROW_ON_ERROR);
        $decisions = $this->purchaseReviewDecisions();
        $buckets = [];
        foreach ($snapshot['entries'] as $index => $entry) {
            if ($entry['type'] === 'sale' && ($entry['source_sheet'] ?? '') === 'nhatkybanhang') {
                $signature = hash('sha256', json_encode([
                    $entry['date'], $this->normalize($entry['code']), $this->customerName($entry['name']),
                    $this->normalize($entry['note'] ?? ''), $entry['amount'], $entry['gift'] ?? 0,
                    $entry['inline_payment'] ?? 0, $entry['order_code'] ?? '', $this->normalize($entry['sale_name'] ?? ''),
                    $entry['gift_note'] ?? '', $entry['phone'] ?? '', $entry['address'] ?? '', $entry['delivery_time'] ?? '',
                    $entry['sale_details'] ?? [],
                ], JSON_THROW_ON_ERROR));
                $buckets[$signature][$index] = $entry['row'];
            }
        }
        foreach ($buckets as $signature => $rows) {
            if (count($rows) < 2) {
                continue;
            }
            foreach ($rows as $index => $row) {
                $id = hash('sha256', ($snapshot['spreadsheet_id'] ?? '').'|'.($snapshot['source'] ?? '').'|'.$signature.'|'.$row);
                $snapshot['entries'][$index]['purchase_review'] = ['id' => $id, 'status' => $decisions[$id]['status'] ?? 'pending'];
            }
        }

        return $snapshot;
    }

    private function purchaseReviewDecisions(): array
    {
        $disk = Storage::disk('local');
        $file = 'customer-debt/purchase-reviews.json';

        return $disk->exists($file) ? json_decode($disk->get($file), true, 512, JSON_THROW_ON_ERROR) : [];
    }

    public function reviewPurchase(string $id, string $status, int $userId): void
    {
        Cache::lock('customer-debt-load', 60)->block(5, function () use ($id, $status, $userId) {
            $entries = $this->snapshot()['entries'] ?? [];
            abort_unless(collect($entries)->contains(fn ($entry) => ($entry['purchase_review']['id'] ?? null) === $id), 409, 'Dòng mua đã thay đổi. Vui lòng tải lại.');
            $decisions = $this->purchaseReviewDecisions();
            $decisions[$id] = ['status' => $status, 'user_id' => $userId, 'reviewed_at' => now()->toIso8601String()];
            $disk = Storage::disk('local');
            $temporary = 'customer-debt/'.Str::uuid().'.tmp';
            try {
                if (! $disk->put($temporary, json_encode($decisions, JSON_THROW_ON_ERROR))
                    || ! rename($disk->path($temporary), $disk->path('customer-debt/purchase-reviews.json'))) {
                    throw new RuntimeException('Không lưu được quyết định duyệt dòng mua.');
                }
            } finally {
                $disk->delete($temporary);
            }
        });
    }

    public function save(array $sales, array $payments, ?int $userId, string $source, ?array $bankPayments = null, array $additionalPayments = [], ?array $cashflowLedgers = null): array
    {
        $data = $this->parseSnapshot($sales, $payments, $userId, $source, $bankPayments, $additionalPayments);

        return $this->saveSnapshot($data, $cashflowLedgers);
    }

    private function saveSnapshot(array $data, ?array $cashflowLedgers): array
    {
        return Cache::lock('customer-debt-load', 60)->block(5, function () use ($data, $cashflowLedgers) {
            $disk = Storage::disk('local');
            $previous = $this->snapshot() ?? [];
            foreach ($previous['entries'] ?? [] as $index => $entry) {
                unset($previous['entries'][$index]['purchase_review']);
            }
            $previous = $this->withPaymentGroupKeys($previous);
            foreach (['google_review_file', 'applied_google_update'] as $key) {
                if (! array_key_exists($key, $data) && array_key_exists($key, $previous)) {
                    $data[$key] = $previous[$key];
                }
            }
            if ($cashflowLedgers !== null) {
                $data['cashflow_ledgers'] = $cashflowLedgers;
                $data['cashflow_loaded_at'] = $data['loaded_at'];
            } elseif (isset($previous['cashflow_ledgers'])) {
                $data['cashflow_ledgers'] = $previous['cashflow_ledgers'];
                $data['cashflow_loaded_at'] = $previous['cashflow_loaded_at'];
            }
            $data = $this->withPaymentGroupKeys($data);
            $batchId = (string) Str::uuid();
            $tracked = app(CustomerPaymentSyncService::class)->track($previous, $data, $batchId, $data['loaded_at']);
            $data = $tracked['snapshot'];
            $data['payment_syncs'] = array_merge([$tracked['batch']['summary']], $previous['payment_syncs'] ?? []);
            $folder = 'customer-debt/payment-updates';
            if (! is_dir($disk->path($folder))) {
                $disk->makeDirectory($folder);
                chmod($disk->path($folder), 02770);
            }
            $archive = $folder.'/'.$batchId.'.json';
            $archiveTemporary = $folder.'/'.Str::uuid().'.tmp';
            $temporary = 'customer-debt/'.Str::uuid().'.json';
            try {
                if (! $disk->put($archiveTemporary, json_encode($tracked['batch'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))) {
                    throw new RuntimeException('Không lưu được nhật ký thanh toán.');
                }
                chmod($disk->path($archiveTemporary), 0660);
                if (! rename($disk->path($archiveTemporary), $disk->path($archive))) {
                    throw new RuntimeException('Không lưu được nhật ký thanh toán.');
                }
                if (! $disk->put($temporary, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))) {
                    throw new RuntimeException('Không lưu được bản dữ liệu công nợ mới.');
                }
                chmod($disk->path($temporary), 0660);
                if ($cashflowLedgers !== null) {
                    \Illuminate\Support\Facades\DB::transaction(fn () => app(GoogleSheetCashflowService::class)->registerAccounts($cashflowLedgers));
                }
                // The snapshot is the commit marker: only referenced archives are visible to users.
                if (! rename($disk->path($temporary), $disk->path(self::FILE))) {
                    throw new RuntimeException('Không lưu được dữ liệu công nợ.');
                }
            } catch (\Throwable $e) {
                $disk->delete([$archiveTemporary, $archive, $temporary]);
                throw $e;
            }

            return $tracked['batch']['summary'];
        });
    }

    public function parseSnapshot(array $sales, array $payments, ?int $userId, string $source, ?array $bankPayments = null, array $additionalPayments = [], ?array &$rowErrors = null): array
    {
        // Validate every supplied tab before atomically replacing the complete snapshot.
        $issues = [];
        $saleEntries = $this->parse($sales, 'sale', $issues, rowErrors: $rowErrors);
        $entries = $saleEntries;
        foreach ($saleEntries as $sale) {
            if (($sale['inline_payment'] ?? 0) != 0) {
                $entries[] = array_replace($sale, ['type' => 'payment', 'amount' => $sale['inline_payment'], 'gift' => 0, 'gift_note' => '', 'note' => 'Thanh toán tại bán hàng'.($sale['note'] !== '' ? ' · '.$sale['note'] : '')]);
            }
        }
        $entries = array_merge($entries, $this->parse($payments, 'payment', $issues, 'Dongtienhoatdong', $rowErrors));
        $paymentTabs = ['nhatkybanhang', 'Dongtienhoatdong'];
        $bankTabs = $bankPayments === null ? [] : ['TKCNMBBDUE' => $bankPayments];
        foreach ($additionalPayments as $tab => $values) {
            if (! in_array($tab, array_slice(self::PAYMENT_TABS, 2), true) || ! is_array($values)) {
                throw new RuntimeException('Tab thanh toán không hợp lệ: '.$tab);
            }
            $bankTabs[$tab] = $values;
        }
        foreach ($bankTabs as $tab => $values) {
            $entries = array_merge($entries, $this->parse($values, 'payment', $issues, $tab, $rowErrors));
            $paymentTabs[] = $tab;
        }
        return ['entries' => $entries, 'gift_note_count' => count(array_filter($entries, fn ($entry) => ($entry['gift_note'] ?? '') !== '')), 'issues' => $issues, 'spreadsheet_id' => config('services.google_sheets.debt_spreadsheet_id'), 'loaded_at' => now()->toIso8601String(), 'loaded_by' => $userId, 'source' => $source, 'payment_tabs' => $paymentTabs];
    }

    /** Positional tabs from fetch/workbook: sales, then PAYMENT_TABS in order. */
    public function saveTabs(array $tabs, ?int $userId, string $source): array
    {
        if ($source !== 'google') {
            return $this->storeTabs($tabs, $userId, $source);
        }

        return Cache::lock('customer-debt-google-review', 180)->block(5, function () use ($tabs, $userId) {
            return $this->storeTabs($tabs, $userId, 'google', $this->pendingGoogleBatch());
        });
    }

    public function pendingGoogleRows(?array $snapshot): array
    {
        $batch = $this->pendingGoogleBatch($snapshot);
        $rows = [];
        foreach ($batch['errors'] ?? [] as $key => $error) {
            $index = array_search($error['tab'], self::SETTLEMENT_TABS, true);
            $rows[$key] = $error + ['cells' => $batch['tabs'][$index][$error['row'] - 1]];
        }

        return ['id' => $batch['id'] ?? null, 'rows' => $rows];
    }

    public function applyGoogleRow(string $batchId, string $key, array $values, int $userId): array
    {
        return Cache::lock('customer-debt-google-review', 180)->block(5, function () use ($batchId, $key, $values, $userId) {
            $batch = $this->pendingGoogleBatch();
            $error = $batch['errors'][$key] ?? null;
            if (($batch['id'] ?? null) !== $batchId || $error === null) {
                throw new RuntimeException('Dòng này đã được xử lý. Vui lòng tải lại danh sách.');
            }
            if (array_diff_key($error['fields'], $values) || array_diff_key($values, $error['fields'])) {
                throw new RuntimeException('Dữ liệu sửa không khớp với các cột của dòng đang chờ.');
            }

            $index = array_search($error['tab'], self::SETTLEMENT_TABS, true);
            $row = $error['row'] - 1;
            $batch['tabs'][$index][$row] = array_replace($batch['tabs'][$index][$row], $values);

            return $this->storeTabs($batch['tabs'], $userId, 'google', $batch, $key);
        });
    }

    private function pendingGoogleBatch(?array $snapshot = null): ?array
    {
        $snapshot ??= $this->snapshot();
        $file = array_key_exists('google_review_file', $snapshot ?? [])
            ? ($snapshot['google_review_file'] ?? null)
            : self::PENDING_FILE;
        $disk = Storage::disk('local');
        if ($file === null || ! $disk->exists($file) || ($contents = $disk->get($file)) === null) {
            return null;
        }
        $batch = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);

        return ($snapshot['applied_google_update'] ?? null) === $batch['id'] ? null : $batch + ['file' => $file];
    }

    private function storeTabs(array $tabs, ?int $userId, string $source, ?array $previousReview = null, ?string $editedKey = null): array
    {
        $pending = [];
        foreach ($previousReview['errors'] ?? [] as $key => $issue) {
            $pos = array_search($issue['tab'], self::SETTLEMENT_TABS, true);
            $row = $issue['row'] - 1;
            if ($key !== $editedKey && ($tabs[$pos][$row] ?? null) === $previousReview['tabs'][$pos][$row]) {
                $pending[$key] = $issue;
            }
        }

        do {
            $working = $tabs;
            foreach ($pending as $issue) {
                $pos = array_search($issue['tab'], self::SETTLEMENT_TABS, true);
                unset($working[$pos][$issue['row'] - 1]);
            }
            $errors = $source === 'google' ? $pending : null;
            $data = $this->parseTabs($working, $userId, $source, $errors, $ledgers);
            if ($editedKey !== null && isset($errors[$editedKey])) {
                throw new RuntimeException($errors[$editedKey]['message']);
            }
            $newRows = array_diff_key($errors ?? [], $pending);
            $pending += $newRows;
        } while ($newRows);

        if ($source !== 'google') {
            return $this->saveSnapshot($data, $ledgers);
        }

        $disk = Storage::disk('local');
        $id = (string) Str::uuid();
        $file = $pending ? 'customer-debt/google-review-'.$id.'.json' : null;
        $data['google_review_file'] = $file;
        try {
            if ($file !== null) {
                uasort($pending, fn ($a, $b) => array_search($a['tab'], self::SETTLEMENT_TABS, true) <=> array_search($b['tab'], self::SETTLEMENT_TABS, true) ?: $a['row'] <=> $b['row']);
                if (! $disk->put($file, json_encode(['id' => $id, 'tabs' => $tabs, 'errors' => $pending], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'private')
                    || ! chmod($disk->path($file), 0660)) {
                    throw new RuntimeException('Không lưu được danh sách dòng Google Sheet chờ xem xét.');
                }
            }

            $result = $this->saveSnapshot($data, $ledgers);
        } catch (\Throwable $exception) {
            if ($file !== null) {
                $disk->delete($file);
            }

            throw $exception;
        }

        if (isset($previousReview['file'])) {
            $disk->delete($previousReview['file']);
        }

        return $result + ['pending' => count($pending)];
    }

    private function parseTabs(array $tabs, ?int $userId, string $source, ?array &$errors, ?array &$ledgers): array
    {
        $additional = [];
        foreach (array_slice(self::PAYMENT_TABS, 2, null, true) as $index => $tab) {
            if (isset($tabs[$index + 1])) {
                $additional[$tab] = $tabs[$index + 1];
            }
        }

        $ledgers = $source === 'google' && count($tabs) === count(self::SETTLEMENT_TABS)
            ? app(GoogleSheetCashflowService::class)->parse(array_combine(self::PAYMENT_TABS, array_values(array_slice($tabs, 1))), $this, $errors)
            : null;

        return $this->parseSnapshot($tabs[0], $tabs[1], $userId, $source, $tabs[2] ?? null, $additional, $errors);
    }

    private function withPaymentGroupKeys(array $data): array
    {
        $keys = [];
        foreach ($this->summarize($data['entries'] ?? []) as $group) {
            foreach ($group['entries'] as $entry) {
                if (in_array($entry['type'], ['sale', 'payment'], true)) {
                    $keys[($entry['source_sheet'] ?? 'Dongtienhoatdong').'|'.$entry['row']] = ['key' => $group['key'], 'code' => $group['code']];
                }
            }
        }
        foreach ($data['entries'] ?? [] as $index => $entry) {
            if (in_array($entry['type'], ['sale', 'payment'], true)) {
                $source = $keys[($entry['source_sheet'] ?? 'Dongtienhoatdong').'|'.$entry['row']] ?? [];
                $data['entries'][$index]['customer_source_key'] = $source['key'] ?? null;
                $data['entries'][$index]['customer_source_code'] = $source['code'] ?? '';
            }
        }

        return $data;
    }

    public function paymentBatch(string $id, ?array $snapshot = null): array
    {
        $snapshot ??= $this->snapshot();
        abort_unless(collect($snapshot['payment_syncs'] ?? [])->contains('id', $id), 404);
        $path = 'customer-debt/payment-updates/'.$id.'.json';
        abort_unless(Storage::disk('local')->exists($path), 404);

        return json_decode(Storage::disk('local')->get($path), true, 512, JSON_THROW_ON_ERROR);
    }

    private function mappingPrefix(): string
    {
        return 'customer_debt_map_'.substr(hash('sha256', (string) config('services.google_sheets.debt_identity_spreadsheet_id', config('services.google_sheets.debt_spreadsheet_id'))), 0, 16).'_';
    }

    public function mappings(): array
    {
        $prefix = $this->mappingPrefix();
        $result = [];
        foreach (Setting::query()->where('key', 'like', $prefix.'%')->get(['key', 'value']) as $setting) {
            if (! str_starts_with($setting->key, $prefix)) {
                continue;
            }
            $data = json_decode($setting->value, true);
            if (isset($data['customer_id']) || ! empty($data['unlinked'])) {
                $result[substr($setting->key, strlen($prefix))] = $data;
            }
        }

        return $result;
    }

    public function mapCustomer(string $sourceKey, int $customerId, int $userId): void
    {
        Cache::lock('customer-debt-load', 60)->block(5, fn () => $this->mapCustomerWithinLock($sourceKey, $customerId, $userId));
    }

    /** Caller must hold customer-debt-load; allows customer creation and mapping in one transaction. */
    public function mapCustomerWithinLock(string $sourceKey, int $customerId, int $userId): void
    {
        $groups = $this->summarize($this->snapshot()['entries'] ?? []);
        if (! isset($groups[$sourceKey])) {
            throw new RuntimeException('Khách nguồn không còn trong bản dữ liệu hiện tại. Vui lòng tải lại trang.');
        }
        $this->mapSourceGroupWithinLock($groups[$sourceKey], $customerId, $userId);
    }

    /** Trusted source group from a server-side import preview; caller holds customer-debt-load. */
    public function mapSourceGroupWithinLock(array $group, int $customerId, int $userId): void
    {
        $existing = json_decode(Setting::get($this->mappingPrefix().$group['key'], '{}'), true) ?? [];
        $sync = array_key_exists('sync_preferences', $group) ? ['sync_fields' => $group['sync_preferences']] : array_intersect_key($existing, ['sync_fields' => true]);
        Setting::set($this->mappingPrefix().$group['key'], json_encode([
            'customer_id' => $customerId, 'mapped_by' => $userId, 'mapped_at' => now()->toIso8601String(),
            'source_name' => $group['name'], 'source_code' => $group['code'],
        ] + $sync, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        app(CustomerDebtVouchers::class)->promoteRepaymentPlan($group['key'], $customerId);
    }

    /** Caller must hold customer-debt-load. */
    public function unmapCustomerWithinLock(string $sourceKey): void
    {
        Setting::set($this->mappingPrefix().$sourceKey, json_encode(['unlinked' => true], JSON_THROW_ON_ERROR));
    }

    public function textValues(string $text): array
    {
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, str_replace("\xEF\xBB\xBF", '', $text));
        rewind($stream);
        $rows = [];
        while (($row = fgetcsv($stream, null, "\t", '"', '')) !== false) {
            $rows[] = $row;
        }
        fclose($stream);

        return $rows;
    }

    public function connectionEmail(): ?string
    {
        $path = trim((string) config('services.google_sheets.credentials'));
        if ($path === '') {
            return null;
        }
        $path = str_starts_with($path, '/') ? $path : base_path($path);
        if (! is_file($path) || ! is_readable($path)) {
            return null;
        }
        $credentials = json_decode(file_get_contents($path), true);
        $email = is_array($credentials) ? ($credentials['client_email'] ?? null) : null;

        return is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }

    public function fetchSales(): array
    {
        return $this->fetchTabs(['nhatkybanhang'])[0];
    }

    public function fetchPurchases(): array
    {
        return $this->fetchTabs(['nhatkymuahang'])[0];
    }

    public function fetch(): array
    {
        return $this->fetchTabs(array_merge(['nhatkybanhang'], array_map('strtolower', self::PAYMENT_TABS)));
    }

    public function fetchAccountingTabs(): array
    {
        return $this->fetchNamedTabs([...self::SETTLEMENT_TABS, 'nhatkymuahang'], allowMissing: true);
    }

    private function fetchTabs(array $names): array
    {
        return array_values($this->fetchNamedTabs($names));
    }

    private function fetchNamedTabs(array $names, bool $allowMissing = false): array
    {
        $sheets = $this->googleSheets();
        $id = config('services.google_sheets.debt_spreadsheet_id');
        $titles = [];
        foreach ($sheets->spreadsheets->get($id, ['fields' => 'sheets.properties.title'])->getSheets() as $sheet) {
            $title = $sheet->getProperties()->getTitle();
            $titles[str_replace(' ', '', $this->normalize($title))] = $title;
        }
        $ranges = [];
        foreach ($names as $name) {
            $title = $titles[strtolower($name)] ?? null;
            if ($title === null) {
                if ($allowMissing) {
                    continue;
                }
                throw new RuntimeException('Không tìm thấy tab '.$name.'.');
            }
            $ranges[$name] = "'".str_replace("'", "''", $title)."'!A:AZ";
        }
        if (!$ranges) {
            return [];
        }
        $values = $sheets->spreadsheets_values->batchGet($id, [
            'ranges' => array_values($ranges), 'valueRenderOption' => 'FORMATTED_VALUE',
        ])->getValueRanges();
        if (count($values ?? []) !== count($ranges)) {
            throw new RuntimeException('Google Sheet trả về thiếu vùng dữ liệu.');
        }

        return array_combine(array_keys($ranges), array_map(fn ($range) => $range->getValues() ?? [], $values));
    }

    public function fetchCustomerContacts(): array
    {
        return $this->googleSheets()->spreadsheets_values->get(
            config('services.google_sheets.customer_contacts_spreadsheet_id'),
            'TongHop!B:E',
            ['valueRenderOption' => 'FORMATTED_VALUE']
        )->getValues() ?? [];
    }

    private function googleSheets(): Sheets
    {
        $path = trim((string) config('services.google_sheets.credentials'));
        if (! $path) {
            throw new RuntimeException('Chưa cấu hình tài khoản dịch vụ Google Sheets.');
        }
        $client = new Client;
        $client->setAuthConfig(str_starts_with($path, '/') ? $path : base_path($path));
        $client->setScopes([Sheets::SPREADSHEETS_READONLY]);
        $client->setHttpClient(new \GuzzleHttp\Client(['timeout' => 30, 'connect_timeout' => 8]));
        return new Sheets($client);
    }

    public function workbook(string $path): array
    {
        $reader = new \PhpOffice\PhpSpreadsheet\Reader\Xlsx;
        // Preserve formatting so Excel dates and Vietnamese money parse like pasted cells.
        $book = $reader->load($path);
        try {
            $tabs = [];
            foreach ($book->getWorksheetIterator() as $sheet) {
                $name = str_replace(' ', '', $this->normalize($sheet->getTitle()));
                if (in_array($name, array_merge(['nhatkybanhang'], array_map('strtolower', self::PAYMENT_TABS)), true)) {
                    $tabs[$name] = $sheet->toArray('', true, true, false);
                }
            }
            if (! isset($tabs['nhatkybanhang'], $tabs['dongtienhoatdong'])) {
                throw new RuntimeException('File Excel phải có hai tab nhatkybanhang và Dongtienhoatdong.');
            }

            $result = [$tabs['nhatkybanhang'], $tabs['dongtienhoatdong']];
            foreach (array_slice(self::PAYMENT_TABS, 1, null, true) as $index => $tab) {
                if (isset($tabs[strtolower($tab)])) {
                    $result[$index + 1] = $tabs[strtolower($tab)];
                }
            }

            return $result;
        } finally {
            $book->disconnectWorksheets();
        }
    }

    public function normalize(string $value): string
    {
        return trim(preg_replace('/\s+/', ' ', strtolower(Str::ascii($value))));
    }

    public function customerName(string $value): string
    {
        return \App\Models\Customer::normalizeName($value);
    }

    public function parse(array $values, string $type, ?array &$issues = null, ?string $sourceSheet = null, ?array &$rowErrors = null): array
    {
        $aliases = [
            'date' => ['ngay', 'ngay thang', 'ngay giao dich', 'date'],
            'order_code' => $type === 'sale' ? ['ma don', 'ma don hang', 'so don hang', 'order code', 'ma bill'] : [],
            'code' => ['ma kh', 'ma khach hang', 'customer code'],
            'name' => ['khach hang', 'ten khach hang', 'ten kh', 'ten kh/ncc', 'ten cong ty', 'company name', 'customer'],
            'quantity' => $type === 'sale' ? ['sl', 'so luong'] : [],
            'unit_weight' => $type === 'sale' ? ['kg/con'] : [],
            'total_quantity' => $type === 'sale' ? ['tong'] : [],
            'unit_price' => $type === 'sale' ? ['don gia'] : [],
            'sale_name' => ['nvkd', 'sale', 'nhan vien kinh doanh'],
            'phone' => ['sdt', 'so dien thoai', 'dien thoai', 'phone'],
            'address' => ['dia chi', 'address'],
            'delivery_time' => ['gio giao', 'gio giao hang', 'thoi gian giao', 'thoi gian giao hang', 'delivery time'],
            'amount' => $type === 'sale' ? ['tong tien', 'thanh tien', 'amount'] : ['tien thu', 'so tien thu', 'thu'],
            'gift' => ['tang', 'tien tang'],
            'inline_payment' => $type === 'sale' ? ['thanh toan', 'da thanh toan'] : [],
            'category' => in_array($sourceSheet, array_slice(self::PAYMENT_TABS, 1), true) ? ['loai', 'code'] : ['loai'],
            'direction' => ['loai giao dich', 'thu chi', 'thu/chi'],
            'generic_amount' => ['so tien', 'amount'],
            'note' => ['noi dung', 'dien giai', 'ghi chu', 'san pham', 'dvt'],
        ];
        $headers = null;
        $tab = $sourceSheet ?? ($type === 'sale' ? 'nhatkybanhang' : 'Dongtienhoatdong');
        $carry = [];
        $entries = [];
        foreach ($values as $index => $cells) {
            $candidate = [];
            foreach ($cells as $column => $label) {
                foreach ($aliases as $field => $names) {
                    if (! isset($candidate[$field]) && in_array($this->normalize((string) $label), $names, true)) {
                        $candidate[$field] = $column;
                    }
                }
            }
            if (isset($candidate['date'], $candidate['name']) && (isset($candidate['amount']) || ($type === 'payment' && isset($candidate['generic_amount'], $candidate['direction'])))) {
                $headers = $candidate;
                $headerCells = $cells;
                $carry = [];

                continue;
            }
            if (! $headers || ! array_filter($cells, fn ($v) => trim((string) $v) !== '')) {
                continue;
            }
            $row = [];
            foreach ($headers as $field => $column) {
                $row[$field] = trim((string) ($cells[$column] ?? ''));
            }
            $previousCarry = $carry;
            try {
                if (($row['date'] ?? '') !== '') {
                    $carry['date'] = $row['date'];
                }
                if (in_array($this->normalize($row['name'] ?? ''), ['tong', 'tong cong', 'tong tien', 'cong', 'cong tien', 'total', 'grand total'], true)) {
                    $carry = [];

                    continue;
                }
                if ($type === 'payment' && isset($headers['category']) && $this->normalize($row['category'] ?? '') !== 'ttbh') {
                    continue;
                }
                if ($type === 'payment' && ! isset($headers['amount'])) {
                    $direction = $this->normalize($row['direction'] ?? '');
                    if (in_array($direction, ['chi', 'tien chi', 'phieu chi'], true)) {
                        continue;
                    }
                    if (! in_array($direction, ['thu', 'tien thu', 'phieu thu'], true)) {
                        if (($row['generic_amount'] ?? '') === '') {
                            continue;
                        }
                        throw new RuntimeException('Dòng '.($index + 1).' thanh toán chưa xác định Thu/Chi.');
                    }
                }
                $amount = $row['amount'] ?? $row['generic_amount'] ?? '';
                if ($amount === '' || $amount === '-') {
                    if ($type === 'sale' && (trim($row['inline_payment'] ?? '') !== '' || trim($row['gift'] ?? '') !== '')) {
                        $amount = '0';
                    } else {
                        continue;
                    }
                }
                if ($type === 'payment') {
                    // Operating cash flow also includes expenses and non-customer receipts. Never inherit a previous payer.
                    unset($carry['name'], $carry['code']);
                    if (($row['name'] ?? '') === '' && ($row['code'] ?? '') === '') {
                        $issues[] = ['type' => 'payment', 'row' => $index + 1, 'date' => ($row['date'] ?? '') !== '' ? $row['date'] : ($carry['date'] ?? ''), 'amount' => $this->money($amount), 'note' => $row['note'] ?? '', 'reason' => 'Khoản thu TTBH chưa có tên / mã khách hàng', 'source_sheet' => $sourceSheet ?? 'Dongtienhoatdong', 'sale_name' => $row['sale_name'] ?? ''];

                        continue;
                    }
                }
                if (($row['name'] ?? '') !== '') {
                    $carry['name'] = $row['name'];
                    $carry['code'] = $row['code'] ?? '';
                } elseif (($row['code'] ?? '') !== '') {
                    $carry['code'] = $row['code'];
                    unset($carry['name']);
                }
                if (($row['date'] ?? '') !== '') {
                    $carry['date'] = $row['date'];
                }
                foreach (['date', 'name', 'code'] as $field) {
                    if (($row[$field] ?? '') === '') {
                        $row[$field] = $carry[$field] ?? '';
                    }
                }
                if ($row['name'] === '' || $row['date'] === '') {
                    throw new RuntimeException('Dòng '.($index + 1).' thiếu ngày hoặc khách hàng.');
                }
                $date = null;
                foreach (['d/m/Y', 'j/n/Y', 'd/n/Y', 'j/m/Y', 'Y-m-d', 'd-m-Y'] as $format) {
                    try {
                        $parsed = CarbonImmutable::createFromFormat('!'.$format, $row['date']);
                        if ($parsed && $parsed->format($format) === $row['date']) {
                            $date = $parsed->toDateString();
                            break;
                        }
                    } catch (\Throwable) {
                    }
                }
                if (! $date) {
                    throw new RuntimeException('Ngày không hợp lệ ở dòng '.($index + 1).'.');
                }
                if (str_starts_with($row['code'], '#')) {
                    $row['code'] = '';
                }
                $gift = $type === 'sale' ? trim($row['gift'] ?? '') : '';
                $giftNote = preg_match('/^\p{L}/u', $gift) ? $gift : '';
                $giftAmount = $gift === '' || $gift === '-' || $giftNote !== '' ? 0 : $this->money($gift);
                $note = $row['note'] ?? '';
                if ($giftNote !== '') {
                    $note = ($note !== '' ? $note.' · ' : '').'Ghi chú cột Tặng: '.$giftNote;
                }
                $entries[] = ['sale_details' => array_intersect_key($row, array_flip(['quantity', 'unit_weight', 'total_quantity', 'unit_price'])), 'date' => $date, 'code' => $row['code'], 'name' => $row['name'], 'type' => $type, 'order_code' => $row['order_code'] ?? '', 'sale_name' => $row['sale_name'] ?? '', 'phone' => $row['phone'] ?? '', 'address' => $row['address'] ?? '', 'delivery_time' => $row['delivery_time'] ?? '', 'amount' => $this->money($amount), 'gift' => $giftAmount, 'gift_note' => $giftNote, 'inline_payment' => $type === 'sale' && ! in_array(trim($row['inline_payment'] ?? ''), ['', '-'], true) ? $this->money($row['inline_payment']) : 0, 'note' => $note, 'row' => $index + 1, 'source_sheet' => $sourceSheet ?? ($type === 'sale' ? 'nhatkybanhang' : 'Dongtienhoatdong')];
            } catch (RuntimeException $exception) {
                if ($rowErrors === null) {
                    throw $exception;
                }
                $carry = $previousCarry;
                $key = $tab.':'.($index + 1);
                $fields = $rowErrors[$key]['fields'] ?? [];
                foreach (['date', 'name', 'code', 'amount', 'generic_amount', 'direction', 'gift', 'inline_payment'] as $field) {
                    if (isset($headers[$field])) {
                        $column = $headers[$field];
                        $fields[$column] ??= (string) $headerCells[$column];
                    }
                }
                $rowErrors[$key] = [
                    'tab' => $tab, 'row' => $index + 1,
                    'message' => implode(' · ', array_unique(array_filter([$rowErrors[$key]['message'] ?? null, $exception->getMessage()]))),
                    'fields' => $fields, 'context' => $row['note'] ?? '',
                ];
            }
        }
        if (! $headers) {
            throw new RuntimeException('Không nhận diện tiêu đề tab '.($type === 'sale' ? 'nhatkybanhang (Ngày, Mã KH, Khách hàng, Tổng tiền).' : 'Dongtienhoatdong (Ngày, Mã KH, Khách hàng, Tiền thu hoặc Số tiền và Thu/Chi).'));
        }
        if (! $entries && ! in_array($sourceSheet, array_slice(self::PAYMENT_TABS, 1), true) && ! in_array($tab, array_column($rowErrors ?? [], 'tab'), true)) {
            throw new RuntimeException('Tab '.($type === 'sale' ? 'lấy hàng' : 'thanh toán').' không có giao dịch hợp lệ; dữ liệu cũ được giữ lại.');
        }

        return $entries;
    }

    public function money(string $value): int
    {
        $value = preg_replace('/[\s\x{00a0}₫đ]/u', '', trim($value));
        if (! preg_match('/^-?(?:\d+|\d{1,3}(?:\.\d{3})+)(?:,\d{1,2})?$/', $value)) {
            throw new RuntimeException('Số tiền không hợp lệ: '.$value.'. Dùng định dạng 1.234.567 hoặc 1234567.');
        }

        return (int) round((float) str_replace(',', '.', str_replace('.', '', $value)));
    }

    public function movement(array $entry): int
    {
        if ($entry['type'] === 'adjustment') {
            return $entry['amount'];
        }

        return $entry['type'] === 'sale' ? $entry['amount'] - ($entry['gift'] ?? 0) : -$entry['amount'];
    }

    public function customerPhone(string $value): string
    {
        $phone = preg_replace('/\D+/', '', $value);
        return str_starts_with($phone, '84') && strlen($phone) === 11 ? '0'.substr($phone, 2) : $phone;
    }

    /** Prefer customer codes; use names only when the source has no code. */
    public function matchingCustomers(array $source, \Illuminate\Support\Collection $customers): \Illuminate\Support\Collection
    {
        $name = $this->customerName($source['name'] ?? '');
        $code = mb_strtoupper(trim($source['code'] ?? ''));
        $phone = $this->customerPhone($source['phone'] ?? '');
        if (! empty($source['ambiguous']) && $code === '') {
            return collect();
        }
        $byCode = $code === '' ? collect() : $customers->filter(
            fn ($customer) => $code === mb_strtoupper(trim((string) $customer->customer_code))
        );

        if ($code !== '') {
            if ($byCode->count() > 1 || ! empty($source['code_conflict'])) {
                $byCode = $byCode->filter(function ($customer) use ($name, $phone) {
                    $names = [$this->customerName($customer->name), $this->customerName((string) $customer->company_name)];
                    $targetPhone = $this->customerPhone((string) $customer->phone);

                    return ($name !== '' && in_array($name, $names, true))
                        || ($phone !== '' && $phone === $targetPhone);
                });
            }
            if ($byCode->count() !== 1) {
                return collect();
            }

            $customer = $byCode->first();
            $targetPhone = $this->customerPhone((string) $customer->phone);

            return $phone !== '' && $targetPhone !== '' && $phone !== $targetPhone ? collect() : $byCode;
        }

        if ($name === '' || ! empty($source['name_conflict'])) {
            return collect();
        }

        return $customers->filter(function ($customer) use ($source, $name, $phone) {
            $names = [$this->customerName($customer->name), $this->customerName((string) $customer->company_name)];
            if ($name === '' || ! in_array($name, $names, true)) {
                return false;
            }
            $targetPhone = $this->customerPhone((string) $customer->phone);
            if ($phone !== '' && $targetPhone !== '' && $phone !== $targetPhone) {
                return false;
            }
            return empty($source['phone_conflict']) || ($phone !== '' && $phone === $targetPhone);
        });
    }

    public function summarize(array $entries): array
    {
        // In the sales journal, an immediately following packaging line can
        // contain "co" in the customer code column instead of the bill's code.
        $salesByRow = [];
        foreach ($entries as $entry) {
            if ($entry['type'] === 'sale' && ($entry['source_sheet'] ?? '') === 'nhatkybanhang') {
                $salesByRow[$entry['row']] = $entry;
            }
        }
        foreach ($entries as &$entry) {
            if ($entry['type'] !== 'sale' || ($entry['source_sheet'] ?? '') !== 'nhatkybanhang'
                || strtolower(trim($entry['code'])) !== 'co'
                || $this->normalize($entry['note'] ?? '') !== 'thung xop') {
                continue;
            }
            $previous = $salesByRow[$entry['row'] - 1] ?? null;
            $salesperson = $this->normalize($entry['sale_name'] ?? '');
            if ($previous && preg_match('/^\d+$/', trim($previous['code']))
                && $entry['date'] === $previous['date']
                && $this->customerName($entry['name']) === $this->customerName($previous['name'])
                && $salesperson !== '' && $salesperson === $this->normalize($previous['sale_name'] ?? '')) {
                $entry['code'] = $previous['code'];
            }
        }
        unset($entry);

        $groups = [];
        // A reused code is not an identity: retain company name and phone evidence.
        $codes = [];
        $explicitPhones = [];
        foreach ($entries as $entry) {
            $code = mb_strtoupper(trim($entry['code']));
            $name = $this->customerName($entry['name']);
            $phone = $this->customerPhone($entry['phone'] ?? '');
            if ($code !== '') {
                $codes[$name][$code] = true;
                if ($phone !== '') {
                    $explicitPhones[$name][$phone][$code] = true;
                }
            }
        }
        $resolved = [];
        $phones = [];
        foreach ($entries as $index => $entry) {
            $name = $this->customerName($entry['name']);
            $code = mb_strtoupper(trim($entry['code']));
            $phone = $this->customerPhone($entry['phone'] ?? '');
            if ($code === '') {
                $candidates = $phone !== '' && isset($explicitPhones[$name][$phone]) ? $explicitPhones[$name][$phone] : ($codes[$name] ?? []);
                if (count($candidates) === 1) {
                    $code = (string) array_key_first($candidates);
                }
            }
            $pair = json_encode([$code, $name], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $resolved[$index] = compact('code', 'name', 'phone', 'pair');
            if ($phone !== '') {
                $phones[$pair][$phone] = true;
            }
        }
        $identities = [];
        foreach ($resolved as &$identity) {
            if ($identity['phone'] === '' && count($phones[$identity['pair']] ?? []) === 1) {
                $identity['phone'] = (string) array_key_first($phones[$identity['pair']]);
            }
            $identity['signature'] = json_encode([$identity['code'], $identity['name'], $identity['phone']], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $bucket = $identity['code'] !== '' ? 'code:'.$identity['code'] : 'name:'.$identity['name'];
            $identities[$bucket][$identity['signature']] = true;
            $identity['bucket'] = $bucket;
        }
        unset($identity);
        foreach ($entries as $index => $entry) {
            ['code' => $code, 'name' => $name, 'phone' => $phone, 'pair' => $pair, 'signature' => $signature, 'bucket' => $bucket] = $resolved[$index];
            // Keep established keys only where they still represent exactly one identity.
            $key = hash('sha256', count($identities[$bucket]) === 1 ? $bucket : 'customer:'.$signature);
            $phoneConflict = count($phones[$pair] ?? []) > 1;
            $ambiguous = ($code === '' && count($codes[$name] ?? []) > 1) || ($phone === '' && $phoneConflict);
            $legacyKey = count($identities[$bucket]) > 1 && array_key_first($identities[$bucket]) === $signature ? hash('sha256', $bucket) : null;
            $groups[$key] ??= ['legacy_key' => $legacyKey, 'key' => $key, 'code' => $code, 'name' => $entry['name'], 'phone' => $phone, 'phone_conflict' => $phoneConflict, 'sales' => 0, 'gifts' => 0, 'payments' => 0, 'balance' => 0, 'last_purchase_date' => null, 'last_payment_date' => null, 'sale_name' => '', 'sale_rank' => '', 'entries' => [], 'ambiguous' => $ambiguous];
            if (isset($entry['purchase_review'])) {
                $groups[$key]['purchase_reviews'][] = $entry;
                if ($entry['purchase_review']['status'] !== 'accepted') {
                    continue;
                }
                unset($entry['purchase_review']);
            }
            $groups[$key][$entry['type'] === 'sale' ? 'sales' : 'payments'] += $entry['amount'];
            if ($entry['type'] === 'sale') {
                $groups[$key]['gifts'] += $entry['gift'] ?? 0;
            }
            if ($entry['amount'] > 0) {
                $dateField = $entry['type'] === 'sale' ? 'last_purchase_date' : 'last_payment_date';
                $groups[$key][$dateField] = max($groups[$key][$dateField] ?? '', $entry['date']);
            }
            $saleName = trim($entry['sale_name'] ?? '');
            $saleRank = $entry['date'].'|'.str_pad((string) $entry['row'], 10, '0', STR_PAD_LEFT);
            if ($entry['type'] === 'sale' && $saleName !== '' && ! str_starts_with($saleName, '#') && $saleRank > $groups[$key]['sale_rank']) {
                $groups[$key]['sale_name'] = $saleName;
                $groups[$key]['sale_rank'] = $saleRank;
            }
            $groups[$key]['entries'][] = $entry;
        }
        foreach ($groups as &$group) {
            $group['balance'] = $group['sales'] - $group['gifts'] - $group['payments'];
            usort($group['entries'], fn ($a, $b) => [$a['date'], $a['type'], $a['row']] <=> [$b['date'], $b['type'], $b['row']]);
        }
        unset($group);
        uasort($groups, fn ($a, $b) => $b['balance'] <=> $a['balance']);

        return $groups;
    }
}
