<?php

namespace Tests\Unit\Queues;

use App\Services\Queues\PlanningProposalReview;
use PHPUnit\Framework\TestCase;

final class PlanningProposalReviewTest extends TestCase
{
    private function context(): array
    {
        return ['doctor' => 'M', 'specialty' => 'E', 'date' => '2026-11-28', 'duration' => 30,
            'available' => [[480, 600]], 'protected' => [], 'completo' => true,
            'appointments' => [['appointment' => 'C1', 'specialty' => 'E', 'state' => 'Confirmada', 'start' => 480, 'end' => 510]]];
    }

    public function test_review_preserves_appointments_and_never_applies_or_protects_recovery(): void
    {
        $context = $this->context();
        $copy = $context;
        $r = (new PlanningProposalReview)->review($context, ['horario' => [['start' => 480, 'end' => 510, 'type' => 'consulta']]]);
        $this->assertSame('compatible', $r['state']);
        $this->assertSame(1, $r['preserved_appointments']);
        $this->assertFalse($r['applied']);
        $this->assertStringContainsString('no están protegidos', $r['recovery_status']);
        $this->assertStringContainsString('todos los vínculos', $r['duration_scope']);
        $this->assertSame($copy, $context);
    }

    public function test_changed_slot_and_invaded_protection_are_explicit_conflicts(): void
    {
        $context = $this->context();
        $context['protected'] = [[510, 540]];
        $r = (new PlanningProposalReview)->review($context, ['horario' => [['start' => 510, 'end' => 540, 'type' => 'recuperacion']]]);
        $this->assertSame('incompatible', $r['state']);
        $this->assertSame(2, $r['blocking_conflicts']);
        $this->assertSame('C1', $r['issues'][0]['appointment']);
    }

    public function test_open_consultation_partial_compatibility_referral_demand_and_stale_context(): void
    {
        $s = new PlanningProposalReview;
        $context = $this->context();
        $context['appointments'][0]['open'] = true;
        $context['pending_referrals'] = 2;
        $plan = ['horario' => [['start' => 480, 'end' => 510, 'type' => 'consulta']]];
        $r = $s->review($context, $plan);
        $this->assertSame('parcialmente_compatible', $r['state']);
        $this->assertSame(2, count($r['issues']));
        $context['duration'] = 40;
        $this->assertSame('desactualizada', $s->review($context, $plan, $r['fingerprint'])['state']);
        $context['completo'] = false;
        $this->assertSame('no_evaluable', $s->review($context, $plan)['state']);
    }

    public function test_other_specialty_commitment_is_preserved_as_reserved_capacity(): void
    {
        $context = $this->context();
        $context['appointments'][0]['specialty'] = 'OTHER';
        $r = (new PlanningProposalReview)->review($context, ['horario' => [['start' => 480, 'end' => 510, 'type' => 'protegido'], ['start' => 510, 'end' => 540, 'type' => 'consulta']]]);
        $this->assertSame('compatible', $r['state']);
        $this->assertSame(1, $r['preserved_appointments']);
    }
}
