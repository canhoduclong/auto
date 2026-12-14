<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\CustomerPrintTemplates;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CustomerPrintTemplateController extends Controller
{
    public function edit(CustomerPrintTemplates $templates)
    {
        return view('customers.print-templates', ['selections' => $templates->selections()]);
    }

    public function update(Request $request, CustomerPrintTemplates $templates)
    {
        $rules = ['templates' => ['required', 'array:'.implode(',', array_keys(CustomerPrintTemplates::CUSTOMER_KINDS))]];
        foreach (CustomerPrintTemplates::CUSTOMER_KINDS as $kind => $label) {
            $rules["templates.{$kind}"] = ['required', 'array:'.implode(',', array_keys(CustomerPrintTemplates::DOCUMENTS))];
            foreach (CustomerPrintTemplates::DOCUMENTS as $document => $title) {
                $rules["templates.{$kind}.{$document}"] = ['required', Rule::in(array_keys(CustomerPrintTemplates::TEMPLATES))];
            }
        }

        $templates->save($request->validate($rules)['templates']);

        return back()->with('success', 'Đã lưu mẫu in theo nhóm khách hàng.');
    }
}
