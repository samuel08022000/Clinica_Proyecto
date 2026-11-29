<?php

namespace Tests\Unit\Queues;

use App\Services\Queues\PredictionEvaluationMetrics;
use App\Services\Queues\QueueEvaluationInput;
use App\Services\Queues\QueueMath;
use App\Services\Queues\TemporalQueueEvaluator;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class PredictionEvaluationTest extends TestCase
{
    public function test_numerical_abstention_does_not_mislabel_theoretical_stability_or_minimum_servers(): void
    {
        $math = new QueueMath;
        $r = $math->mm1(1 - 5e-13, 1);
        $this->assertSame(1, $math->minimumServers(1 - 5e-13, 1));
        $this->assertTrue($r['es_estable']);
        $this->assertSame('frontera_numerica', $r['estado']);
        $this->assertNull($r['wq_minutos']);
        $this->assertSame('saturado', $math->mm1(1, 1)['estado']);
        $this->assertSame(2, $math->minimumServers(1, 1));
        $this->assertSame('saturado', $math->mmc(.6, .2, 3)['estado']);
        $this->assertSame(4, $math->minimumServers(.6, .2));
        $this->assertSame('frontera_numerica', $math->kingman(1 - 5e-13, 60, 1, 1)['estado']);
        $this->assertNull($math->kingman(1 - 5e-13, 60, 1, 1)['wq_minutos']);
    }

    private function row(array $changes = []): array
    {
        return array_replace(['cod_cit' => 'C1', 'cod_pac' => 'P1', 'cod_med' => 'M', 'cod_esp' => 'E',
            'fecha' => '2026-11-28', 'hora_inicio' => '08:50:00', 'hora_fin' => '09:30:00',
            'estado' => 'Atendida', 'hora_llegada_checkin' => '2026-11-28T08:45:00-04:00',
            'hora_inicio_atencion' => '2026-11-28T08:50:00-04:00', 'fecha_atencion' => '2026-11-28T09:30:00-04:00',
            'checkin_por_usu' => 'S', 'duration' => 40, 'compatible' => true, 'known_at' => '2026-11-20T00:00:00-04:00'], $changes);
    }

    private function history(): array
    {
        $rows = [];
        for ($i = 0; $i < 30; $i++) {
            $date = '2026-11-'.(22 + $i % 5);
            $b = new DateTimeImmutable($date.'T08:00:00-04:00');
            $rows[] = $this->row(['cod_cit' => 'H'.$i, 'fecha' => $date, 'hora_inicio' => '08:00:00',
                'hora_llegada_checkin' => $b->modify('-5 minutes')->format(DATE_ATOM),
                'hora_inicio_atencion' => $b->format(DATE_ATOM), 'fecha_atencion' => $b->modify('+'.[30, 40, 50][$i % 3].' minutes')->format(DATE_ATOM)]);
        }

        return $rows;
    }

    private function evaluate(?array $appointments = null, ?array $history = null, ?array $calendar = null, string $capture = '09:00:00'): array
    {
        $appointments ??= [$this->row(), $this->row(['cod_cit' => 'C2', 'cod_pac' => 'P2', 'hora_inicio' => '09:00:00',
            'hora_llegada_checkin' => '2026-11-28T08:55:00-04:00', 'hora_inicio_atencion' => '2026-11-28T09:30:00-04:00', 'fecha_atencion' => '2026-11-28T10:10:00-04:00'])];
        $calendar ??= ['known_at' => '2026-11-20T00:00:00-04:00', 'version' => 'static-synthetic-1', 'available' => [[480, 720]]];

        return (new TemporalQueueEvaluator)->evaluate(new QueueEvaluationInput($appointments, $history ?? $this->history(),
            [new DateTimeImmutable('2026-11-28T'.$capture.'-04:00')], ['M|2026-11-28' => $calendar], new DateTimeImmutable('2026-11-28T20:00:00-04:00')));
    }

    public function test_hand_calculated_error_signs_denominators_and_coverage(): void
    {
        $r = (new PredictionEvaluationMetrics)->summarize([
            ['prediction' => 10, 'outcome' => 12, 'lower' => 8, 'upper' => 14],
            ['prediction' => 20, 'outcome' => 16, 'lower' => 18, 'upper' => 22],
            ['prediction' => null, 'outcome' => 5, 'reason' => 'sin_historia'],
            ['prediction' => 4, 'outcome' => null],
        ]);
        $this->assertEquals(3, $r['mae']);
        $this->assertEquals(sqrt(10), $r['rmse']);
        $this->assertEquals(1, $r['bias']);
        $this->assertEquals(50, $r['coverage_percent']);
        $this->assertEquals(5, $r['mean_width']);
        $this->assertEquals(25, $r['abstention_percent']);
        $this->assertSame(2, $r['comparable']);
        $this->assertSame(1, $r['without_outcome']);
        $this->assertSame(['sin_historia' => 1], $r['abstention_reasons']);
    }

    public function test_no_observations_remain_unknown_not_zero(): void
    {
        $r = (new PredictionEvaluationMetrics)->summarize([]);
        foreach (['mae', 'rmse', 'bias', 'coverage_percent', 'mean_width', 'abstention_percent'] as $key) {
            $this->assertNull($r[$key]);
        }
        $r = (new PredictionEvaluationMetrics)->summarize([['prediction' => INF, 'outcome' => 5]]);
        $this->assertSame(1, $r['abstained']);
        $this->assertNull($r['mae']);
    }

    public function test_walk_forward_has_known_exact_wait_start_and_ahead_targets(): void
    {
        $r = $this->evaluate();
        $this->assertCount(1, $r['cases']);
        $c = $r['cases'][0];
        $this->assertSame('C2', $c['appointment']);
        $this->assertEquals(30, $c['prediction']);
        $this->assertEquals(30, $c['outcome']);
        $this->assertEquals(20, $c['lower']);
        $this->assertEquals(40, $c['upper']);
        $this->assertSame(1, $c['ahead_prediction']);
        $this->assertSame(1, $c['ahead_outcome']);
        $this->assertEquals(0, $r['remaining_wait_minutes']['mae']);
        $this->assertEquals(0, $r['start_error_minutes']['mae']);
        $this->assertSame(0, $r['ahead_error_people']['range_count']);
        $this->assertSame('no_calibrado', $r['calibration']);
    }

    public function test_future_outcomes_and_future_training_rows_cannot_change_a_prediction(): void
    {
        $base = $this->evaluate();
        $rows = [$this->row(['fecha_atencion' => '2026-11-28T11:00:00-04:00']),
            $this->row(['cod_cit' => 'C2', 'cod_pac' => 'P2', 'hora_inicio' => '09:00:00', 'hora_llegada_checkin' => '2026-11-28T08:55:00-04:00',
                'hora_inicio_atencion' => '2026-11-28T11:00:00-04:00', 'fecha_atencion' => '2026-11-28T11:01:00-04:00'])];
        $future = $this->row(['hora_inicio_atencion' => '2026-11-28T11:00:00-04:00', 'fecha_atencion' => '2026-11-28T11:01:00-04:00']);
        $r = $this->evaluate($rows, array_merge($this->history(), array_fill(0, 100, $future)));
        foreach (['prediction', 'lower', 'upper', 'ahead_prediction', 'observations'] as $key) {
            $this->assertSame($base['cases'][0][$key], $r['cases'][0][$key]);
        }
        $this->assertEquals(120, $r['cases'][0]['outcome']);
        $this->assertEquals(90, $r['remaining_wait_minutes']['mae']);
    }

    public function test_future_checkins_and_future_calendar_versions_are_not_known(): void
    {
        $future = $this->row(['hora_llegada_checkin' => '2026-11-28T09:10:00-04:00', 'hora_inicio_atencion' => null, 'fecha_atencion' => null]);
        $this->assertCount(0, $this->evaluate([$future])['cases']);
        $calendar = ['known_at' => '2026-11-28T09:10:00-04:00', 'version' => 'future', 'available' => [[0, 1440]]];
        $r = $this->evaluate(calendar: $calendar);
        $this->assertNull($r['cases'][0]['prediction']);
        $this->assertSame('calendario_historico_no_acreditado', $r['cases'][0]['reason']);
        $this->assertEquals(100, $r['remaining_wait_minutes']['abstention_percent']);
    }

    public function test_sparse_history_and_missing_outcomes_are_reported(): void
    {
        $r = $this->evaluate(history: []);
        $this->assertNull($r['remaining_wait_minutes']['mae']);
        $this->assertEquals(100, $r['remaining_wait_minutes']['abstention_percent']);
        $r = $this->evaluate([$this->row(['hora_inicio_atencion' => null, 'fecha_atencion' => null])]);
        $this->assertSame(1, $r['remaining_wait_minutes']['eligible']);
        $this->assertSame(1, $r['remaining_wait_minutes']['without_outcome']);
        $this->assertNull($r['remaining_wait_minutes']['mae']);
    }

    public function test_current_terminal_state_without_transition_history_is_not_reconstructible(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->evaluate([$this->row(['estado' => 'Cancelada'])]);
    }

    public function test_known_old_calendar_is_used_instead_of_a_future_revision(): void
    {
        $versions = [
            ['known_at' => '2026-11-20T00:00:00-04:00', 'version' => 'old', 'available' => [[480, 720]]],
            ['known_at' => '2026-11-28T09:01:00-04:00', 'version' => 'future', 'available' => [[1000, 1200]]],
        ];
        $r = $this->evaluate(calendar: $versions);
        $this->assertSame('old', $r['cases'][0]['calendar_version']);
        $this->assertEquals(30, $r['cases'][0]['prediction']);
    }

    public function test_historical_rows_not_known_yet_and_outside_runtime_window_are_excluded(): void
    {
        $unavailable = array_map(fn ($r) => array_replace($r, ['known_at' => '2026-11-28T09:01:00-04:00']), $this->history());
        $r = $this->evaluate(history: $unavailable);
        $this->assertSame(0, $r['cases'][0]['training_count']);
        $this->assertNull($r['cases'][0]['prediction']);
        $old = array_map(function ($r) {
            $r['fecha'] = '2026-01-01';
            $r['known_at'] = '2025-12-01T00:00:00-04:00';
            foreach (['hora_llegada_checkin', 'hora_inicio_atencion', 'fecha_atencion'] as $key) {
                $r[$key] = str_replace(substr($r[$key], 0, 10), '2026-01-01', $r[$key]);
            }

            return $r;
        }, $this->history());
        $r = $this->evaluate(history: $old);
        $this->assertSame(0, $r['cases'][0]['training_count']);
        $this->assertEquals(100, $r['remaining_wait_minutes']['abstention_percent']);
    }
}
