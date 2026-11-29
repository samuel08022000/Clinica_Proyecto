<?php

namespace Tests\Unit\Queues;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class QueueConfigurationTest extends TestCase
{
    public function test_laravel_uses_cached_flags_until_configuration_is_rebuilt(): void
    {
        $root = dirname(__DIR__, 3);
        $directory = $root.'/storage/framework/testing';
        if (! is_dir($directory)) {
            mkdir($directory, 0777, true);
        }
        $cache = tempnam($directory, 'queue4-config-');
        $cachePath = 'storage/framework/testing/'.basename($cache);
        $code = <<<'PHP'
            require 'vendor/autoload.php';
            $app = new Illuminate\Foundation\Application(getcwd());
            (new Illuminate\Foundation\Bootstrap\LoadConfiguration)->bootstrap($app);
            echo json_encode([$app['config']->get('queues.dynamic_enabled'),$app['config']->get('queues.projections_enabled'),$app['config_loaded_from_cache']]);
            PHP;
        try {
            // Minimal synthetic configuration: no credentials or other application settings copied.
            foreach ([[false, false], [true, false], [true, true], [false, true]] as [$dynamic, $projections]) {
                file_put_contents($cache, '<?php return '.var_export(['app' => ['env' => 'testing', 'timezone' => 'America/La_Paz'],
                    'queues' => ['dynamic_enabled' => $dynamic, 'projections_enabled' => $projections]], true).';');
                $process = new Process([PHP_BINARY, '-r', $code], $root, ['APP_CONFIG_CACHE' => $cachePath,
                    'QUEUES_DYNAMIC_ENABLED' => $dynamic ? 'false' : 'true', 'QUEUES_PROJECTIONS_ENABLED' => $projections ? 'false' : 'true']);
                $process->mustRun();
                $this->assertSame([$dynamic, $projections, true], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
            }
        } finally {
            unlink($cache);
        }
    }
}
