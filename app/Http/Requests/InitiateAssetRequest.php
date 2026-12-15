<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class InitiateAssetRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isActive() ?? false;
    }

    public function rules(): array
    {
        return [
            'filename' => ['required', 'string', 'max:255', 'not_regex:/[\\\\\/\x00-\x1f\x7f]/'],
            'mime_type' => ['required', 'string', Rule::in(array_keys(config('assets.formats')))],
            'expected_size_bytes' => ['required', 'integer', 'min:1'],
            'user_id' => ['prohibited'], 'disk' => ['prohibited'],
            'object_key' => ['prohibited'], 'staging_key' => ['prohibited'], 'status' => ['prohibited'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $format = config('assets.formats')[$this->input('mime_type')];
            if (! in_array(strtolower(pathinfo($this->input('filename'), PATHINFO_EXTENSION)), $format['extensions'], true)) {
                $validator->errors()->add('filename', 'The filename extension does not match the selected format.');
            }
            if ($this->integer('expected_size_bytes') > $format['max_bytes']) {
                $validator->errors()->add('expected_size_bytes', 'The file exceeds the format size limit.');
            }
        }];
    }
}
