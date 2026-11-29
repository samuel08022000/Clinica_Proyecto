<?php

namespace Tests\Unit\Queues;

use App\Services\Queues\DiscreteEventSimulator;
use App\Services\Queues\QueueSchemaReadiness;
use App\Services\Queues\ResourceCalendarService;
use PHPUnit\Framework\TestCase;
use Tests\Support\QueueExperimentCampaign;

final class PlanningConservationTest extends TestCase
{
    public function test_v19_runtime_fingerprint_matches_the_versioned_function(): void
    {
        $sql = str_replace("\r", '', file_get_contents(dirname(__DIR__, 4).'/database_clinica/upgrade/V19__exclusividad_atencion_medica.sql'));
        $this->assertSame(1, preg_match('/CREATE OR REPLACE FUNCTION public\\.iniciar_atencion_cita\\(.*?AS \\$\\$(.*?)\\$\\$;/s', $sql, $matches));
        $this->assertSame(QueueSchemaReadiness::V19_BODY_MD5, md5($matches[1]));
    }

    public function test_campaign_conserves_demand_and_exposes_abstentions_without_claiming_calibration(): void
    {
        $result = (new QueueExperimentCampaign)->run(2, 28112026);
        $this->assertSame('no_calibrado', $result['calibration']);
        $this->assertCount(12, $result['scenarios']);
        foreach ($result['scenarios'] as $scenario) {
            foreach ($scenario['planning']['alternativas'] as $plan) {
                $m = $plan['metricas'];
                $this->assertEqualsWithDelta($m['demanda'], $m['atendidos'] + $m['no_atendidos'] + $m['cancelados'] + $m['inasistentes'], 1e-9);
                $this->assertEqualsWithDelta($m['atendidos'], $m['atendidos_en_jornada'] + $m['atendidos_fuera_jornada'], 1e-9);
                $this->assertEqualsWithDelta($m['recuperacion_reservada'], $m['recuperacion_absorbida'] + $m['recuperacion_no_utilizada'], 1e-9);
            }
        }
        $scarce = $result['scenarios'][10];
        $this->assertSame('inconsistencia', $scarce['inconsistency_guard']['estado']);
        $this->assertGreaterThan(0, $scarce['temporal_evaluation']['remaining_wait_minutes']['abstained']);
        $beyond = $result['scenarios'][11]['temporal_evaluation']['cases'];
        $withOldActive = array_filter($beyond, fn ($c) => $c['active_elapsed_minutes'] > 50);
        $this->assertNotEmpty($withOldActive);
        foreach ($withOldActive as $case) {
            $this->assertNull($case['prediction']);
        }
    }

    public function test_specialty_slots_find_the_compatible_patient_without_losing_the_other(): void
    {
        $patients = [
            ['id' => 'B', 'doctor' => 'M', 'specialty' => 'B', 'duration' => 30, 'offset' => 0],
            ['id' => 'A', 'doctor' => 'M', 'specialty' => 'A', 'duration' => 30, 'offset' => 0],
        ];
        $slots = [
            ['start' => 480, 'end' => 510, 'type' => 'consulta', 'specialty' => 'A'],
            ['start' => 510, 'end' => 540, 'type' => 'consulta', 'specialty' => 'B'],
        ];
        $r = (new DiscreteEventSimulator)->simulate($slots, $patients, ['M' => ['available' => [[480, 600]], 'close' => 600, 'specialties' => ['A', 'B']]]);
        $this->assertSame(['A', 'B'], $r['pacientes_atendidos']);
        $this->assertSame(2, $r['metricas']['atendidos']);
        $this->assertSame(0, $r['metricas']['no_atendidos']);
    }

    public function test_recovery_does_not_interrupt_service_and_chronology_uses_the_same_cohort(): void
    {
        $patients = [];
        foreach ([40, 30, 30, 30, 30] as $i => $duration) {
            $patients[] = ['id' => 'P'.$i, 'doctor' => 'M', 'specialty' => 'E', 'duration' => $duration, 'offset' => 0];
        }
        $slots = (new ResourceCalendarService)->template([[480, 600]], 30, 2, 5);
        // Duplicate recovery markers must not double count reserved or occupied time.
        $slots[] = ['start' => 540, 'end' => 545, 'type' => 'recuperacion'];
        $r = (new DiscreteEventSimulator)->simulate($slots, $patients, ['M' => ['available' => [[480, 600]], 'close' => 600, 'specialties' => ['E']]]);
        $m = $r['metricas'];
        $this->assertEquals(5, $m['recuperacion_reservada']);
        $this->assertEquals(5, $m['recuperacion_absorbida']);
        $this->assertEquals(0, $m['recuperacion_no_utilizada']);
        $this->assertEqualsWithDelta(8, $m['espera_p80'], 1e-10); // waits 0,10,5; type 7.
        $this->assertEquals(10, $m['espera_maxima']);
        $this->assertSame(2, $m['diferidos']);
        $this->assertCount(5, $r['cronologia']);
        foreach ($r['cronologia'] as $p) {
            if ($p['status'] === 'atendido') {
                $this->assertEquals($p['W'] + $p['S'], $p['total']);
                $this->assertEquals($p['F'] - $p['A'], $p['total']);
            } else {
                $this->assertNull($p['W']);
                $this->assertNull($p['H']);
            }
        }
    }

    public function test_an_unassigned_slot_cannot_be_counted_for_two_doctors(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $resource = ['available' => [[480, 600]], 'close' => 600, 'specialties' => ['E']];
        (new DiscreteEventSimulator)->simulate([['start' => 480, 'end' => 510, 'type' => 'consulta']], [], ['A' => $resource, 'B' => $resource]);
    }
}
