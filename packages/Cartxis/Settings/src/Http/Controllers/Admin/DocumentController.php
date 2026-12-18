<?php

namespace Cartxis\Settings\Http\Controllers\Admin;

use Cartxis\Sales\Database\Seeders\DocumentTemplateSeeder;
use Cartxis\Sales\Models\DocumentTemplate;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DocumentController
{
    public function index(): Response
    {
        if (! DocumentTemplate::query()->where('code', 'invoice_pdf')->exists()) {
            (new DocumentTemplateSeeder)->run();
        }

        $templates = DocumentTemplate::query()->orderBy('name')->get();

        return Inertia::render('Admin/Settings/Documents/Index', [
            'templates' => $templates,
            'placeholders' => [
                '{store_name}', '{store_logo}', '{store_address}', '{store_contact}',
                '{tax_label}', '{vat_number}', '{tax_id_block}',
                '{invoice_number}', '{order_number}', '{issue_date}', '{due_date}',
                '{bill_to}', '{items_table}', '{subtotal}', '{tax}', '{tax_breakdown}',
                '{shipping}', '{grand_total}', '{notes}', '{footer}',
            ],
        ]);
    }

    public function update(Request $request, int $id)
    {
        $template = DocumentTemplate::query()->findOrFail($id);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:500',
            'body_html' => 'nullable|string',
            'css' => 'nullable|string',
            'is_active' => 'boolean',
        ]);

        $template->update($validated);

        return redirect()
            ->route('admin.settings.documents.index')
            ->with('success', 'Document template saved.');
    }

    public function reset(int $id)
    {
        $template = DocumentTemplate::query()->findOrFail($id);

        if ($template->code === 'invoice_pdf') {
            (new DocumentTemplateSeeder)->run();
        }

        return redirect()
            ->route('admin.settings.documents.index')
            ->with('success', 'Document template reset to default.');
    }
}
