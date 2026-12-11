<?php

namespace App\Http\Requests\Secretaria;

use App\Support\AppointmentPresentation;
use App\Support\SecretaryCalendarBuilder;
use Illuminate\Validation\Rule;

class AppointmentFiltersRequest extends ReceptionRequest
{
    public function rules(): array
    {
        $rules = [
            'desde' => ['nullable', 'date_format:Y-m-d'],
            'hasta' => ['nullable', 'date_format:Y-m-d', Rule::when($this->filled('desde'), 'after_or_equal:desde')],
            'estado' => ['nullable', Rule::in(AppointmentPresentation::STATES)],
            'page' => ['nullable', 'integer', 'between:0,10000'],
            'size' => ['nullable', 'integer', 'between:1,50'],
        ];
        if (! $this->routeIs('secretaria.historial.show')) {
            $rules += [
                'fecha' => ['nullable', 'date_format:Y-m-d', Rule::prohibitedIf($this->filled('desde') || $this->filled('hasta'))],
                'dia' => ['nullable', 'date_format:Y-m-d'],
                'modo' => ['nullable', Rule::in(['calendario', 'tabla'])],
                'vista' => ['nullable', Rule::in(SecretaryCalendarBuilder::VIEWS)],
                'codEsp' => ['nullable', ...self::identifier()],
                'codPac' => ['nullable', ...self::identifier()],
                'codMed' => ['nullable', ...self::identifier()],
            ];
        }

        return $rules;
    }

    public function isCalendarMode(): bool
    {
        if ($this->routeIs('secretaria.historial.show')) {
            return false;
        }

        $mode = $this->validated('modo');
        if ($mode === 'tabla') {
            return false;
        }
        if ($mode === 'calendario') {
            return true;
        }

        // Preserve full table mode whenever explicit pagination or table-only range filters are used.
        foreach (['desde', 'hasta', 'codPac', 'page', 'size'] as $tableKey) {
            if ($this->query->has($tableKey) && $this->query($tableKey) !== null && $this->query($tableKey) !== '') {
                return false;
            }
        }

        return true;
    }

    public function calendarView(): string
    {
        $view = $this->validated('vista');

        return is_string($view) && in_array($view, SecretaryCalendarBuilder::VIEWS, true) ? $view : 'mes';
    }

    public function filters(): array
    {
        $allowed = ['fecha', 'desde', 'hasta', 'estado', 'codPac', 'codMed', 'page', 'size'];
        $clean = array_intersect_key($this->validated(), array_flip($allowed));

        return array_replace(
            array_filter($clean, fn ($value) => $value !== null && $value !== ''),
            ['page' => (int) ($this->input('page') ?? 0), 'size' => (int) ($this->input('size') ?? 20)],
        );
    }

    public function calendarFilters(): array
    {
        $allowed = ['estado', 'codEsp', 'codMed'];
        $clean = array_intersect_key($this->validated(), array_flip($allowed));

        return array_filter($clean, fn ($value) => $value !== null && $value !== '');
    }
}
