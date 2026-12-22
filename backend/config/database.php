<?php
return [
 'default'=>env('DB_CONNECTION','pgsql'),
 'connections'=>['pgsql'=>['driver'=>'pgsql','host'=>env('DB_HOST','postgres'),'port'=>env('DB_PORT','5432'),'database'=>env('DB_DATABASE','pulsemonitor'),'username'=>env('DB_USERNAME','pulse'),'password'=>env('DB_PASSWORD'),'charset'=>'utf8','prefix'=>'','schema'=>'public','sslmode'=>'prefer']],
 'migrations'=>['table'=>'migrations','update_date_on_publish'=>true],
 'redis'=>['client'=>'predis','options'=>['prefix'=>'pulse:'],'default'=>['host'=>env('REDIS_HOST','redis'),'port'=>6379,'database'=>0],'cache'=>['host'=>env('REDIS_HOST','redis'),'port'=>6379,'database'=>1]]
];
