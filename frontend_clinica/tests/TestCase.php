<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use PDO;

abstract class TestCase extends BaseTestCase
{
    protected function clinicalTestPort(): string
    {
        $port = getenv('CLINICAL_PG_TEST_PORT') ?: '35443';
        $this->assertMatchesRegularExpression('/^[1-9][0-9]{0,4}$/D', $port);
        $this->assertLessThanOrEqual(65535, (int) $port);

        return $port;
    }

    protected function clinicalTestOwner(): PDO
    {
        $connection = config('database.connections.clinical');
        $port = $this->clinicalTestPort();
        $this->assertSame('127.0.0.1', $connection['host']);
        $this->assertSame($port, (string) $connection['port']);
        $this->assertSame('clinica_laravel_phase1_tests', $connection['database']);

        $owner = new PDO('pgsql:host=127.0.0.1;port='.$port.';dbname=clinica_laravel_phase1_tests',
            'clinica_owner', getenv('CLINICAL_OWNER_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->assertSame('laravel-phase1-isolated', $owner->query("SELECT shobj_description(oid,'pg_database') FROM pg_database WHERE datname=current_database()")->fetchColumn());

        return $owner;
    }
}
