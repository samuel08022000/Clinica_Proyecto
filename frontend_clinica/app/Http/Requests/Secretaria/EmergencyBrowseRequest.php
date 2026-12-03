<?php

namespace App\Http\Requests\Secretaria;

class EmergencyBrowseRequest extends PatientSearchRequest
{
    public function rules(): array
    {
        return parent::rules() + [
            'codPac' => ['nullable', ...self::identifier()],
            'codEsp' => ['nullable', ...self::identifier()],
            'codMed' => ['nullable', ...self::identifier()],
            'fecha' => ['nullable', 'date_format:Y-m-d'],
            'horaInicio' => ['nullable', 'regex:/^([01][0-9]|2[0-3]):[0-5][0-9](:[0-5][0-9])?$/'],
        ];
    }
}
