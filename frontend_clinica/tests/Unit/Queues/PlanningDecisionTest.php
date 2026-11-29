<?php

namespace Tests\Unit\Queues;

use App\Services\Queues\PlanningDecisionService;
use PHPUnit\Framework\TestCase;

final class PlanningDecisionTest extends TestCase
{
    private function plans(): array
    {
        $plans = [];
        foreach ([[30, 0, 20, 0], [10, 4, 0, 20], [20, 2, 10, 10]] as $id => [$wait, $unserved, $overtime, $idle]) {
            $plans[] = ['id' => $id, 'pareto' => true, 'cumple_restricciones' => true,
                'metricas' => ['espera_p90' => $wait, 'no_atendidos' => $unserved, 'sobretiempo' => $overtime, 'ocioso' => $idle]];
        }

        return $plans;
    }

    public function test_objectives_choose_different_tradeoffs_without_a_universal_optimum(): void
    {
        $s = new PlanningDecisionService;
        $this->assertSame(0, $s->choose($this->plans(), 'cobertura')['principal']);
        $this->assertSame(1, $s->choose($this->plans(), 'espera')['principal']);
        $this->assertSame(1, $s->choose($this->plans(), 'sobretiempo')['principal']);
        $balanced = $s->choose($this->plans(), 'equilibrio');
        $this->assertSame(2, $balanced['principal']);
        $this->assertEquals(.5, $balanced['puntuaciones_escenario'][2]);
        $this->assertFalse($balanced['aplicada']);
    }

    public function test_infeasible_dominated_and_unknown_alternatives_are_not_highlighted(): void
    {
        $plans = $this->plans();
        foreach ($plans as &$p) {
            $p['cumple_restricciones'] = false;
        } unset($p);
        $s = new PlanningDecisionService;
        $this->assertSame('ninguna_factible', $s->choose($plans)['estado']);
        $plans[0]['cumple_restricciones'] = true;
        $plans[0]['pareto'] = false;
        $this->assertNull($s->choose($plans)['principal']);
        $plans[0]['pareto'] = true;
        $plans[0]['metricas']['espera_p90'] = null;
        $this->assertSame('sin_metricas_comparables', $s->choose($plans)['estado']);
    }

    public function test_improvement_uses_absolute_changes_when_baseline_is_zero_and_reports_lost_coverage(): void
    {
        $r = (new PlanningDecisionService)->changes(['espera_media' => 30, 'sobretiempo' => 0, 'atendidos' => 10, 'capacidad' => 10],
            ['espera_media' => 10, 'sobretiempo' => 15, 'atendidos' => 6, 'capacidad' => 6]);
        $this->assertEqualsWithDelta(200 / 3, $r['espera_media']['reduccion_porcentaje'], 1e-9);
        $this->assertNull($r['sobretiempo']['reduccion_porcentaje']);
        $this->assertSame(15, $r['sobretiempo']['diferencia_absoluta']);
        $this->assertSame(-4, $r['variacion_atendidos']);
        $this->assertSame(-4, $r['variacion_capacidad']);
    }
}
