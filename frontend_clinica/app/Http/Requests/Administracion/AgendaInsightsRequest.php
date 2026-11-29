<?php

namespace App\Http\Requests\Administracion;

final class AgendaInsightsRequest extends AdminRequest
{
    public function rules(): array
    {
        return ['medico' => ['nullable', 'string', 'regex:/^[A-Za-z0-9]+$/D', 'max:20'],
            'especialidad' => ['nullable', 'string', 'regex:/^[A-Za-z0-9]+$/D', 'max:20'],
            'periodo' => ['nullable', 'integer', 'in:7,30,90'], 'fecha' => ['nullable', 'date_format:Y-m-d']];
    }
}
