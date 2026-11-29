<?php

namespace Tests\Unit\Queues;

use App\Services\Queues\DiscreteEventSimulator;
use App\Services\Queues\DurationStatisticsService;
use App\Services\Queues\QueueMath;
use App\Services\Queues\ResourceCalendarService;
use App\Services\Queues\ScheduleRecommendationService;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class QueueEngineTest extends TestCase
{
    public function test_known_queue_models_and_little_are_consistent(): void
    {
        $m = new QueueMath;
        $a = $m->mm1(2, 3);
        foreach (['rho' => 2 / 3, 'wq_minutos' => 40, 'w_minutos' => 60, 'lq' => 4 / 3, 'l' => 2] as $key => $value) {
            $this->assertEqualsWithDelta($value, $a[$key], 1e-9);
        }
        $b = $m->mmc(4, 3, 2);
        foreach (['rho' => 2 / 3, 'p0' => 0.2, 'p_espera' => 8 / 15, 'wq_minutos' => 16, 'w_minutos' => 36] as $key => $value) {
            $this->assertEqualsWithDelta($value, $b[$key], 1e-9);
        }
        for ($c = 1; $c <= 50; $c++) {
            $r = $m->mmc($c * 2.1, 3, $c);
            $this->assertEqualsWithDelta($r['lq'], $r['lambda'] * $r['wq_horas'], 1e-8);
            $this->assertEqualsWithDelta($r['l'], $r['lambda'] * $r['w_horas'], 1e-8);
            $this->assertGreaterThanOrEqual(0, $r['p_espera']);
            $this->assertLessThanOrEqual(1, $r['p_espera']);
        }
    }

    public function test_saturation_unknowns_zero_service_and_numerical_boundary(): void
    {
        $m = new QueueMath;
        $this->assertSame('saturado', $m->mmc(6, 3, 2)['estado']);
        $this->assertSame(3, $m->minimumServers(6, 3));
        $this->assertSame('sin_capacidad', $m->mm1(2, 0)['estado']);
        $this->assertNull($m->minimumServers(2, 0));
        $this->assertSame('sin_demanda', $m->mm1(0, 3)['estado']);
        $this->assertSame('servicio_desconocido', $m->mm1(2, null)['estado']);
        $this->assertSame('datos_insuficientes', $m->mm1(null, 3)['estado']);
        foreach ([0.9999999999995, 2.999999999998, 6.0, 7.5] as $lambda) {
            $c = $m->minimumServers($lambda, 1);
            $this->assertTrue($m->mmc($lambda, 1, $c)['es_estable']);
            if ($c > 1) {
                $this->assertFalse($m->mmc($lambda, 1, $c - 1)['es_estable']);
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        $m->mm1(INF, 2);
    }

    public function test_kingman_has_units_and_does_not_invent_probabilities(): void
    {
        $m = new QueueMath;
        $r = $m->kingman(2, 20, 1, 1);
        $this->assertEqualsWithDelta(40, $r['wq_minutos'], 1e-9);
        $this->assertNull($r['p_espera']);
        $this->assertEqualsWithDelta(0, $m->kingman(2, 20, 0, 0)['wq_minutos'], 1e-9);
        $this->assertNull($m->kingman(3, 20, 1, 1)['wq_minutos']);
        $this->assertNull($m->kingman(2, 20, null, 1)['wq_minutos']);
    }

    public function test_statistics_use_sample_variance_and_type_seven_quantiles(): void
    {
        $s = new DurationStatisticsService;
        $r = $s->describe([10, 20, 30, 40, 50]);
        $this->assertSame(30, $r['media']);
        $this->assertSame(30.0, $r['mediana']);
        $this->assertSame(250, $r['varianza']);
        $this->assertSame(42.0, $r['p80']);
        $this->assertSame(46.0, $r['p90']);
        $this->assertEqualsWithDelta(sqrt(250), $r['desviacion'], 1e-9);
        $this->assertNull($s->describe([10])['varianza']);
        $this->assertNull($s->describe([])['media']);
        $this->assertSame(0.0, $s->describe([0, 0])['desviacion']);
        $this->assertNull($s->describe([0, 0])['cv']);
    }

    private function observation(array $overrides = []): array
    {
        return array_replace(['cod_med' => 'M', 'cod_esp' => 'E', 'fecha' => '2026-11-27', 'hora_inicio' => '08:00:00', 'hora_fin' => '08:30:00', 'estado' => 'Atendida',
            'hora_llegada_checkin' => '2026-11-27 07:55:00-04', 'hora_inicio_atencion' => '2026-11-27 08:05:00-04', 'fecha_atencion' => '2026-11-27 08:35:00-04', 'checkin_por_usu' => 'S'], $overrides);
    }

    public function test_wait_service_total_lateness_and_missing_starts_are_distinct(): void
    {
        $s = new DurationStatisticsService;
        $now = new DateTimeImmutable('2026-11-27T12:00:00-04:00');
        $r = $s->analyze([$this->observation(), $this->observation(['hora_inicio_atencion' => null])], $now, ['desde' => '2026-11-27', 'hasta' => '2026-11-27']);
        foreach (['espera' => 10.0, 'consulta' => 30.0, 'total' => 40.0, 'retraso' => 5.0, 'tardanza' => -5.0] as $key => $value) {
            $this->assertEqualsWithDelta($value, $r['metricas'][$key]['media'], 1e-9);
        }
        $this->assertSame(1, $r['metricas']['consulta']['n']);
        $this->assertSame(2, $r['metricas']['total']['n']);
        $this->assertSame(['marca_ausente' => 1], $r['metricas']['consulta']['motivos']);
        $this->assertSame('insuficiente', $r['metricas']['consulta']['estado']);
        $this->assertSame('no_calibrado', $r['metricas']['consulta']['calibracion']);
    }

    public function test_invalid_future_and_reversed_stamps_are_excluded_with_reasons(): void
    {
        $s = new DurationStatisticsService;
        $rows = [$this->observation(['hora_inicio_atencion' => 'infinity']), $this->observation(['fecha_atencion' => '2026-11-28 10:00:00-04']),
            $this->observation(['hora_inicio_atencion' => '2026-11-27 07:00:00-04']), $this->observation(['hora_inicio_atencion' => '2026-02-30 08:00:00-04'])];
        $r = $s->analyze($rows, new DateTimeImmutable('2026-11-27T12:00:00-04:00'), []);
        $this->assertSame(0, $r['metricas']['consulta']['n']);
        $this->assertSame(4, $r['metricas']['consulta']['excluidas']);
        $this->assertSame(1, $r['metricas']['consulta']['motivos']['marca_futura']);
        $this->assertSame(1, $r['metricas']['consulta']['motivos']['cronologia_invertida']);
    }

    public function test_arrival_variability_does_not_bridge_pauses_or_nights(): void
    {
        $rows = [];
        foreach (['08:00:00', '08:10:00', '11:00:00', '11:20:00'] as $time) {
            $rows[] = $this->observation(['hora_llegada_checkin' => '2026-11-27 '.$time.'-04', 'hora_inicio_atencion' => null, 'fecha_atencion' => null, 'estado' => 'En Espera']);
        }
        $r = (new DurationStatisticsService)->analyze($rows, new DateTimeImmutable('2026-11-27T12:00:00-04:00'), [], 30, 5, ['M' => ['2026-11-27' => [[480, 540], [660, 720]]]]);
        $this->assertSame(2, $r['intervalos_llegada']['n']);
        $this->assertEqualsWithDelta(15, $r['intervalos_llegada']['media'], 1e-9);
    }

    public function test_capacity_is_twelve_and_slot_alternatives_are_not_double_counted(): void
    {
        $c = new ResourceCalendarService;
        $this->assertEqualsWithDelta(12, $c->nominal([['doctor' => 'A', 'hours' => 1, 'mu' => 3], ['doctor' => 'B', 'hours' => 9, 'mu' => 1]]), 1e-9);
        $slots = [['start' => 480, 'end' => 510, 'specialty' => 'E1'], ['start' => 480, 'end' => 510, 'specialty' => 'E2'], ['start' => 510, 'end' => 540, 'specialty' => 'E1']];
        $this->assertCount(2, $c->feasibleSlots($slots, [[480, 540]]));
        $this->assertCount(1, $c->feasibleSlots($slots, [[480, 540]], [[510, 540]]));
        $this->assertCount(2, array_filter($c->template([[480, 525], [540, 585]], 30), fn ($r) => $r['type'] === 'consulta'));
    }

    public function test_calendar_subtracts_union_of_cuts_and_clips_current_day(): void
    {
        $c = new ResourceCalendarService;
        $this->assertSame([[480.0, 510.0], [570.0, 600.0]], $c->subtract([[480, 600], [480, 600]], [[510, 550], [540, 570]]));
        $h = [['dia_semana' => 5, 'hora_inicio' => '08:00:00', 'hora_fin' => '12:00:00', 'pausa_inicio' => '09:00:00', 'pausa_fin' => '09:30:00']];
        $this->assertEqualsWithDelta(90, $c->day($h, [], '2026-11-27', new DateTimeImmutable('2026-11-27T10:00:00-04'))['minutes'], 1e-9);
        $this->assertEqualsWithDelta(0, $c->day($h, [], '2026-12-04', new DateTimeImmutable('2026-11-27T10:00:00-04'))['minutes'], 1e-9);
    }

    private function patient(string $id, float $duration): array
    {
        return ['id' => $id, 'doctor' => 'M', 'specialty' => 'E', 'duration' => $duration, 'offset' => 0, 'no_show' => false, 'cancelled' => false];
    }

    private function resources(): array
    {
        return ['M' => ['available' => [[480, 720]], 'specialties' => ['E'], 'close' => 720]];
    }

    public function test_lindley_propagates_delay_and_a_margin_partly_recovers_it(): void
    {
        $sim = new DiscreteEventSimulator;
        $patients = [$this->patient('1', 40), $this->patient('2', 30), $this->patient('3', 30)];
        $base = [['start' => 480, 'end' => 510, 'type' => 'consulta'], ['start' => 510, 'end' => 540, 'type' => 'consulta'], ['start' => 540, 'end' => 570, 'type' => 'consulta']];
        $a = $sim->simulate($base, $patients, $this->resources());
        $b = $base;
        $b[2] = ['start' => 545, 'end' => 575, 'type' => 'consulta'];
        $b[] = ['start' => 540, 'end' => 545, 'type' => 'recuperacion'];
        $result = $sim->simulate($b, $patients, $this->resources());
        $this->assertSame([480.0, 520.0, 550.0], array_column(array_values(array_filter($a['eventos'], fn ($e) => $e['type'] === 'inicio')), 'time'));
        $this->assertEqualsWithDelta(5, $result['metricas']['recuperacion_absorbida'], 1e-9);
        $this->assertLessThan($a['metricas']['espera_media'], $result['metricas']['espera_media']);
        $this->assertEquals(3, $result['metricas']['atendidos']);
    }

    public function test_simulation_is_reproducible_preserves_demand_and_patient_draws(): void
    {
        $sim = new DiscreteEventSimulator;
        $p = ['service_mean' => 30, 'service_cv' => 0.5, 'arrival_sd' => 5, 'no_show' => 0.1, 'cancellation' => 0.1];
        $patients = $sim->patients(20, 'M', 'E', $p, 123, 0);
        $this->assertSame($patients, $sim->patients(20, 'M', 'E', $p, 123, 0));
        $this->assertSame(array_slice($patients, 0, 5), $sim->patients(5, 'M', 'E', $p, 123, 0));
        foreach ([20, 30, 60] as $duration) {
            $r = $sim->simulate((new ResourceCalendarService)->template([[480, 720]], $duration), $patients, $this->resources());
            $m = $r['metricas'];
            $this->assertEquals(20, $m['atendidos'] + $m['no_atendidos'] + $m['inasistentes'] + $m['cancelados']);
            $this->assertEquals(20, $m['demanda']);
            $end = 0;
            foreach ($r['intervalos_atencion']['M'] as [$start, $finish]) {
                $this->assertGreaterThanOrEqual($end, $start);
                $end = $finish;
            }
        }
    }

    public function test_breaks_late_arrivals_cancellations_and_compatibility_are_respected(): void
    {
        $sim = new DiscreteEventSimulator;
        $resources = ['M' => ['available' => [[480, 540], [555, 600]], 'pauses' => [[540, 555]], 'specialties' => ['E'], 'close' => 600]];
        $p = $this->patient('1', 30);
        $p['arrival'] = 535;
        $r = $sim->simulate([['start' => 530, 'end' => 560, 'type' => 'consulta']], [$p], $resources);
        $this->assertEquals(555, $r['intervalos_atencion']['M'][0][0]);
        $p['specialty'] = 'OTHER';
        $this->assertEquals(1, $sim->simulate([['start' => 530, 'end' => 560, 'type' => 'consulta']], [$p], $resources)['metricas']['no_atendidos']);
    }

    public function test_inconsistent_open_services_block_recommendations_and_low_wait_does_not_hide_lost_capacity(): void
    {
        $r = (new ScheduleRecommendationService)->recommend([], [], ['inconsistencia_servidor' => true]);
        $this->assertSame('inconsistencia', $r['estado']);
        $this->assertSame([], $r['alternativas']);
        $service = new ScheduleRecommendationService;
        $this->assertFalse($service->dominates(['espera_p90' => 0, 'no_atendidos' => 5, 'sobretiempo' => 0, 'ocioso' => 10, 'atendidos' => 5], ['espera_p90' => 10, 'no_atendidos' => 0, 'sobretiempo' => 10, 'ocioso' => 0, 'atendidos' => 10]));
    }

    public function test_recommendations_return_complete_agendas_paired_deltas_and_explicit_synthetic_source(): void
    {
        $context = ['doctor' => 'M', 'specialty' => 'E', 'date' => '2026-11-27', 'duration' => 30, 'available' => [[480, 720]], 'close' => 720, 'protected' => [[600, 630]], 'confirmed' => []];
        $r = (new ScheduleRecommendationService)->recommend($context, ['demand' => 12, 'replications' => 4, 'seed' => 123], ['inconsistencia_servidor' => false]);
        $this->assertSame('simulado', $r['estado']);
        $this->assertCount(12, $r['alternativas']);
        $this->assertStringContainsString('sintética', $r['mensaje']);
        foreach ($r['alternativas'] as $a) {
            $this->assertEquals(12, $a['metricas']['demanda']);
            $this->assertSame(4, $a['diferencia_pareada']['atendidos']['n']);
            $this->assertArrayHasKey('ic95_mc', $a['diferencia_pareada']['atendidos']);
            foreach ($a['horario'] as $slot) {
                if ($slot['type'] === 'consulta') {
                    $this->assertTrue($slot['end'] <= 600 || $slot['start'] >= 630);
                }
            }
        }
    }

    public function test_baseline_keeps_current_slots_instead_of_rephasing_the_grid(): void
    {
        $context = ['doctor' => 'M', 'specialty' => 'E', 'date' => '2026-11-28', 'duration' => 20,
            'available' => [[480, 600]], 'close' => 600, 'protected' => [],
            'actual_schedule' => [['start' => 490, 'end' => 510], ['start' => 530, 'end' => 550]], 'actual_slots' => 2];
        $r = (new ScheduleRecommendationService)->recommend($context, ['demand' => 6, 'replications' => 2, 'service_cv' => 0, 'arrival_sd' => 0], []);
        $base = $r['alternativas'][0];
        $slots = array_values(array_filter($base['horario'], fn ($s) => $s['type'] === 'consulta'));
        $this->assertSame([490, 530], array_column($slots, 'start'));
        $this->assertEquals(2, $base['metricas']['capacidad']);
        $this->assertEquals(4, $base['metricas']['no_atendidos']);
        $this->assertStringContainsString('Slots vigentes', $r['fuente_agenda_a']);
    }

    public function test_measured_service_union_requires_a_verified_denominator(): void
    {
        $cal = new ResourceCalendarService;
        $intervals = [[480, 510], [500, 530]];
        $this->assertNull($cal->observedUtilization($intervals, [[480, 540]], false)['valor']);
        $r = $cal->observedUtilization($intervals, [[480, 540]], true);
        $this->assertEqualsWithDelta(50, $r['minutos_atencion_union'], 1e-9);
        $this->assertEqualsWithDelta(100 * 50 / 60, $r['valor'], 1e-9);
    }

    public function test_overlap_and_unknown_arrivals_are_not_interpreted_as_zero_demand(): void
    {
        $stats = new DurationStatisticsService;
        $now = new DateTimeImmutable('2026-11-27T12:00:00-04');
        $q = $stats->analyze([$this->observation(), $this->observation(['hora_inicio_atencion' => '2026-11-27 08:10:00-04', 'fecha_atencion' => '2026-11-27 08:40:00-04'])], $now, []);
        $this->assertTrue($q['inconsistencia_servidor']);
        $unknown = $stats->analyze([$this->observation(['hora_llegada_checkin' => null])], $now, []);
        $this->assertSame(0, $unknown['llegadas_validas']);
        $this->assertSame(1, $unknown['llegadas_sin_acreditacion']);
        $this->assertFalse($unknown['flujo_completo']);
        $this->assertSame(1, $unknown['metricas']['consulta']['n']);
        $future = $stats->analyze([$this->observation(['hora_llegada_checkin' => '2026-11-28 08:00:00-04'])], $now, []);
        $this->assertSame(0, $future['metricas']['consulta']['n']);
    }

    public function test_simulation_counts_absence_cancellation_deferral_and_overload_separately(): void
    {
        $patients = [$this->patient('1', 20), $this->patient('2', 20), $this->patient('3', 300), $this->patient('4', 20)];
        $patients[0]['cancelled'] = true;
        $patients[1]['no_show'] = true;
        $slots = (new ResourceCalendarService)->template([[480, 570]], 30);
        $r = (new DiscreteEventSimulator)->simulate($slots, $patients, $this->resources(), ['max_overtime' => 0]);
        $this->assertSame(1, $r['metricas']['cancelados']);
        $this->assertSame(1, $r['metricas']['inasistentes']);
        $this->assertSame(1, $r['metricas']['sin_cierre_por_limite']);
        $this->assertSame(1, $r['metricas']['diferidos']);
        $this->assertSame(2, $r['metricas']['no_atendidos']);
    }

    public function test_extraordinary_time_is_explicitly_authorized_and_keeps_resources_independent(): void
    {
        $sim = new DiscreteEventSimulator;
        $resources = $this->resources();
        $resources['M']['extraordinary'] = [[720, 750]];
        $resources['M']['extraordinary_authorized'] = true;
        $p = $this->patient('1', 30);
        $p['arrival'] = 720;
        $r = $sim->simulate([['start' => 720, 'end' => 750, 'type' => 'consulta']], [$p], $resources, ['max_overtime' => 0]);
        $this->assertSame(1, $r['metricas']['atendidos']);
        $this->assertEqualsWithDelta(30, $r['metricas']['extraordinario_minutos'], 1e-9);
        $this->assertEqualsWithDelta(0, $r['metricas']['sobretiempo'], 1e-9);
        $resources['M']['extraordinary_authorized'] = false;
        $this->expectException(\InvalidArgumentException::class);
        $sim->simulate([], [], $resources);
    }

    public function test_simulation_respects_execution_limits(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new DiscreteEventSimulator)->patients(201, 'M', 'E', ['service_mean' => 20, 'service_cv' => 0.5, 'arrival_sd' => 5, 'no_show' => 0, 'cancellation' => 0], 1, 0);
    }
}
