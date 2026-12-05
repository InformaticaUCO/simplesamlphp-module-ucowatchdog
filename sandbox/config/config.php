<?php

// Runs after the sandbox's config.php, as its documentation describes.
$config['logging.handler'] = \SimpleSAML\Module\ucowatchdog\Logger\WatchdogLoggingHandler::class;
$config['errorreporting'] = false;
