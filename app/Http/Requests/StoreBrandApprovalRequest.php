<?php

namespace App\Http\Requests;

use App\Models\Brand;
use App\Models\BrandContentDraft;
use App\Models\BrandPost;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Validator;

class StoreBrandApprovalRequest extends FormRequest
{
    public function authorize(): bool
    {
        $brand = $this->route('brand');

        return $brand instanceof Brand && Gate::allows('requestApproval', $brand);
    }

    public function rules(): array
    {
        return [
            'resource_type' => ['required', 'string', 'in:brand_post,brand_content_draft'],
            'resource_id' => ['required', 'integer', 'min:1'],
            'status' => ['nullable', 'string', 'in:pending,approved,rejected'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'metadata' => ['nullable', 'array'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $brand = $this->route('brand');
            if (! $brand instanceof Brand) {
                $validator->errors()->add('brand', 'A valid brand is required.');

                return;
            }

            $modelClass = match ($this->input('resource_type')) {
                'brand_post' => BrandPost::class,
                'brand_content_draft' => BrandContentDraft::class,
                default => null,
            };

            if ($modelClass === null) {
                $validator->errors()->add('resource_type', 'Unsupported approval resource type.');

                return;
            }

            $belongsToBrand = $modelClass::query()
                ->whereKey((int) $this->input('resource_id'))
                ->where('brand_id', $brand->id)
                ->exists();

            if (! $belongsToBrand) {
                $validator->errors()->add(
                    'resource_id',
                    'The selected resource does not exist or does not belong to this brand.'
                );
            }
        });
    }
}
