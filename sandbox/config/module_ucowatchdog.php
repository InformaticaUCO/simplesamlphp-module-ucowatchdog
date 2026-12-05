<?php

require '/app/config-templates/module_ucowatchdog.php';

// The sandbox logs to the container output.
$config['inner_logging_handler'] = 'errorlog';
$config['environment'] = 'sandbox';
