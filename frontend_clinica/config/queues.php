<?php

return [
    'dynamic_enabled' => (bool) env('QUEUES_DYNAMIC_ENABLED', true),
    'projections_enabled' => (bool) env('QUEUES_PROJECTIONS_ENABLED', false),
    'wait_target_minutes' => (float) env('QUEUES_WAIT_TARGET_MINUTES', 30),
    // Review thresholds, never a guarantee of calibration. Both observations and day coverage are required.
    'minimum_observations' => (int) env('QUEUES_MINIMUM_OBSERVATIONS', 30),
    'minimum_days' => (int) env('QUEUES_MINIMUM_DAYS', 5),
    'minimum_tail' => (int) env('QUEUES_MINIMUM_TAIL', 5),
    'maximum_observations' => 20000,
    'maximum_replications' => 100,
    'maximum_demand' => 200,
    'maximum_alternatives' => 12,
];
