<?php

namespace App\Http\Requests\Administracion;

class HorarioRequest extends AdminRequest
{
    public function rules(): array
    {
        $dayRules = $this->isMethod('POST')
            ? [
                'diaSemana' => ['required_without:diasSemana', 'integer', 'between:1,7'],
                'diasSemana' => ['required_without:diaSemana', 'array', 'min:1'],
                'diasSemana.*' => ['integer', 'between:1,7', 'distinct'],
            ]
            : [
                'diaSemana' => ['required', 'integer', 'between:1,7'],
            ];

        return $dayRules + [
            'horaInicio' => ['required', 'date_format:H:i'],
            'horaFin' => ['required', 'date_format:H:i', 'after:horaInicio'],
            'pausaInicio' => ['nullable', 'required_with:pausaFin', 'date_format:H:i', 'after_or_equal:horaInicio', 'before:horaFin'],
            'pausaFin' => ['nullable', 'required_with:pausaInicio', 'date_format:H:i', 'after:pausaInicio', 'before_or_equal:horaFin'],
        ];
    }

    public function messages(): array
    {
        return parent::messages() + [
            'diasSemana.required_without' => 'Selecciona al menos un día de atención.',
            'diasSemana.array' => 'Selecciona los días de atención de la lista.',
            'diasSemana.min' => 'Selecciona al menos un día de atención.',
            'diasSemana.*.distinct' => 'No repitas el mismo día de atención.',
            'diaSemana.required_without' => 'Selecciona al menos un día de atención.',
        ];
    }
}
