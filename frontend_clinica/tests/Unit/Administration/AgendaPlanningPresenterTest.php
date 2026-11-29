<?php

namespace Tests\Unit\Administration;

use App\Services\Administration\AgendaPlanningPresenter;
use App\Services\Queues\DiscreteEventSimulator;
use App\Services\Queues\DurationStatisticsService;
use DateTimeImmutable;
use Tests\TestCase;

final class AgendaPlanningPresenterTest extends TestCase
{
    private function observations(float $duration = 20, int $count = 30): array
    {
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $h = new DateTimeImmutable('2026-11-'.(20 + intdiv($i, 6)).' '.sprintf('%02d:00:00', 8 + $i % 6).'-04:00');
            $b = $h->modify('+'.($i % 3 * 2).' minutes');
            $rows[] = ['cod_med' => 'MED1', 'cod_esp' => 'ESP1', 'cod_pac' => 'PAT'.($i % 3), 'fecha' => $h->format('Y-m-d'),
                'hora_inicio' => $h->format('H:i:s'), 'hora_fin' => $h->modify('+20 minutes')->format('H:i:s'), 'estado' => 'Atendida',
                'hora_llegada_checkin' => $h->modify('-5 minutes')->format(DATE_ATOM), 'checkin_por_usu' => 'SEC1',
                'hora_inicio_atencion' => $b->format(DATE_ATOM), 'fecha_atencion' => $b->modify('+'.(int) ($duration + $i % 3).' minutes')->format(DATE_ATOM)];
        }

