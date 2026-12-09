<?php
return [
    // Optional explicit base path for billing URLs. Examples: '', '/billing', '/panel/modules/billing'
    'base_path' => '',
    // Optional absolute panel path when running standalone billing copy.
    'panel_path' => '',
    // Panel host for the Control Panel link and shared pictures (panel/images, panel/themes).
    'panel_base' => 'https://panel.gameserverengine.com',
    // Host name of the storefront vhost. The public pages answer only on this host (404 elsewhere).
    'storefront_host' => 'order.gameserverengine.com',
    // Optional explicit path to canonical legacy timestamp file.
    'legacy_timestamp_path' => '',
];
