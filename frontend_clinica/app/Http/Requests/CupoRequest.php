<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class CupoRequest extends FormRequest
{
    public const ESTADOS = ['Pendiente', 'Autorizada', 'Agendada', 'Rechazada', 'Expirada', 'Cancelada'];

    protected function prepareForValidation(): void
    {
        $turno = $this->input('turnoCupo');
        if ($this->routeIs('secretaria.cupos.store') && is_string($turno)) {
            $campos = explode('|', $turno);
            if (count($campos) === 3) {
                $this->merge(array_combine(['tipo', 'horaInicio', 'horaFin'], $campos));
            }
        }
        if ($this->routeIs('medico.cupos.reject')) {
            foreach (['inicioAlternativa', 'finAlternativa'] as $campo) {
                $fecha = $this->input($campo);
                if (is_string($fecha)) {
                    $this->merge([$campo => str_replace('T', ' ', $fecha)]);
                }
            }
        }
        $intervalo = $this->input('intervalo');
        if (! $this->routeIs('medico.cupos.authorize') || ! is_string($intervalo)) {
            return;
        }
        $partes = explode('|', $intervalo);
        if (count($partes) === 1) {
            $this->merge(['codSlot' => $partes[0]]);
        } elseif (count($partes) === 3) {
            $this->merge(array_combine(['codHorario', 'inicio', 'fin'], $partes));
        }
    }

    public function rules(): array
    {
        $codigo = ['string', 'alpha_num:ascii', 'max:64'];
        $motivo = ['required', 'string', 'max:500', 'regex:/\S/'];

        return match (true) {
            $this->routeIs('secretaria.cupos.store') => [
                'codPac' => ['required', ...$codigo],
                'codMed' => ['required', ...$codigo],
                'codEsp' => ['required', ...$codigo],
                'fecha' => ['required', 'date_format:Y-m-d'],
                'horaInicio' => ['required', 'date_format:H:i'],
                'horaFin' => ['required', 'date_format:H:i', 'after:horaInicio'],
                'tipo' => ['required', Rule::in(['Extraordinario', 'Preventivo'])],
                'motivo' => $motivo,
            ],
            $this->routeIs('medico.cupos.authorize') => [
                'codSlot' => ['nullable', ...$codigo, 'prohibits:codHorario,inicio,fin'],
                'codHorario' => ['nullable', 'required_without:codSlot', ...$codigo],
                'inicio' => ['nullable', 'required_without:codSlot', 'date_format:Y-m-d H:i'],
                'fin' => ['nullable', 'required_without:codSlot', 'date_format:Y-m-d H:i', 'after:inicio'],
                'motivo' => $motivo,
            ],
            $this->routeIs('medico.cupos.reject') => [
                'motivo' => $motivo,
                'inicioAlternativa' => ['nullable', 'required_with:finAlternativa', 'date_format:Y-m-d H:i'],
                'finAlternativa' => ['nullable', 'required_with:inicioAlternativa', 'date_format:Y-m-d H:i', 'after:inicioAlternativa'],
            ],
            $this->routeIs('secretaria.cupos.confirm') => ['codCitaOrigen' => ['nullable', ...$codigo]],
            $this->routeIs('administracion.cupos.policy') => [
                'extraordinarios' => ['required', 'boolean'],
                'preventivos' => ['required', 'boolean'],
                'limiteDia' => ['required', 'integer', 'between:1,2147483647'],
                'limiteTurno' => ['required', 'integer', 'min:1', 'lte:limiteDia'],
                'vigenciaMinutos' => ['required', 'integer', 'between:1,2147483647'],
                'ampliacionInicio' => ['required', 'date_format:H:i'],
                'ampliacionFin' => ['required', 'date_format:H:i', 'after:ampliacionInicio'],
                'liberacionManual' => ['required', 'boolean'],
            ],
            $this->routeIs('administracion.cupos.preventive') => [
                'protegido' => ['required', 'boolean'], 'codMed' => ['nullable', ...$codigo], 'fecha' => ['nullable', 'date_format:Y-m-d'],
            ],
            $this->routeIs('administracion.cupos.configuration') => ['fecha' => ['nullable', 'date_format:Y-m-d']],
            $this->routeIs('*.cupos.index') => [
                'offset' => ['sometimes', 'integer', 'between:0,2147483647'], 'fecha' => ['nullable', 'date_format:Y-m-d'],
                'estado' => ['nullable', Rule::in(self::ESTADOS)], 'codMed' => ['nullable', ...$codigo],
            ],
            default => ['offset' => ['sometimes', 'integer', 'between:0,2147483647']],
        };
    }
}