        return $rows;
    }

    private function quality(array $rows): array
    {
        return (new DurationStatisticsService)->analyze($rows, new DateTimeImmutable('2026-11-28T15:00:00-04:00'), ['inicio' => '2026-10-30', 'fin' => '2026-11-28']);
    }

    private function context(): array
    {
        $slots = [];
        for ($i = 480; $i < 600; $i += 20) {
            $slots[] = ['start' => $i, 'end' => $i + 20];
        }

        return ['doctor' => 'MED1', 'specialty' => 'ESP1', 'date' => '2026-11-29', 'duration' => 20, 'completo' => true, 'compatible' => true,
            'available' => [[480, 600], [615, 720]], 'close' => 720, 'pauses' => [[600, 615]], 'blocks' => [],
            'protected' => [[660, 680]], 'extraordinary' => [], 'actual_schedule' => $slots, 'appointments' => [], 'confirmed' => []];
    }

    public function test_zero_and_missing_denominators_remain_unknown_without_fabricated_percentages(): void
    {
        $quality = $this->quality([]);
        $p = new AgendaPlanningPresenter;
        $stats = $p->statistics([], $quality, [], new DateTimeImmutable('2026-11-28T15:00:00-04:00'));
        $this->assertNull($stats['punctuality']['percent']);
        $this->assertNull($stats['occupation']['percent']);
        $this->assertNull($stats['wait']['media']);
        $this->assertSame([], $stats['series']['consulta']);
        $this->assertSame('insufficient', $p->proposal([], $quality, [], true)['state']);
        $this->assertSame('inactive', $p->proposal([], $quality, [], false)['state']);
    }

    public function test_punctuality_is_independent_of_checkin_wait_and_patients_are_distinct(): void
    {
        $rows = $this->observations();
        $p = new AgendaPlanningPresenter;
        $stats = $p->statistics($rows, $this->quality($rows), $this->context(), new DateTimeImmutable('2026-11-28T15:00:00-04:00'));
        $this->assertSame(30, $stats['completed']);
        $this->assertSame(3, $stats['unique_patients']);
        $this->assertSame(30, $stats['punctuality']['n']);
        $this->assertSame(10, $stats['punctuality']['within']);
        $this->assertEqualsWithDelta(100 / 3, $stats['punctuality']['percent'], 1e-10);
        $this->assertEqualsWithDelta(7, $stats['wait']['media'], 1e-10);
        $this->assertSame(30, array_sum(array_column($stats['states'], 'value')));
    }

    public function test_occupation_counts_selected_specialty_once_and_does_not_count_cancelled_commitments(): void
    {
        $context = $this->context();
        $context['appointments'] = [
            ['specialty' => 'ESP1', 'state' => 'Confirmada', 'start' => 480, 'end' => 500],
            ['specialty' => 'ESP2', 'state' => 'Confirmada', 'start' => 500, 'end' => 520],
            ['specialty' => 'ESP1', 'state' => 'Cancelada', 'start' => 520, 'end' => 540],
        ];
        $stats = (new AgendaPlanningPresenter)->statistics([], $this->quality([]), $context, new DateTimeImmutable('2026-11-28T15:00:00-04:00'));
        $this->assertSame(6, $stats['occupation']['capacity']);
        $this->assertSame(1, $stats['occupation']['occupied']);
        $this->assertEqualsWithDelta(100 / 6, $stats['occupation']['percent'], 1e-10);
    }

    public function test_automatic_proposal_reuses_bounded_engine_and_preserves_pauses_and_protections(): void
    {
        $rows = $this->observations(29);
        $p = new AgendaPlanningPresenter;
        $result = $p->proposal($this->context(), $this->quality($rows), $rows, true);
        $this->assertSame('ready', $result['state']);
        $this->assertSame(1, $result['budget']['scenarios']);
        $this->assertSame(8, $result['budget']['replications']);
        $this->assertLessThanOrEqual(12, $result['budget']['alternatives']);
        $this->assertFalse($result['applied']);
        $this->assertSame(6, (int) $result['baseline']['metricas']['capacidad']);
        $this->assertSame($result, $p->proposal($this->context(), $this->quality($rows), $rows, true));
        $this->assertContains('pausa', array_column($result['suggested']['horario'], 'type'));
        foreach ($result['suggested']['horario'] as $slot) {
            if (in_array($slot['type'], ['consulta', 'recuperacion'], true)) {
                $this->assertFalse($slot['start'] < 680 && $slot['end'] > 660);
                $this->assertLessThanOrEqual(720, $slot['end']);
            }
        }
        $incomplete = $this->quality($rows);
        $incomplete['flujo_completo'] = false;
        $this->assertNull($p->proposal($this->context(), $incomplete, $rows, true)['suggested']);
        $context = $this->context();
        $context['completo'] = false;
        $this->assertSame('restrictions', $p->proposal($context, $this->quality($rows), $rows, true)['state']);
    }

    public function test_arrival_mean_is_preserved_instead_of_assuming_everybody_arrives_at_the_reserved_time(): void
    {
        $patients = (new DiscreteEventSimulator)->patients(3, 'MED1', 'ESP1', ['service_mean' => 20, 'service_cv' => 0,
            'arrival_mean' => -5, 'arrival_sd' => 0, 'no_show' => 0, 'cancellation' => 0], 7, 0);
        $this->assertSame([-5.0, -5.0, -5.0], array_column($patients, 'offset'));
        $this->assertSame([20.0, 20.0, 20.0], array_column($patients, 'duration'));
    }

    public function test_different_observations_and_calendars_produce_maintain_recovery_and_duration_advice(): void
    {
        $p = new AgendaPlanningPresenter;
        $rows = $this->observations(18);
        $context = $this->context();
        $context['available'] = [[480, 600]];
        $context['pauses'] = $context['protected'] = [];
        $context['close'] = 600;
        $this->assertSame('maintain', $p->proposal($context, $this->quality($rows), $rows, true)['kind']);
        $recovery = $p->proposal($this->context(), $this->quality($rows), $rows, true);
        $this->assertSame('recovery', $recovery['kind']);
        $this->assertGreaterThan(0, $recovery['capacity_difference']);
        $this->assertStringContainsString('plazas ordinarias más', $recovery['coverage_note']);
        $this->assertStringContainsString('para las mismas personas atendidas', $recovery['benefit']);
        $rows = $this->observations(29);
        $this->assertSame('duration', $p->proposal($this->context(), $this->quality($rows), $rows, true)['kind']);
    }
}
