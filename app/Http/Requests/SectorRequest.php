<?php

namespace App\Http\Requests;

use App\Models\Sector;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SectorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $sector = $this->route('sector');
        $sectorId = $sector instanceof Sector ? $sector->getKey() : null;
        $parcelaId = filter_var($this->input('parcela_id'), FILTER_VALIDATE_INT);

        return [
            'numero_sector' => [
                'required',
                'integer',
                'min:1',
                Rule::unique('sectors')->where('parcela_id', $parcelaId ?: null)->ignore($sectorId),
            ],
            'parcela_id' => [
                'bail',
                'required',
                'integer',
                'min:1',
                'exists:parcelas,id',
            ],
        ];
    }
}
