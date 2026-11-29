<?php

use Tests\Support\QueueExperimentCampaign;

// Pure synthetic campaign. Invoke from application root; direct JSON output to a private artifact path.
require dirname(__DIR__).'/vendor/autoload.php';

$result = (new QueueExperimentCampaign)->run();
echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL;
