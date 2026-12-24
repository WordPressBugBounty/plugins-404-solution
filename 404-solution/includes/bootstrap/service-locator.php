<?php

if (!defined('ABSPATH')) {
    exit;
}

// Keep the boot entry stable and let the classloader resolve the locator separately after an update.
require_once __DIR__ . '/ServiceLocator.php';
