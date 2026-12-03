<?php

namespace App\Http\Requests\Secretaria;

class EmergencyStoreRequest extends ReceptionRequest
{
    public function rules(): array
    {
        return [
            'codPac' => ['required', ...self::identifier()],
            'codEsp' => ['required', ...self::identifier()],
            'codMed' => ['required', ...self::identifier()],
            'fecha' => ['required', 'date_format:Y-m-d'],
            'horaInicio' => ['required', 'regex:/^([01][0-9]|2[0-3]):[0-5][0-9](:[0-5][0-9])?$/'],
            'motivo' => ['required', 'string', 'min:3', 'max:500'],
            'confirmacion' => ['accepted'],
        ];
    }

    public function messages(): array
    {
        return [
            'motivo.required' => 'Describe brevemente el motivo de la emergencia.',
            'motivo.min' => 'El motivo de emergencia debe tener al menos 3 caracteres.',
            'motivo.max' => 'El motivo de emergencia no puede superar los 500 caracteres.',
            'confirmacion.accepted' => 'Confirma el registro de la emergencia y el ajuste de agenda.',
        ];
    }
}
