<?php
/* Angaben fuer den Healthcheck (bin/healthcheck, gesund.php). */
return array(
    'name' => 'Ferien und Feiertage',
    'bibliothek' => 'html/ferien_lib.php',
    'lage' => 'fer_gesund_lage',
    'takt' => array('cron.01min'),
    'konfig' => array('ferien.json' => '.backup.json'),
    'vorher' => function () { fer_nur_lesen(true); },
);
