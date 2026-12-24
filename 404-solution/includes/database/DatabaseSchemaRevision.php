<?php

if (!defined('ABSPATH')) {
    exit;
}

// Standalone callers and the option gate use the same schema revision.
require_once dirname(__DIR__) . '/core/LeanBootRegistrar.php';
