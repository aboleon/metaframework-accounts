<?php

declare(strict_types=1);

namespace MetaFramework\Accounts\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SendInvoiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'hash' => 'required|string',
            'recipient_ids' => 'sometimes|required|array|list|min:1',
            'recipient_ids.*' => 'required|integer|min:1|distinct',
        ];
    }
}
