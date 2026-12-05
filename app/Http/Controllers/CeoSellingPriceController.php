<?php

namespace App\Http\Controllers;

use App\Models\ProductVariant;
use App\Models\Setting;
use App\Services\CeoSellingPriceService;
use App\Services\CompletedSalesJournalService;
use App\Services\ProductPricePublisher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CeoSellingPriceController extends Controller
{
    public function index(Request $request, CeoSellingPriceService $prices, CompletedSalesJournalService $journal)
    {
        $data = $request->validate(['product' => 'nullable|integer|min:1']);
        $products = $prices->wholeProducts()->orderBy('name')->get(['id', 'name']);
        $product = isset($data['product']) ? $prices->wholeProducts()->findOrFail($data['product']) : null;
        $rows = $product ? $prices->rows($product) : collect();
        $draft = $product ? json_decode(Setting::get('ceo.selling-prices.'.$product->id, '{}'), true, 512, JSON_THROW_ON_ERROR) : [];
        $averages = $rows->isNotEmpty() ? $prices->monthlyAverages($rows, $journal) : collect();
        $basePrice = $draft['base_price'] ?? round($rows->first(fn ($row) => $row['whole'] && $row['unit'] === 'kg')['current'] ?? 0);

        return view('ceo.selling-prices', compact('products', 'product', 'rows', 'draft', 'averages', 'basePrice'));
    }

    public function update(Request $request, int $product, CeoSellingPriceService $prices, ProductPricePublisher $publisher)
    {
        $data = $request->validate([
            'action' => 'required|in:save,apply',
            'base_price' => 'required|integer|min:1|max:99999999',
            'rows' => 'required|array',
            'rows.*' => 'array:price,min_price',
            'rows.*.price' => 'nullable|integer|min:1|max:99999999',
            'rows.*.min_price' => 'nullable|integer|min:0|max:99999999',
            'selected' => 'required_if:action,apply|array',
            'selected.*' => 'required|integer|min:1|distinct',
        ]);

        $changed = DB::transaction(function () use ($request, $data, $product, $prices, $publisher) {
            $whole = $prices->wholeProducts()->lockForUpdate()->findOrFail($product);
            $rows = $prices->rows($whole);
            $submitted = collect($data['rows']);
            $selected = collect($data['action'] === 'apply' ? $data['selected'] : [])->map(fn ($id) => (int) $id);

            if ($submitted->keys()->diff($rows->keys())->isNotEmpty() || $selected->diff($submitted->keys())->isNotEmpty()) {
                throw ValidationException::withMessages(['rows' => 'Danh sách sản phẩm đã thay đổi. Vui lòng tải lại trước khi lưu.']);
            }

            $draftRows = [];
            foreach ($submitted as $id => $row) {
                $price = isset($row['price']) ? (int) $row['price'] : null;
                $min = isset($row['min_price']) ? (int) $row['min_price'] : null;
                if ($price !== null && $min !== null && $min > $price) {
                    throw ValidationException::withMessages(["rows.$id.min_price" => 'Giá Min phải nhỏ hơn hoặc bằng giá bán.']);
                }
                if ($selected->contains($id) && ($price === null || $min === null)) {
                    throw ValidationException::withMessages(["rows.$id.price" => 'Hãy nhập giá bán và giá Min cho dòng được chọn.']);
                }

                $factor = $rows[$id]['factor'];
                $suggested = $factor === null ? null : max(1, (int) round($data['base_price'] * $factor));
                $draftRows[$id] = [
                    'price' => $price,
                    'min_price' => $min,
                    'override_price' => $price !== null && $price !== $suggested,
                    'override_min' => $min !== null && ($price === null || $min !== max(0, $price - CeoSellingPriceService::MIN_DISCOUNT)),
                ];
            }

            $variants = ProductVariant::query()->whereIn('id', $selected)->where('status', true)
                ->orderBy('id')->lockForUpdate()->get();
            if ($variants->count() !== $selected->count()) {
                throw ValidationException::withMessages(['rows' => 'Một biến thể đã ngừng hoạt động. Vui lòng tải lại.']);
            }
            $changed = 0;
            foreach ($variants as $variant) {
                $row = $draftRows[$variant->id];
                $changed += (int) $publisher->publish($variant, $row['price'], $row['min_price'], today()->toDateString(),
                    'Áp dụng từ Thiết lập giá bán CEO', $request->user()->id);
            }

            Setting::set('ceo.selling-prices.'.$whole->id, json_encode([
                'base_price' => (int) $data['base_price'],
                'rows' => $draftRows,
            ], JSON_THROW_ON_ERROR));

            return $changed;
        }, 3);

        $message = match (true) {
            $data['action'] === 'save' => 'Đã lưu thiết lập giá.',
            $changed > 0 => "Đã áp dụng giá bán và giá Min cho {$changed} biến thể.",
            default => 'Giá của các biến thể đã chọn đang được áp dụng.',
        };

        return redirect()->route('ceo.selling-prices.index', ['product' => $product])->with('success', $message);
    }
}
