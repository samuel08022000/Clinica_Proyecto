<?php

namespace Tests\Postgres;

use App\Services\Queues\QueueSchemaReadiness;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class QueueReadinessIntegrationTest extends TestCase
{
    public function test_readiness_checks_definition_while_the_original_unique_protection_remains_intact(): void
    {
        if (getenv('CLINICAL_PG_TESTS') !== '1') {
            $this->markTestSkipped('Requiere PostgreSQL aislado.');
        }
        $owner = $this->clinicalTestOwner();
        $db = DB::connection('clinical');
        $runtime = $db->getPdo();
        $this->assertTrue((new QueueSchemaReadiness)->inspect($db)['v19_verified']);
        $db->setPdo($owner);
        $db->beginTransaction();
        try {
            // The original UNIQUE predicate continues enforcing every write under a temporary name.
            // No original index is dropped and no contradictory clinical row is inserted.
            $db->statement('ALTER INDEX public.uq_citas_medico_atencion_abierta RENAME TO uq_q4_original_protected');
            $missing = (new QueueSchemaReadiness)->inspect($db);
            $this->assertFalse($missing['v19_verified']);
            $this->assertTrue($missing['function_valid']);
            $db->statement('CREATE UNIQUE INDEX uq_citas_medico_atencion_abierta ON public.citas(cod_med) WHERE false');
            $wrong = (new QueueSchemaReadiness)->inspect($db);
            $this->assertFalse($wrong['v19_verified']);
            $this->assertFalse($wrong['index_valid']);
            $this->assertTrue((bool) $db->scalar("SELECT indisvalid AND indisunique FROM pg_index WHERE indexrelid='public.uq_q4_original_protected'::regclass"));
        } finally {
            $db->rollBack();
            $db->setPdo($runtime);
        }
        $this->assertTrue((new QueueSchemaReadiness)->inspect($db)['v19_verified']);
        $this->assertNull($db->scalar("SELECT to_regclass('public.uq_q4_original_protected')"));
    }
}
