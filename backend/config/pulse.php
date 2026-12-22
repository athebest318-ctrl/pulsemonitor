<?php
return [
 'allowed_hosts'=>array_values(array_filter(array_map('trim',explode(',',env('MONITOR_ALLOWED_HOSTS','demo-api,host.docker.internal'))))),
 'allow_mutating_tests'=>filter_var(env('MONITOR_ALLOW_MUTATING_TESTS','false'),FILTER_VALIDATE_BOOL),
 'interval'=>max(1,(int)env('COLLECT_INTERVAL',2)),
 'retention_hours'=>max(1,(int)env('METRIC_RETENTION_HOURS',24)),
 'rabbitmq'=>['host'=>env('RABBITMQ_HOST','rabbitmq'),'user'=>env('RABBITMQ_USER','pulse'),'password'=>env('RABBITMQ_PASSWORD'),'queue'=>'pulse.load_tests']
];
