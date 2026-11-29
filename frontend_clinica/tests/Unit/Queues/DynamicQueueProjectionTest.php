<?php

namespace Tests\Unit\Queues;

use App\Services\Queues\ConditionalServiceEstimator;
use App\Services\Queues\DiscreteEventSimulator;
use App\Services\Queues\DoctorQueueProjection;
use App\Services\Queues\DurationStatisticsService;
use App\Services\Queues\DynamicQueueProjector;
use App\Services\Queues\QueueEstimatePresenter;
use App\Services\Queues\QueueProjectionInput;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DynamicQueueProjectionTest extends TestCase
{
    private function row(array $overrides = []): array
    {
        return array_replace(['cod_cit' => 'C1', 'cod_pac' => 'P1', 'cod_med' => 'M', 'cod_esp' => 'E', 'fecha' => '2026-11-27',
            'hora_inicio' => '09:00:00', 'hora_fin' => '09:30:00', 'estado' => 'En Espera', 'hora_llegada_checkin' => '2026-11-27T08:50:00-04:00',
            'checkin_por_usu' => 'S', 'hora_inicio_atencion' => null, 'fecha_atencion' => null, 'duration' => 30, 'compatible' => true], $overrides);
    }

    private function snapshot(array $rows, string $time = '09:05:00', array $history = [], array $available = [[480, 720]], array $blocks = []): DoctorQueueProjection
    {
        return (new DynamicQueueProjector)->project(new QueueProjectionInput('M', '2026-11-27',
            new DateTimeImmutable('2026-11-27T'.$time.'-04:00'), $rows, $available, $blocks, history: $history, projectionsEnabled: true, exclusiveAttention: true));
    }

    public function test_observed_example_has_independent_exact_durations_and_signed_arrival(): void
    {
        $r = $this->snapshot([$this->row(['estado' => 'Atendida', 'hora_inicio_atencion' => '2026-11-27T09:10:00-04:00', 'fecha_atencion' => '2026-11-27T09:45:00-04:00'])], '10:00:00')->appointments['C1'];
        $this->assertEquals(20, $r->observed->waitingCompleted);
        $this->assertEquals(10, $r->observed->delay);
        $this->assertEquals(35, $r->observed->serviceCompleted);
        $this->assertEquals(55, $r->observed->totalCompleted);
        $this->assertEquals(-10, $r->observed->arrivalDeviation);
        $this->assertNull($r->position);
        $this->assertNull($r->estimate->remaining);
    }

    public function test_waiting_elapsed_and_remaining_are_different_and_stop_on_start(): void
    {
        $row = $this->row();
        $waiting = $this->snapshot([$row])->appointments['C1'];
        $this->assertEquals(15, $waiting->observed->waitingCurrent);
        $this->assertEquals(0, $waiting->estimate->remaining);
        $row['hora_inicio_atencion'] = '2026-11-27T09:10:00-04:00';
        $a = $this->snapshot([$row], '09:20:00')->appointments['C1'];
        $b = $this->snapshot([$row], '09:30:00')->appointments['C1'];
        $this->assertNull($a->observed->waitingCurrent);
        $this->assertEquals(20, $a->observed->waitingCompleted);
        $this->assertEquals($a->observed->waitingCompleted, $b->observed->waitingCompleted);
        $this->assertEquals(10, $a->observed->serviceCurrent);
        $this->assertNull($a->position);
    }

    public function test_lindley_hand_calculated_scenario_reuses_discrete_event_engine(): void
    {
        $s = [];
        $p = [];
        foreach ([[480, 480, 40], [510, 505, 35], [540, 535, 25]] as $i => [$h,$a,$duration]) {
            $s[] = ['start' => $h, 'end' => $h + 30, 'type' => 'consulta', 'doctor' => 'M', 'specialty' => 'E'];
            $p[] = ['id' => 'P'.$i, 'doctor' => 'M', 'specialty' => 'E', 'duration' => $duration, 'arrival' => $a];
        }
        $r = (new DiscreteEventSimulator)->simulate($s, $p, ['M' => ['available' => [[480, 720]], 'close' => 720, 'specialties' => ['E']]]);
        $this->assertSame([480.0, 520.0, 555.0], array_column(array_values(array_filter($r['eventos'], fn ($e) => $e['type'] === 'inicio')), 'time'));
        $this->assertSame([520.0, 555.0, 580.0], array_column(array_values(array_filter($r['eventos'], fn ($e) => $e['type'] === 'cierre')), 'time'));
        $this->assertEqualsWithDelta(35 / 3, $r['metricas']['espera_media'], 1e-9);
        $this->assertEqualsWithDelta(25 / 3, $r['metricas']['retraso_medio'], 1e-9);
    }

    public function test_current_service_uses_conditional_residual_and_propagates_next_start(): void
    {
        $a = $this->row(['hora_inicio' => '08:00:00', 'hora_llegada_checkin' => '2026-11-27T08:00:00-04:00', 'hora_inicio_atencion' => '2026-11-27T08:00:00-04:00']);
        $b = $this->row(['cod_cit' => 'C2', 'cod_pac' => 'P2', 'cod_esp' => 'E2', 'hora_inicio' => '08:30:00', 'hora_llegada_checkin' => '2026-11-27T08:25:00-04:00', 'duration' => 35]);
        $r = $this->snapshot([$a, $b], '08:25:00', ['E' => ['samples' => array_fill(0, 30, 40), 'days' => 5]]);
        $this->assertEquals(15, $r->appointments['C2']->estimate->remaining);
        $this->assertSame('2026-11-27T09:15:00-04:00', $r->forecast['cierre_admitidos']);
        $this->assertEquals(10, $r->forecast['retraso_siguiente']);
        $this->assertNull($r->appointments['C2']->ahead);
        $this->assertTrue($r->appointments['C2']->activeBefore);
        $eligible = $this->snapshot([$a, $b], '08:30:00', ['E' => ['samples' => array_fill(0, 30, 40), 'days' => 5]]);
        $this->assertSame(1, $eligible->appointments['C2']->ahead);
    }

    public function test_overrun_does_not_become_a_zero_residual_and_sparse_tail_abstains(): void
    {
        $estimator = new ConditionalServiceEstimator;
        $r = $estimator->estimate(array_merge(array_fill(0, 25, 10), array_fill(0, 5, 60)), 30);
        $this->assertEquals(30, $r['mean']);
        $this->assertSame('orientativo', $r['status']);
        $this->assertNull($estimator->estimate([10, 20, 60], 30)['mean']);
        $this->assertNull($estimator->estimate(array_fill(0, 30, 20), 25)['mean']);
        $active = $this->row(['hora_inicio_atencion' => '2026-11-27T09:00:00-04:00']);
        $next = $this->row(['cod_cit' => 'C2', 'cod_pac' => 'P2']);
        $r = $this->snapshot([$active, $next], '10:00:00');
        $this->assertNull($r->appointments['C2']->estimate->remaining);
        $this->assertNull($r->forecast['cierre_admitidos']);
    }

    public function test_not_arrived_early_cancelled_rescheduled_and_no_show_are_not_present_jobs(): void
    {
        $r = $this->snapshot([$this->row(['estado' => 'Confirmada', 'hora_llegada_checkin' => null, 'checkin_por_usu' => null]),
            $this->row(['cod_cit' => 'C2', 'cod_pac' => 'P2', 'hora_inicio' => '10:00:00']),
            $this->row(['cod_cit' => 'C3', 'estado' => 'Cancelada', 'hora_llegada_checkin' => null]),
            $this->row(['cod_cit' => 'C4', 'estado' => 'Reprogramada', 'hora_llegada_checkin' => null]),
            $this->row(['cod_cit' => 'C5', 'estado' => 'No Asistió', 'hora_llegada_checkin' => null])]);
        $this->assertSame(1, $r->counts['admitidos']);
        $this->assertSame(1, $r->counts['anticipados']);
        $this->assertSame(0, $r->counts['elegibles']);
        $this->assertNull($r->appointments['C1']->observed->elapsed);
        $this->assertNull($r->appointments['C2']->position);
        $this->assertSame(1, $r->counts['confirmadas_sin_llegada']);
        $this->assertSame(1, $r->counts['canceladas']);
        $this->assertSame(1, $r->counts['reprogramadas']);
        $this->assertSame(1, $r->counts['inasistencias']);
    }

    public static function invalidStamps(): array
    {
        return [['infinity', null, null], ['2026-11-27T11:00:00-04:00', null, null],
            ['2026-11-31T08:00:00-04:00', null, null],
            ['2026-11-27T09:10:00-04:00', '2026-11-27T09:00:00-04:00', null],
            [null, '2026-11-27T09:00:00-04:00', null],
            ['2026-11-27T08:50:00-04:00', '2026-11-27T09:00:00-04:00', '2026-11-27T08:59:00-04:00']];
    }

    #[DataProvider('invalidStamps')]
    public function test_invalid_instants_suspend_the_affected_projection($a, $b, $f): void
    {
        $r = $this->snapshot([$this->row(['hora_llegada_checkin' => $a, 'hora_inicio_atencion' => $b, 'fecha_atencion' => $f])], '10:00:00');
        $this->assertTrue($r->inconsistent);
        $this->assertNull($r->appointments['C1']->estimate->remaining);
        $this->assertNull($r->appointments['C1']->observed->waitingCurrent);
    }

    public function test_two_open_consultations_across_specialties_suspend_estimates(): void
    {
        $r = $this->snapshot([$this->row(['hora_inicio_atencion' => '2026-11-27T09:00:00-04:00']),
            $this->row(['cod_cit' => 'C2', 'cod_pac' => 'P2', 'cod_esp' => 'E2', 'hora_inicio_atencion' => '2026-11-27T09:01:00-04:00']),
            $this->row(['cod_cit' => 'C3', 'cod_pac' => 'P3'])]);
        $this->assertTrue($r->inconsistent);
        $this->assertNull($r->appointments['C3']->position);
        $this->assertNull($r->forecast['cierre_admitidos']);
    }

    public function test_pause_block_protection_and_overtime_keep_one_physical_resource(): void
    {
        $rows = [$this->row(['hora_inicio' => '09:50:00', 'hora_llegada_checkin' => '2026-11-27T09:40:00-04:00', 'duration' => 40])];
        $r = $this->snapshot($rows, '09:50:00', [], [[480, 600], [615, 720]], [[600, 615]]);
        $this->assertSame('2026-11-27T10:15:00-04:00', $r->appointments['C1']->estimate->projectedStart);
        $r = $this->snapshot([$this->row(['hora_inicio' => '11:50:00', 'hora_llegada_checkin' => '2026-11-27T11:40:00-04:00'])], '11:50:00');
        $this->assertEquals(20, $r->forecast['sobretiempo']);
        $in = new QueueProjectionInput('M', '2026-11-27', new DateTimeImmutable('2026-11-27T09:05:00-04:00'), [$this->row()], [[480, 720]],
            protected: [['start' => 540, 'end' => 570, 'appointment' => null]], projectionsEnabled: true, exclusiveAttention: true);
        $r = (new DynamicQueueProjector)->project($in);
        $this->assertSame('2026-11-27T09:30:00-04:00', $r->appointments['C1']->estimate->projectedStart);
    }

    public function test_empty_duplicate_and_disabled_snapshot_are_safe_and_immutable(): void
    {
        $this->assertSame(0, $this->snapshot([])->counts['admitidos']);
        $r = $this->row();
        $copy = $r;
        $out = $this->snapshot([$r, $r]);
        $this->assertSame($copy, $r);
        $this->assertSame(1, $out->counts['admitidos']);
        $in = new QueueProjectionInput('M', '2026-11-27', new DateTimeImmutable('2026-11-27T09:05:00-04:00'), [$r], [[480, 720]]);
        $out = (new DynamicQueueProjector)->project($in);
        $this->assertNull($out->appointments['C1']->estimate->remaining);
        $this->assertSame('no_calibrado', $out->appointments['C1']->quality['calibracion']);
        $this->assertGreaterThanOrEqual(0, $out->appointments['C1']->observed->waitingCurrent);
    }

    public function test_incompatible_resource_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->snapshot([$this->row(['cod_med' => 'OTHER'])]);
    }

    public function test_positive_subsecond_consultation_is_not_truncated_to_zero(): void
    {
        $stats = new DurationStatisticsService;
        $row = $this->row(['estado' => 'Atendida', 'hora_inicio_atencion' => '2026-11-27T09:00:00.100000-04:00', 'fecha_atencion' => '2026-11-27T09:00:00.800000-04:00']);
        $r = $stats->analyze([$row], new DateTimeImmutable('2026-11-27T10:00:00-04:00'), []);
        $this->assertSame(1, $r['metricas']['consulta']['n']);
        $this->assertEqualsWithDelta(.7 / 60, $r['metricas']['consulta']['media'], 1e-7);
        $p = $this->snapshot([$row], '10:00:00')->appointments['C1'];
        $this->assertEqualsWithDelta(.7 / 60, $p->observed->serviceCompleted, 1e-7);
    }

    public function test_people_counts_and_ahead_do_not_duplicate_a_linked_person(): void
    {
        $a = $this->row();
        $b = $this->row(['cod_cit' => 'C2', 'hora_inicio' => '09:20:00']);
        $c = $this->row(['cod_cit' => 'C3', 'cod_pac' => 'P2', 'hora_inicio' => '09:40:00']);
        $r = $this->snapshot([$a, $b, $c], '10:00:00');
        $this->assertSame(2, $r->counts['admitidos']);
        $this->assertSame(2, $r->counts['elegibles']);
        $this->assertSame(1, $r->appointments['C3']->ahead);
    }

    public function test_invalid_programmed_time_abstains_and_preserves_valid_arrival(): void
    {
        $r = $this->snapshot([$this->row(['hora_inicio' => 'infinity'])])->appointments['C1'];
        $this->assertSame('Inconsistente', $r->state);
        $this->assertNotNull($r->observed->arrival);
        $this->assertNull($r->scheduledAt);
        $this->assertNull($r->estimate->remaining);
    }

    public function test_threshold_configuration_and_patient_presenter_never_publish_nominal_points_as_ranges(): void
    {
        $now = new DateTimeImmutable('2026-11-27T09:05:00-04:00');
        $a = $this->row(['hora_inicio_atencion' => '2026-11-27T09:00:00-04:00']);
        $b = $this->row(['cod_cit' => 'C2', 'cod_pac' => 'P2']);
        $p = new DynamicQueueProjector;
        $i = new QueueProjectionInput('M', '2026-11-27', $now, [$a, $b], [[480, 720]], history: ['E' => ['samples' => [20, 25, 30, 35], 'days' => 2]], projectionsEnabled: true, exclusiveAttention: true, minimumObservations: 4, minimumDays: 2, minimumTail: 2);
        $r = $p->project($i)->appointments['C2'];
        $this->assertNotNull($r->estimate->lower);
        $this->assertGreaterThan($r->estimate->lower, $r->estimate->upper);
        $i = new QueueProjectionInput('M', '2026-11-27', $now, [$b], [[480, 720]], projectionsEnabled: true, exclusiveAttention: true);
        $r = $p->project($i)->appointments['C2'];
        $this->assertNotNull($r->estimate->remaining);
        $patient = (new QueueEstimatePresenter)->patient($r);
        $this->assertNull($patient['estimate']['remaining']);
        $this->assertNull($patient['estimate']['lower']);
        $this->assertArrayNotHasKey('capacity_type', $patient);
        $this->assertArrayNotHasKey('doctor', $patient);
        $this->assertSame('no_calibrado', $patient['estimate']['calibration']);
    }
}
