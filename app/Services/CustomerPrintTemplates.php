<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Setting;

class CustomerPrintTemplates
{
    public const CUSTOMER_KINDS = ['company' => 'Công ty', 'business_household' => 'Hộ kinh doanh', 'other' => 'Khác'];
    public const DOCUMENTS = ['delivery' => 'Phiếu giao hàng', 'payment-request' => 'Phiếu đề nghị thanh toán', 'receipt' => 'Phiếu thu'];
    public const TEMPLATES = ['branded' => 'Mẫu có nhận diện công ty', 'plain' => 'Mẫu không logo và tên công ty'];
    public const DEFAULT_TEMPLATE = 'plain';
    private const SETTING = 'customer_print_templates';

    private ?array $templates = null;

    public function selections(): array
    {
        return $this->templates ??= json_decode(Setting::get(self::SETTING, '{}'), true) ?: [];
    }

    public function save(array $templates): void
    {
        Setting::set(self::SETTING, json_encode($templates, JSON_THROW_ON_ERROR));
        $this->templates = $templates;
    }

    public function usesBranding(?Customer $customer, string $document): bool
    {
        $kind = $customer?->document_customer_kind ?? 'other';

        return ($customer?->print_template_override ?? $this->selections()[$kind][$document] ?? self::DEFAULT_TEMPLATE) === 'branded';
    }
}
