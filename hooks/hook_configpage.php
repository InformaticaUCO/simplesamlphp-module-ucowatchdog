<?php

declare(strict_types=1);

use SimpleSAML\Locale\Translate;
use SimpleSAML\Module;
use SimpleSAML\XHTML\Template;

/**
 * Adds a link to the Watchdog diagnostics page under Admin -> Configuration.
 */
function ucowatchdog_hook_configpage(Template &$template): void
{
    $template->data['links'][] = [
        'href' => Module::getModuleURL('ucowatchdog/diagnostics'),
        'text' => Translate::noop('Watchdog error reporting diagnostics'),
    ];
}
